<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Result;

use Hyprpay\Payments\Domain\Command\ChargeRequest;

/**
 * Result DTO returned by a 3-D Secure enrol or validate operation.
 *
 * Reports whether authentication succeeded, its status, and — when the issuer demands
 * a challenge — the step-up URL and access token needed to render it, along with the
 * normalised cryptogram fields to carry into the subsequent charge.
 *
 * The result also records a fingerprint (SHA-256) of the transient token it was obtained
 * for. Passed to {@see ChargeRequest::$payerAuthResult}, it is the server-side proof of
 * authentication for that charge: the charge is refused when its token is not the one the
 * result was obtained for, so a pass earned by one card can never be spent on another.
 */
final readonly class PayerAuthResult
{
    /**
     * @param  bool  $success  Whether the authentication step completed successfully
     * @param  string  $status  Gateway authentication status (e.g. AUTHENTICATION_SUCCESSFUL, PENDING_AUTHENTICATION)
     * @param  string|null  $stepUpUrl  Issuer challenge (step-up) URL to redirect the payer to, when a challenge is required
     * @param  string|null  $accessToken  JWT posted to the step-up URL to launch the challenge
     * @param  string|null  $authenticationTransactionId  Identifier used to validate the authentication after a challenge
     * @param  array<string, mixed>  $consumerAuthenticationInformation  Normalised 3DS cryptogram fields
     * @param  array<string, mixed>  $raw  Raw gateway response payload
     * @param  string|null  $transientTokenFingerprint  SHA-256 of the transient token the result was obtained for ({@see fingerprint()}), or null when none was sent (a validate call without the token)
     */
    public function __construct(
        public bool $success,
        public string $status,
        public ?string $stepUpUrl = null,
        public ?string $accessToken = null,
        public ?string $authenticationTransactionId = null,
        public array $consumerAuthenticationInformation = [],
        public array $raw = [],
        public ?string $transientTokenFingerprint = null,
    ) {}

    /**
     * The fingerprint recorded for a transient token: the SHA-256 hex digest of the whole token.
     *
     * The whole token is hashed, not one of its claims, so a token whose claims were edited is a
     * different token even when it keeps the same `jti`.
     *
     * @param  string  $transientToken  The transient token to fingerprint.
     */
    public static function fingerprint(string $transientToken): string
    {
        return hash('sha256', $transientToken);
    }

    /**
     * Determine whether the issuer requires an interactive 3DS challenge.
     *
     * Returns true when a step-up URL is present, meaning the payer must complete the
     * challenge flow before the charge can proceed.
     */
    public function requiresChallenge(): bool
    {
        return filled($this->stepUpUrl);
    }

    /**
     * Determine whether the result was obtained for the given transient token.
     *
     * Compares fingerprints in constant time. A result with no recorded fingerprint matches no
     * token, so it can never stand as proof for a charge.
     *
     * @param  string  $transientToken  The transient token the charge will be made with.
     */
    public function isFor(string $transientToken): bool
    {
        return filled($this->transientTokenFingerprint)
            && hash_equals($this->transientTokenFingerprint, self::fingerprint($transientToken));
    }
}
