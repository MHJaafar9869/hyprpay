<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http;

use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * HttpClient decorator that logs request/response metadata via a PSR-3 logger.
 *
 * Wraps any {@see HttpClient} and records the method, target URL, and response status
 * for each call — a successful response at debug level, a failed one at warning level.
 * It deliberately logs metadata ONLY: request/response headers and bodies are never
 * logged (they carry signatures, secrets, and possibly cardholder data), and the URL's
 * query string is stripped (it can contain a signature). This keeps observability
 * without leaking sensitive data.
 *
 * A logger that throws is ignored: the request is still sent, and the caller still gets the
 * inner client's response or its exception.
 */
final readonly class LoggingHttpClient implements HttpClient
{
    /**
     * @param  HttpClient  $inner  The wrapped client that performs the actual request.
     * @param  LoggerInterface  $logger  PSR-3 logger the metadata is written to.
     */
    public function __construct(
        private HttpClient $inner,
        private LoggerInterface $logger,
    ) {}

    /**
     * Log the request, delegate to the inner client, then log the response outcome.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        $target = $this->target($request);

        $this->log('debug', 'gateway.http.request', ['method' => $request->method, 'url' => $target]);

        $response = $this->inner->send($request);

        $context = ['method' => $request->method, 'url' => $target, 'status' => $response->status];

        if ($response->failed()) {
            $this->log('warning', 'gateway.http.response.failed', $context);

            return $response;
        }

        $this->log('debug', 'gateway.http.response', $context);

        return $response;
    }

    /**
     * Write one metadata line, ignoring a logger that throws.
     *
     * When the response is logged the request has already reached the gateway, which may have
     * moved money. A logger failure there must not replace the response: the caller would read
     * an error for a call that went through, and could send it again. Nor may a failure before
     * the request stop it from being sent.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
        }
    }

    /**
     * Return the request URL without its query string, which may carry a signature.
     */
    private function target(HttpRequest $request): string
    {
        $base = strtok($request->url, '?');

        return $base === false ? $request->url : $base;
    }
}
