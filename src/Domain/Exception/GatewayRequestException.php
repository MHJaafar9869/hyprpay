<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Exception;

use Hyprpay\Payments\Domain\Http\HttpResponse;

/**
 * Thrown when an HTTP call to the gateway API returns an error (non-2xx) response.
 *
 * Carries the HTTP status, the raw response body, and the decoded response payload
 * so callers can inspect the failure or decide whether to retry it. The message never
 * includes the response body, only a short reason the gateway gave.
 *
 * A 401 or 403 is the gateway refusing the merchant's own API credentials or permissions,
 * not a fault in the caller's request: {@see isMerchantCredentialFailure()} tells it apart, so
 * an application does not report it to its own client as that client's authorization error.
 */
final class GatewayRequestException extends GatewayException
{
    /**
     * HTTP statuses with which a gateway refuses the merchant's API credentials or permissions.
     *
     * @var list<int>
     */
    private const MERCHANT_CREDENTIAL_STATUSES = [401, 403];

    /**
     * HTTP statuses which say the gateway did not handle the request, so it may be sent again.
     *
     * A 408 says the server stopped waiting for the request, a 429 that it refused the request
     * for its rate, and a 503 that it could not take the request at all (RFC 9110, sections
     * 15.5.9 and 15.6.4; RFC 6585, section 4).
     *
     * @var list<int>
     */
    private const RETRYABLE_STATUSES = [408, 429, 503];

    /**
     * Capture the details of a failed gateway API request.
     *
     * @param  int  $status  HTTP status code returned by the gateway.
     * @param  string  $responseBody  Raw, undecoded response body from the gateway.
     * @param  array<string, mixed>  $response  Decoded response payload, when the body was JSON.
     * @param  string  $message  Optional human-readable message; a default is derived from the status when empty.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $responseBody,
        public readonly array $response = [],
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : "Gateway request failed with HTTP {$status}.");
    }

    /**
     * Build the exception from a gateway HTTP response, extracting a human-readable reason.
     *
     * Decodes the JSON body, pulls a reason/message/status field for the error text,
     * and prefixes it with the optional operation context.
     *
     * @param  HttpResponse  $response  The failed gateway HTTP response to wrap.
     * @param  string  $context  Optional label (e.g. the operation name) prepended to the message.
     */
    public static function fromResponse(HttpResponse $response, string $context = ''): self
    {
        $decoded = $response->json();
        $reason = self::extractReason($decoded);
        $prefix = $context !== '' ? "{$context}: " : '';
        $suffix = $reason !== null ? " ({$reason})" : '';

        return new self(
            status: $response->status,
            responseBody: $response->body,
            response: $decoded,
            message: "{$prefix}CyberSource returned HTTP {$response->status}{$suffix}.",
        );
    }

    /**
     * Build the exception for a gateway that refused the merchant's API credentials or permissions.
     *
     * Used for a 401 or 403. The message names the merchant's configuration as the cause and
     * carries no part of the response body; the body stays on the exception for diagnosis.
     *
     * @param  HttpResponse  $response  The 401 or 403 gateway HTTP response to wrap.
     * @param  string  $context  Optional label (e.g. the operation name) prepended to the message.
     */
    public static function merchantCredentialsRejected(HttpResponse $response, string $context = ''): self
    {
        $prefix = $context !== '' ? "{$context}: " : '';

        return new self(
            status: $response->status,
            responseBody: $response->body,
            response: $response->json(),
            message: "{$prefix}the gateway refused the merchant's API credentials or permissions (HTTP {$response->status}). Check the credentials configured for this gateway; this is not an error in the request.",
        );
    }

    /**
     * Determine whether the gateway refused the merchant's own API credentials or permissions.
     *
     * True for a 401 or 403. Such a failure is the merchant's configuration (a wrong key or
     * secret, or an account not enabled for the product), never the caller's request, so it
     * should not be passed through to an application's own client as an authorization error.
     */
    public function isMerchantCredentialFailure(): bool
    {
        return in_array($this->status, self::MERCHANT_CREDENTIAL_STATUSES, true);
    }

    /**
     * Determine whether the failure is transient and the gateway did not handle the request, so it may be sent again.
     *
     * True only for a 408, 429 or 503 ({@see RETRYABLE_STATUSES}). False for a 500, 502 or 504:
     * the server failed while it handled the request, or an intermediary passed the request on
     * and then lost the answer, so a call that moves money may have been processed. Sending it
     * again could charge, capture or refund twice. Reconcile such a call (by order reference, for
     * example) before sending it again. False for every other status too.
     */
    public function isRetryable(): bool
    {
        return in_array($this->status, self::RETRYABLE_STATUSES, true);
    }

    /**
     * Extract a human-readable reason string from a decoded gateway error payload.
     *
     * Looks at the `reason`, `message`, then `status` keys and returns the first
     * string value found, or null when none is present.
     *
     * @param  array<string, mixed>  $decoded  Decoded gateway response payload.
     */
    private static function extractReason(array $decoded): ?string
    {
        $reason = $decoded['reason'] ?? $decoded['message'] ?? $decoded['status'] ?? null;

        return is_string($reason) ? $reason : null;
    }
}
