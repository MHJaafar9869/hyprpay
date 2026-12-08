<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads;

use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAgreement;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSessionRequest;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSignature;

/**
 * The body of a create-session call.
 *
 * Built one optional key at a time, so a field Geidea would read as a choice (a token, a card-on-file
 * agreement, wallets to hide) is only ever present when the caller made it. The amount is the session's
 * decimal, signed over its two-place text. The merchant name is left out of a `dropin` page: it shows
 * none, and sending one risks Geidea's SDK refusals. A merchant-initiated session for a saved card
 * carries its agreement twice, as `cofAgreement` and as top-level `agreementId` and `agreementType`, as
 * Geidea's reference and its merchant-initiated guide each show the session.
 */
final class SessionPayload
{
    /**
     * Build the create-session body, signed with the given timestamp.
     *
     * @return array<string, mixed>
     */
    public static function build(GeideaSessionRequest $request, GatewayCredentials $credentials, string $timestamp): array
    {
        $agreement = $request->agreement;
        $topLevel = filled($request->tokenId) && $request->initiatedBy === GeideaInitiatedBy::Merchant ? $agreement : null;
        $customer = $request->customer?->toPayload() ?? [];
        $appearance = array_filter([
            'merchant' => filled($request->merchantName) && $request->uiMode !== 'dropin' ? ['name' => $request->merchantName] : null,
            'uiMode' => $request->uiMode,
        ], filled(...));

        return array_filter([
            'amount' => $request->amount->jsonNumber(),
            'currency' => $request->amount->currencyCode(),
            'timestamp' => $timestamp,
            'merchantReferenceId' => $request->merchantReferenceId,
            'signature' => GeideaSignature::forSession(
                $credentials,
                $request->amount->decimal(),
                $request->amount->currencyCode(),
                $request->merchantReferenceId,
                $timestamp,
            ),
            'paymentOperation' => $request->operation->value,
            'initiatedBy' => $request->initiatedBy->value,
            'language' => $request->language,
            'callbackUrl' => $request->callbackUrl,
            'cardOnFile' => $request->cardOnFile,
            'returnUrl' => $request->returnUrl,
            'tokenId' => $request->tokenId,
            'cofAgreement' => $agreement instanceof GeideaAgreement ? ['id' => $agreement->id, 'type' => $agreement->type->forSession()] : null,
            'agreementId' => $topLevel?->id,
            'agreementType' => $topLevel?->type->forSession(),
            'customer' => $customer,
            'appearance' => $appearance,
            'hideWallets' => $request->hiddenWallets,
        ], static fn (mixed $value): bool => ! in_array($value, [null, [], ''], true));
    }
}
