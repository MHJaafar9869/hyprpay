<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Enum;

/**
 * Stable, machine-readable reasons a hosted card fields call is refused.
 *
 * The backing value is the `code` the hosted fields routes answer with, so a merchant's page can
 * branch on it without parsing messages. The codes split into three groups:
 *
 *  - `session_used` means the session already has a pay outcome, so its order has one too. Call
 *    `/pay` to read it (a pay call replays the stored outcome, even after the session has
 *    expired), and never start a new session for the order in reply to this code: a new session
 *    is a new charge. Only an outcome that says the payment did not go through (declined or
 *    failed) lets a new session try another card; a pending one must be settled first.
 *  - The other session codes (`session_invalid`, `session_expired`, `origin_not_allowed`,
 *    `too_many_attempts`) mean the page needs a new session from the merchant's server, unless
 *    the order already has an outcome.
 *  - The rest are about the current attempt.
 */
enum HostedFieldsError: string
{
    case SessionInvalid = 'session_invalid';
    case SessionExpired = 'session_expired';
    case OriginNotAllowed = 'origin_not_allowed';
    case SessionUsed = 'session_used';
    case TooManyAttempts = 'too_many_attempts';
    case InvalidRequest = 'invalid_request';
    case PayerAuthRequired = 'payer_auth_required';
    case PayerAuthFailed = 'payer_auth_failed';
    case InProgress = 'in_progress';
    case GatewayUnsupported = 'gateway_unsupported';
    case GatewayError = 'gateway_error';

    /**
     * The HTTP status the hosted fields routes answer this refusal with.
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::SessionInvalid, self::SessionExpired => 401,
            self::OriginNotAllowed => 403,
            self::SessionUsed, self::PayerAuthRequired, self::InProgress => 409,
            self::InvalidRequest, self::PayerAuthFailed, self::GatewayUnsupported => 422,
            self::TooManyAttempts => 429,
            self::GatewayError => 502,
        };
    }

    /**
     * A plain-English default message, safe to show to the payer or log.
     */
    public function message(): string
    {
        return match ($this) {
            self::SessionInvalid => 'This payment session is not valid.',
            self::SessionExpired => 'This payment session has expired.',
            self::OriginNotAllowed => 'This page may not use this payment session.',
            self::SessionUsed => 'This payment session has already been used to pay.',
            self::TooManyAttempts => 'Too many card authentication attempts in this payment session.',
            self::InvalidRequest => 'The request is not valid.',
            self::PayerAuthRequired => 'Complete card authentication before paying.',
            self::PayerAuthFailed => 'Card authentication did not succeed for this card.',
            self::InProgress => 'This payment is already being processed.',
            self::GatewayUnsupported => 'The payment gateway does not support hosted card fields.',
            self::GatewayError => 'The payment gateway could not complete this step.',
        };
    }
}
