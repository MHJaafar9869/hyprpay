<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The currencies the driver charges through Geidea.
 *
 * Geidea lists SAR, EGP, AED, QAR, OMR, BHD, KWD, USD, GBP and EUR, and takes every amount with
 * exactly two decimal places. The Omani rial, the Bahraini dinar and the Kuwaiti dinar have three, so
 * a charge in one of them cannot be sent without dropping the last digit. They are left out until
 * Geidea documents how it expects them, and an amount in one is refused instead of rounded.
 */
enum GeideaCurrency: string
{
    case Egp = 'EGP';
    case Sar = 'SAR';
    case Aed = 'AED';
    case Qar = 'QAR';
    case Usd = 'USD';
    case Gbp = 'GBP';
    case Eur = 'EUR';

    /**
     * The currency of an alphabetic ISO 4217 code, ignoring case and spaces, or null when Geidea's
     * two-decimal API cannot carry it.
     */
    public static function tryFromCode(?string $code): ?self
    {
        return self::tryFrom(strtoupper(trim((string) $code)));
    }
}
