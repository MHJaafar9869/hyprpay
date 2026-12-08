<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout;

use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Result\FundsTransferResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\Result\RefundResult;
use Hyprpay\Payments\Infrastructure\Http\DuplicateAnswer;
use Hyprpay\Payments\Infrastructure\Http\TransportFailure;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Throwable;

/**
 * Tells a CyberSource call whose outcome is unknown apart from one that was refused.
 *
 * A call that moves money can end in three ways: it was processed, it was refused, or nobody
 * can say. The third is not a refusal. The request may have reached the processor and been
 * approved after the answer was lost, so reporting it as failed invites the payer to pay again
 * and be charged twice. The gateway maps it to a pending {@see PaymentResult},
 * {@see RefundResult} or {@see FundsTransferResult} with `outcomeUnknown` set instead.
 *
 * The outcome is unknown when:
 *  - the answer was lost: the transport failed after the request may have left this server
 *    (a read timeout, a connection reset). A connection that never opened is still a failure,
 *    see {@see TransportFailure::neverSent()};
 *  - CyberSource's edge answered HTTP 504, having stopped waiting for the payment service;
 *  - an intermediary answered HTTP 502 with a body that carries no CyberSource status (empty,
 *    or an HTML error page): it passed the request on and lost the answer. A 502 that does
 *    carry a status is read from that status, below;
 *  - the server answered HTTP 500 with a body that carries no CyberSource status: it failed
 *    while it handled the request, so it may have been processed. This is also what the
 *    retrying transport reports when a 500 was the earliest attempt that may have been
 *    processed and every retry failed. A 500 that does carry a status is read from that status;
 *  - CyberSource answered with status `SERVER_ERROR`, or with the reason `SERVER_TIMEOUT`,
 *    `SERVICE_TIMEOUT` or `PROCESSOR_TIMEOUT`, in a 2xx or an error body. These say the request
 *    was received and something timed out or broke before a decision was returned;
 *  - CyberSource answered that the request duplicates one it has already seen: a 409, or a 400
 *    whose reason is `DUPLICATE_REQUEST` ({@see DuplicateAnswer}). An earlier request under the
 *    same idempotency key arrived, and its outcome is the one that counts. This answer does not
 *    give it, whether the earlier request was an attempt the retrying transport made or an
 *    earlier call whose answer was lost and which the merchant sent again under the same key.
 *
 * Pure and side-effect free.
 */
final class UnknownOutcome
{
    /**
     * HTTP status of a gateway timeout: an intermediary stopped waiting for CyberSource's answer.
     */
    private const GATEWAY_TIMEOUT = 504;

    /**
     * HTTP statuses that leave the outcome unknown when their body carries no CyberSource status.
     *
     * A 500 says the server failed while it handled the request, and a 502 says an intermediary
     * got no usable answer from CyberSource. Either may follow a request that was processed.
     *
     * @var list<int>
     */
    private const STATUSLESS_ERRORS = [500, 502];

    /**
     * Response statuses that leave the outcome unknown.
     *
     * @var list<string>
     */
    private const STATUSES = ['SERVER_ERROR'];

    /**
     * Response reasons that leave the outcome unknown.
     *
     * @var list<string>
     */
    private const REASONS = ['SERVER_TIMEOUT', 'SERVICE_TIMEOUT', 'PROCESSOR_TIMEOUT'];

    /**
     * Whether a decoded CyberSource answer says it does not know the outcome.
     *
     * Reads the top-level `status`, and the reason from `errorInformation.reason` (a 2xx body) or
     * the top-level `reason` (an error body).
     *
     * @param  array<string, mixed>  $response  Decoded CyberSource response body.
     */
    public static function inResponse(array $response): bool
    {
        $status = strtoupper(Value::string(data_get($response, 'status')));
        $reason = strtoupper(Value::string(data_get($response, 'errorInformation.reason') ?? data_get($response, 'reason')));

        return in_array($status, self::STATUSES, true) || in_array($reason, self::REASONS, true);
    }

    /**
     * Whether a failure thrown while sending the call leaves its outcome unknown.
     *
     * A {@see GatewayRequestException} is read from its HTTP status and decoded body, a duplicate
     * answer included; any other throwable counts only when it is a transport failure that may
     * have been sent. Everything else (a refusal, a programming error) is a real failure and is
     * left to propagate.
     *
     * @param  Throwable  $exception  The failure the CyberSource client threw.
     */
    public static function inFailure(Throwable $exception): bool
    {
        return $exception instanceof GatewayRequestException
            ? self::inErrorStatus($exception->status, $exception->response)
                || self::inResponse($exception->response)
                || DuplicateAnswer::is($exception->status, $exception->response)
            : TransportFailure::is($exception) && ! TransportFailure::neverSent($exception);
    }

    /**
     * Whether an error status alone leaves the outcome unknown: a 504, or a 500 or 502 whose body
     * carries no CyberSource status.
     *
     * @param  int  $status  HTTP status of the error response.
     * @param  array<string, mixed>  $response  Decoded body of the error response, empty when it was not JSON.
     */
    private static function inErrorStatus(int $status, array $response): bool
    {
        return $status === self::GATEWAY_TIMEOUT
            || (in_array($status, self::STATUSLESS_ERRORS, true) && blank(data_get($response, 'status')));
    }
}
