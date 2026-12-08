<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http;

use Closure;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Throwable;

/**
 * HttpClient decorator that retries transient failures with exponential backoff.
 *
 * Wraps any {@see HttpClient} and re-sends the request when the inner client returns
 * a retryable status (by default 408, 429, and 5xx) or throws one of the configured
 * retryable exceptions (e.g. a connection timeout). The SDK builds requests
 * deterministically, so a write that carries an idempotency key is deduplicated by the
 * gateway when it is replayed.
 *
 * A request marked not replayable ({@see HttpRequest::$replayable}: a non-idempotent call
 * with no idempotency key, such as a capture or refund sent without one) is never sent
 * again once it may have reached the gateway. Any response it gets is returned as is, and
 * a thrown failure is retried only when it proves the request never left this server
 * ({@see TransportFailure::neverSent()}), because a lost answer may hide a charge that
 * went through. Backoff doubles each attempt (`baseDelayMs * 2^(n-1)`); the sleep function
 * is injectable so tests run without real delay.
 *
 * When the retries run out, or a later attempt fails in a way that is not an answer, the
 * earliest attempt that may have been processed is reported instead of the last one: its
 * response is returned, or its failure is thrown. A charge whose first attempt timed out after
 * it was sent, and whose retries were then refused, may have gone through on that first attempt,
 * so the caller must see the timeout, not the refusal. An attempt may have been processed when
 * it failed without proof that it never left ({@see TransportFailure::neverSent()}), or when it
 * was answered with a status in {@see POSSIBLY_PROCESSED_STATUSES}.
 *
 * The same holds when a retry is answered as a duplicate of a request the server has already
 * seen ({@see isDuplicateAnswer()}). That answer is about the retry, not the request: it says an
 * earlier attempt arrived, so the earlier attempt that may have been processed is reported
 * instead. Any other answer that is not retryable, a 4xx included, is still returned as is.
 */
final readonly class RetryingHttpClient implements HttpClient
{
    /**
     * HTTP status of a conflict, which a server that deduplicates by idempotency key answers when
     * the key is already in use (RFC 9110, section 15.5.10).
     */
    private const CONFLICT = 409;

    /**
     * HTTP status of a bad request, which CyberSource answers with {@see DUPLICATE_REQUEST_REASON}
     * for a request it has already seen.
     */
    private const BAD_REQUEST = 400;

    /**
     * The reason CyberSource gives, in the top-level `reason` of a 400 body, for a duplicate request.
     */
    private const DUPLICATE_REQUEST_REASON = 'DUPLICATE_REQUEST';

    /**
     * Retryable statuses after which the request may still have been processed.
     *
     * A 500 says the server failed while it handled the request, and a 502 or 504 says an
     * intermediary passed the request on and then lost, or never got, the answer (RFC 9110,
     * sections 15.6.1, 15.6.3 and 15.6.5). A 408, 429 or 503 says the request was not handled
     * at all, so it is not counted.
     *
     * @var list<int>
     */
    private const POSSIBLY_PROCESSED_STATUSES = [500, 502, 504];

    /**
     * @var Closure(int): void
     */
    private Closure $sleeper;

    /**
     * @param  HttpClient  $inner  The wrapped client that performs the actual request.
     * @param  int  $maxAttempts  Total attempts including the first (e.g. 3 = 1 try + 2 retries).
     * @param  int  $baseDelayMs  Base backoff delay in milliseconds, doubled each retry.
     * @param  array<int, int>  $retryableStatuses  HTTP statuses that trigger a retry.
     * @param  array<int, class-string<Throwable>>  $retryableExceptions  Exception types that trigger a retry.
     * @param  (Closure(int): void)|null  $sleeper  Sleep function (microseconds); defaults to usleep().
     */
    public function __construct(
        private HttpClient $inner,
        private int $maxAttempts = 3,
        private int $baseDelayMs = 200,
        private array $retryableStatuses = [408, 429, 500, 502, 503, 504],
        private array $retryableExceptions = [],
        ?Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * Send the request, retrying transient failures until it succeeds or attempts run out.
     *
     * A request that is not replayable is returned on its first response, whatever the
     * status, since a response means it reached the gateway.
     *
     * A response with a status that is not retryable is the server's answer and is returned as
     * is, unless it is a duplicate answer ({@see isDuplicateAnswer()}). Any other end (the attempts
     * ran out, a failure that is not retried was thrown, or a retry was answered as a duplicate) is
     * reported through {@see giveUp()}, so an earlier attempt that may have been processed is not
     * hidden behind a later failure.
     *
     * @throws Throwable The failure reported by {@see giveUp()}.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        $attempt = 1;
        $possiblyProcessed = null;

        while (true) {
            try {
                $response = $this->inner->send($request);
            } catch (Throwable $exception) {
                if ($attempt >= $this->maxAttempts || ! $this->shouldRetryException($request, $exception)) {
                    return $this->giveUp($possiblyProcessed, $exception);
                }

                $possiblyProcessed ??= TransportFailure::neverSent($exception) ? null : $exception;
                $this->backoff($attempt);
                $attempt++;

                continue;
            }

            if (! $this->isRetryableStatus($response->status)) {
                return $this->isDuplicateAnswer($response) ? $this->giveUp($possiblyProcessed, $response) : $response;
            }

            if ($attempt >= $this->maxAttempts || ! $request->replayable) {
                return $this->giveUp($possiblyProcessed, $response);
            }

            $possiblyProcessed ??= in_array($response->status, self::POSSIBLY_PROCESSED_STATUSES, true) ? $response : null;
            $this->backoff($attempt);
            $attempt++;
        }
    }

    /**
     * Report the outcome of a request that will not be sent again.
     *
     * The earliest attempt that may have been processed wins over the last attempt, so the
     * caller reads the outcome as unknown rather than as a plain failure. With no such attempt
     * the last outcome is reported. A response is returned and a failure is thrown, as the
     * attempt itself ended.
     *
     * @param  HttpResponse|Throwable|null  $possiblyProcessed  The earliest earlier attempt that may have been processed, or null when none may have.
     * @param  HttpResponse|Throwable  $last  The outcome of the last attempt.
     *
     * @throws Throwable The reported outcome, when it is a failure.
     */
    private function giveUp(HttpResponse|Throwable|null $possiblyProcessed, HttpResponse|Throwable $last): HttpResponse
    {
        $outcome = $possiblyProcessed ?? $last;

        return $outcome instanceof HttpResponse ? $outcome : throw $outcome;
    }

    /**
     * Whether the response says the request duplicates one the server has already seen.
     *
     * Covers a 409, which a server that deduplicates by idempotency key answers when the key is
     * in use or its first request is still being handled, and CyberSource's 400 whose top-level
     * `reason` is `DUPLICATE_REQUEST`. A first attempt answered so is returned as is by
     * {@see giveUp()}, which falls back to the last outcome when no earlier attempt may have
     * been processed.
     *
     * @param  HttpResponse  $response  The response to a non-retryable attempt.
     */
    private function isDuplicateAnswer(HttpResponse $response): bool
    {
        return $response->status === self::CONFLICT
            || ($response->status === self::BAD_REQUEST
                && Value::string(data_get($response->json(), 'reason')) === self::DUPLICATE_REQUEST_REASON);
    }

    /**
     * Whether the response status is one of the configured retryable statuses.
     */
    private function isRetryableStatus(int $status): bool
    {
        return in_array($status, $this->retryableStatuses, true);
    }

    /**
     * Whether a thrown failure may be retried: it must be a configured retryable type and, for a
     * request that is not replayable, prove that the request never left this server.
     */
    private function shouldRetryException(HttpRequest $request, Throwable $exception): bool
    {
        if (! $request->replayable && ! TransportFailure::neverSent($exception)) {
            return false;
        }

        foreach ($this->retryableExceptions as $retryable) {
            if ($exception instanceof $retryable) {
                return true;
            }
        }

        return false;
    }

    private function backoff(int $attempt): void
    {
        $delayMs = $this->baseDelayMs * (2 ** ($attempt - 1));

        ($this->sleeper)($delayMs * 1000);
    }
}
