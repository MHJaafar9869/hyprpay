<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Exception;

use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;

/**
 * Thrown when a proof offered for a payment cannot be trusted.
 *
 * Raised while confirming a Unified Checkout v1 (autoProcessing / completeMandate)
 * payment: the signed result JWT must cryptographically verify against the public key
 * from the capture context and match the order it was minted for. Any failure — a
 * missing verification key, a bad or expired signature, or an issuer/order/amount
 * mismatch — surfaces as this exception so the result is rejected rather than trusted.
 *
 * Also raised, before any call to the gateway, when a charge offers a 3-D Secure
 * {@see PayerAuthResult} that was not obtained for its own transient token, or that does not
 * prove the payer was authenticated (see {@see ChargeRequest::$payerAuthResult}).
 */
final class PaymentVerificationException extends GatewayException
{
    /**
     * Build the exception for a 3-D Secure result offered with a transient token it was not obtained for.
     *
     * Covers a result obtained for another card, a token whose claims were edited, and a result
     * that records no token at all (a validation sent without the token).
     */
    public static function payerAuthTokenMismatch(): self
    {
        return new self('The 3-D Secure result was not obtained for the transient token being charged.');
    }

    /**
     * Build the exception for a 3-D Secure result that does not prove the payer was authenticated.
     *
     * Covers a result whose authentication failed, one whose ECI was only attempted or not
     * authenticated (both leave {@see PayerAuthResult::$success} false), and an enrolment result
     * that still waits on a challenge ({@see PayerAuthResult::requiresChallenge()}, or any
     * {@see PayerAuthResult::$status} other than `AUTHENTICATION_SUCCESSFUL`, such as a
     * `PENDING_AUTHENTICATION` that carries no step-up URL): only the validation that follows the
     * challenge can prove it.
     */
    public static function payerAuthNotAuthenticated(): self
    {
        return new self('The 3-D Secure result does not prove the payer was authenticated: the authentication failed, was not fully authenticated, or still waits on a challenge.');
    }

    /**
     * Build the exception for a capture context that carries no usable verification key.
     *
     * @param  string  $reason  Short description of why the key could not be sourced.
     */
    public static function missingVerificationKey(string $reason): self
    {
        return new self("Result JWT verification key could not be sourced from the capture context: {$reason}.");
    }

    /**
     * Build the exception for a result JWT whose signature is invalid or untrusted.
     *
     * @param  string  $reason  Short description of the signature failure.
     */
    public static function invalidSignature(string $reason): self
    {
        return new self("Result JWT signature verification failed: {$reason}.");
    }

    /**
     * Build the exception for a result JWT that has expired (or is not yet valid).
     *
     * @param  string  $reason  Short description of the lifetime failure.
     */
    public static function expired(string $reason): self
    {
        return new self("Result JWT has expired or is not yet valid: {$reason}.");
    }

    /**
     * Build the exception for a result JWT issued by an unexpected issuer.
     *
     * @param  string  $expected  Issuer the caller required.
     * @param  string  $actual  Issuer the token carried.
     */
    public static function issuerMismatch(string $expected, string $actual): self
    {
        return new self("Result JWT issuer mismatch: expected '{$expected}', got '{$actual}'.");
    }

    /**
     * Build the exception for a result JWT whose order reference does not match the request.
     *
     * @param  string  $expected  Order reference the caller required.
     * @param  string  $actual  Order reference the token carried.
     */
    public static function orderReferenceMismatch(string $expected, string $actual): self
    {
        return new self("Result JWT order reference mismatch: expected '{$expected}', got '{$actual}'.");
    }

    /**
     * Build the exception for a result JWT whose currency does not match the request.
     *
     * @param  string  $expected  Currency the caller required.
     * @param  string  $actual  Currency the token carried.
     */
    public static function currencyMismatch(string $expected, string $actual): self
    {
        return new self("Result JWT currency mismatch: expected '{$expected}', got '{$actual}'.");
    }

    /**
     * Build the exception for a result JWT whose amount does not match the request.
     *
     * @param  string  $expected  Amount the caller required.
     * @param  string  $actual  Amount the token carried.
     */
    public static function amountMismatch(string $expected, string $actual): self
    {
        return new self("Result JWT amount mismatch: expected '{$expected}', got '{$actual}'.");
    }
}
