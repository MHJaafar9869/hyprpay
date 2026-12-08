<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaCurrency;

/**
 * An amount in the form Geidea takes it: a decimal with exactly two places, in a currency Geidea clears.
 *
 * The SDK carries money in minor units, and Geidea takes and returns decimal major units, so this is the
 * one place the unit changes. It is built from minor units and written out digit by digit, never through
 * a float and never rounded: 12345 minor units is "123.45". An amount whose scale cannot be brought to
 * two places without losing a digit, or whose currency Geidea cannot carry in two places, is refused
 * instead of charged a rounded amount.
 */
final readonly class GeideaAmount
{
    private const SCALE = 2;

    private function __construct(
        public int $minor,
        public GeideaCurrency $currency,
    ) {}

    /**
     * Build the amount from the SDK's money.
     *
     * A scale below two is widened (1850 at scale 0 is 185000 hundredths); a scale above two is narrowed
     * only when the dropped digits are all zero (12350 at scale 3 is 1235 hundredths).
     *
     * @throws UnsupportedGeideaAmount When the currency is not one Geidea clears in two places, the amount is
     *                                 not positive, or it cannot be written in two places exactly.
     */
    public static function fromMoney(Money $money): self
    {
        $currency = GeideaCurrency::tryFromCode($money->currency) ?? throw UnsupportedGeideaAmount::currency($money->currency);

        return new self(self::toHundredths($money), $currency);
    }

    /**
     * The amount as Geidea's signatures and documentation write it, e.g. "1850.00".
     */
    public function decimal(): string
    {
        return self::formatMinor($this->minor);
    }

    /**
     * Hundredths written as a two-place decimal, digit by digit: 185000 is "1850.00".
     */
    public static function formatMinor(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), self::SCALE, '0', STR_PAD_LEFT);
    }

    /**
     * The amount as the JSON number Geidea's request bodies carry.
     *
     * Exact for every two-place decimal PHP can hold: the float is parsed from the decimal string, and
     * PHP encodes a float with the shortest representation that reads back to the same value.
     */
    public function jsonNumber(): float
    {
        return (float) $this->decimal();
    }

    /**
     * The alphabetic currency code.
     */
    public function currencyCode(): string
    {
        return $this->currency->value;
    }

    /**
     * The amount as SDK money, in hundredths.
     */
    public function toMoney(): Money
    {
        return Money::minor($this->minor, $this->currency->value, self::SCALE);
    }

    /**
     * Read an amount Geidea reported back into hundredths, or null when it is not a number with at most
     * two decimal places, a value the SDK has no exact reading of.
     */
    public static function minorFromReported(mixed $value): ?int
    {
        $text = match (true) {
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => trim($value),
            default => '',
        };

        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $parts) !== 1) {
            return null;
        }

        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', self::SCALE, '0');
    }

    /**
     * Money's minor units rescaled to hundredths, refusing any rescale that is inexact or overflows.
     */
    private static function toHundredths(Money $money): int
    {
        $minor = $money->minorAmount;
        $scale = $money->scale;

        $hundredths = match (true) {
            $minor <= 0 => throw UnsupportedGeideaAmount::notPositive($minor),
            $scale === self::SCALE => $minor,
            $scale < self::SCALE => self::widen($minor, $scale),
            default => self::narrow($minor, $scale),
        };

        return $hundredths ?? throw UnsupportedGeideaAmount::notRepresentable($minor, $scale);
    }

    /**
     * Multiply up to hundredths, or null when the result would overflow an integer.
     */
    private static function widen(int $minor, int $scale): ?int
    {
        $factor = (int) (10 ** (self::SCALE - $scale));

        return $minor > intdiv(PHP_INT_MAX, $factor) ? null : $minor * $factor;
    }

    /**
     * Divide down to hundredths, or null when the dropped digits are not all zero or the divisor overflows.
     */
    private static function narrow(int $minor, int $scale): ?int
    {
        $drop = $scale - self::SCALE;

        return match (true) {
            $drop > 18 => null,
            $minor % (10 ** $drop) !== 0 => null,
            default => intdiv($minor, 10 ** $drop),
        };
    }
}
