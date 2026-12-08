<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * Whether Geidea takes the money at once or only holds it for a later capture.
 */
enum GeideaPaymentOperation: string
{
    case Pay = 'Pay';
    case PreAuthorize = 'PreAuthorize';

    /**
     * The operation a charge's capture flag asks for.
     */
    public static function forCapture(bool $capture): self
    {
        return $capture ? self::Pay : self::PreAuthorize;
    }
}
