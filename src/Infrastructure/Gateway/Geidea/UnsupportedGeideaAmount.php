<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\Exception\GatewayException;

/**
 * An amount Geidea cannot be asked for exactly: a currency it does not clear, a precision that cannot
 * be written in two decimal places without rounding, or nothing at all.
 *
 * Raised before any request is built, so a refused amount never reaches the network.
 */
final class UnsupportedGeideaAmount extends GatewayException
{
    /**
     * A currency Geidea's two-decimal API cannot carry.
     */
    public static function currency(string $currencyCode): self
    {
        return new self('Geidea does not accept '.strtoupper($currencyCode).' payments.');
    }

    /**
     * An amount of zero or less.
     */
    public static function notPositive(int $minor): self
    {
        return new self("A Geidea amount must be more than zero, {$minor} given.");
    }

    /**
     * An amount whose minor units cannot be written as a two-decimal value without rounding or overflow.
     */
    public static function notRepresentable(int $minor, int $scale): self
    {
        return new self("An amount of {$minor} minor units at scale {$scale} cannot be written to Geidea's two decimal places exactly.");
    }
}
