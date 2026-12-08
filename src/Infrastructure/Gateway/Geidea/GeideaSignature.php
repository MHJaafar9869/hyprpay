<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use DateTimeImmutable;
use DateTimeZone;
use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;

/**
 * Geidea's signatures: the three put on a request, and the one Geidea puts on a callback.
 *
 * Each is HMAC-SHA256 keyed with the merchant's API password over a concatenation with no separator,
 * Base64-encoded. Geidea's prose describes this as "SHA-256 by the API password"; every code sample it
 * publishes is HMAC, and that is what is implemented. The merchant public key is the credentials'
 * merchant id and the API password is their shared secret. Amounts are always written with exactly two
 * decimal places.
 *
 * A session is signed over the public key, amount, currency, merchant reference and timestamp. A refund
 * is signed over the timestamp, public key, refund amount and order id. A saved-card charge is signed
 * over the public key, session id and timestamp. A callback is signed over the public key, amount,
 * currency, Geidea's order id, the order status, the merchant reference and the timestamp, in that order.
 */
final class GeideaSignature
{
    public const TIMESTAMP_FORMAT = 'Y/m/d H:i:s';

    /**
     * The timestamp Geidea signs and expects, in UTC.
     */
    public static function timestamp(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::TIMESTAMP_FORMAT);
    }

    /**
     * Session signature: `{MerchantPublicKey, Amount, Currency, MerchantReferenceId, TimeStamp}`.
     */
    public static function forSession(
        GatewayCredentials $credentials,
        string $amount,
        string $currency,
        string $merchantReferenceId,
        string $timestamp,
    ): string {
        return self::sign($credentials->sharedSecret, $credentials->merchantId.$amount.$currency.$merchantReferenceId.$timestamp);
    }

    /**
     * Refund signature: `{TimeStamp, MerchantPublicKey, RefundAmount, OrderID}` in that order. Geidea's
     * refund page does not state how the amount is written, so it is given as everywhere else, with two
     * decimal places.
     */
    public static function forRefund(GatewayCredentials $credentials, string $timestamp, string $refundAmount, string $orderId): string
    {
        return self::sign($credentials->sharedSecret, $timestamp.$credentials->merchantId.$refundAmount.$orderId);
    }

    /**
     * Saved-card charge signature: `{MerchantPublicKey, SessionId, TimeStamp}`, the amount having been
     * fixed by the session.
     */
    public static function forTokenPayment(GatewayCredentials $credentials, string $sessionId, string $timestamp): string
    {
        return self::sign($credentials->sharedSecret, $credentials->merchantId.$sessionId.$timestamp);
    }

    /**
     * Callback signature: `{MerchantPublicKey, Amount, Currency, OrderId, Status, MerchantReferenceId, TimeStamp}`,
     * keyed with the given secret, which is the API password unless a separate callback secret is set.
     */
    public static function forCallback(
        GatewayCredentials $credentials,
        string $secret,
        string $amount,
        string $currency,
        string $orderId,
        string $status,
        string $merchantReferenceId,
        string $timestamp,
    ): string {
        return self::sign($secret, $credentials->merchantId.$amount.$currency.$orderId.$status.$merchantReferenceId.$timestamp);
    }

    /**
     * Constant-time comparison of a signature Geidea sent with the one recomputed here.
     */
    public static function matches(string $expected, ?string $provided): bool
    {
        return filled($provided) && hash_equals($expected, $provided);
    }

    /**
     * HMAC-SHA256 of the message under the secret, Base64-encoded.
     */
    private static function sign(string $secret, string $message): string
    {
        return base64_encode(hash_hmac('sha256', $message, $secret, true));
    }
}
