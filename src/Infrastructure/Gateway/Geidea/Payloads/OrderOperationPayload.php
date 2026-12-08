<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads;

use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAmount;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSignature;

/**
 * The bodies of the follow-on operations on an existing order: capture, void, cancel and refund.
 *
 * Only a refund is signed, because only the refund endpoint asks for a signature. Geidea signs it over
 * the timestamp, the merchant public key, the refund amount and the order id
 * ({@see GeideaSignature::forRefund()}). Its docs do not state how the amount is written, so it is
 * written with two decimals as every other Geidea amount is; a refusal naming the signature means Geidea
 * expects another format, and nothing moves when it is refused.
 */
final class OrderOperationPayload
{
    /**
     * The capture body: the order and the amount to take. An amount below the hold captures part of it.
     *
     * @return array<string, mixed>
     */
    public static function capture(string $orderId, GeideaAmount $amount, ?string $callbackUrl): array
    {
        return array_filter([
            'orderId' => $orderId,
            'captureAmount' => $amount->jsonNumber(),
            'callbackUrl' => $callbackUrl,
        ], filled(...));
    }

    /**
     * The void body: the order whose payment or hold is released.
     *
     * @return array<string, mixed>
     */
    public static function void(string $orderId, ?string $callbackUrl): array
    {
        return array_filter([
            'orderId' => $orderId,
            'callbackUrl' => $callbackUrl,
        ], filled(...));
    }

    /**
     * The cancel body, for an order that was initiated but never paid.
     *
     * @return array<string, mixed>
     */
    public static function cancel(string $orderId): array
    {
        return ['orderId' => $orderId, 'reason' => 'CancelledByUser'];
    }

    /**
     * The refund body, signed with the given timestamp.
     *
     * @return array<string, mixed>
     */
    public static function refund(string $orderId, GeideaAmount $amount, ?string $callbackUrl, GatewayCredentials $credentials, string $timestamp): array
    {
        return array_filter([
            'orderId' => $orderId,
            'refundAmount' => $amount->jsonNumber(),
            'callbackUrl' => $callbackUrl,
            'timestamp' => $timestamp,
            'signature' => GeideaSignature::forRefund($credentials, $timestamp, $amount->decimal(), $orderId),
        ], filled(...));
    }
}
