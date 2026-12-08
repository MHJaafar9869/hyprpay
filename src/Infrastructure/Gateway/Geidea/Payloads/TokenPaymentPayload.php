<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads;

use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAgreement;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSignature;

/**
 * The body of a saved-card charge made with the payer absent or present.
 *
 * The amount is the session's and is not repeated here. Geidea signs this call over the merchant public
 * key, the session id and the timestamp, not over the amount as a session is signed. The session id
 * travels as `sessionid`, in lower case, as Geidea's reference and guide write it.
 */
final class TokenPaymentPayload
{
    /**
     * Build the pay-with-token body, signed with the given timestamp.
     *
     * @return array<string, mixed>
     */
    public static function build(
        string $sessionId,
        string $tokenId,
        GeideaAgreement $agreement,
        GeideaInitiatedBy $initiatedBy,
        string $merchantReferenceId,
        ?string $callbackUrl,
        GatewayCredentials $credentials,
        string $timestamp,
    ): array {
        return array_filter([
            'sessionid' => $sessionId,
            'tokenId' => $tokenId,
            'payWithToken' => true,
            'agreementId' => $agreement->id,
            'agreementType' => $agreement->type->forToken(),
            'initiatedBy' => $initiatedBy->value,
            'merchantReferenceId' => $merchantReferenceId,
            'callbackUrl' => $callbackUrl,
            'timestamp' => $timestamp,
            'signature' => GeideaSignature::forTokenPayment($credentials, $sessionId, $timestamp),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
