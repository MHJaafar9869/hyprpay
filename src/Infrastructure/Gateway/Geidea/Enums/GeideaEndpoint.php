<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The Geidea API paths the driver calls, appended to the region's host.
 *
 * Geidea versions each endpoint separately, so the version is part of every path. {@see self::Order}
 * takes the order id as a trailing segment, or a `merchantReferenceId` query parameter to look an order
 * up by the merchant's own reference.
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
}
