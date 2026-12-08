<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The Geidea API paths the driver calls, appended to the region's host.
 *
 * Geidea versions each endpoint separately, so the version is part of every path. {@see self::Order}
 * takes the order id as a trailing segment, or a `MerchantReferenceId` query parameter to look an order
 * up by the merchant's own reference.
 *
 * The endpoints whose calls move money are listed in {@see movesMoney()}. Geidea takes no idempotency
 * key, so a call to one of them must never be sent again once it may have reached Geidea. Every case is
 * classified there, so a new endpoint cannot be added without deciding which side it is on.
 */
enum GeideaEndpoint: string
{
    case CreateSession = '/payment-intent/api/v2/direct/session';
    case InitiateAuthentication = '/pgw/api/v6/direct/authenticate/initiate';
    case AuthenticatePayer = '/pgw/api/v6/direct/authenticate/payer';
    case Pay = '/pgw/api/v2/direct/pay';
    case PayWithToken = '/pgw/api/v2/direct/pay/token';
    case ApplePay = '/pgw/api/v2/direct/apple/pay';
    case Capture = '/pgw/api/v1/direct/capture';
    case Cancel = '/pgw/api/v1/direct/cancel';
    case Void = '/pgw/api/v3/direct/void';
    case Refund = '/pgw/api/v2/direct/refund';
    case Order = '/pgw/api/v1/direct/order';

    /**
     * Whether a call to this endpoint can take, hold, release or return money.
     *
     * Paying (keyed-in, saved card or Apple Pay), capturing, cancelling, voiding and refunding do.
     * Opening a session, the two 3-D Secure steps and the order lookup do not: repeating them creates
     * at most another session or authentication attempt, and moves nothing.
     *
     * @return bool True when the call moves money and must be sent at most once.
     */
    public function movesMoney(): bool
    {
        return match ($this) {
            self::Pay, self::PayWithToken, self::ApplePay, self::Capture, self::Cancel, self::Void, self::Refund => true,
            self::CreateSession, self::InitiateAuthentication, self::AuthenticatePayer, self::Order => false,
        };
    }
}
