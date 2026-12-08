<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * A card keyed in by the merchant, held only for the length of the request that sends it to Geidea's
 * direct API.
 *
 * Nothing here is persisted. {@see self::__debugInfo()} keeps the number and security code out of dumps
 * and traces, and the payload it builds is dropped once the request is sent.
 */
final readonly class GeideaCard
{
    /**
     * @param  string  $cardholderName  The name on the card.
     * @param  string  $number  The card number; spaces and dashes are stripped when sent.
     * @param  string  $cvv  The security code.
     * @param  string  $expiryMonth  Two-digit month; a single digit is padded.
     * @param  string  $expiryYear  Two- or four-digit year; the last two digits are sent.
     */
    public function __construct(
        public string $cardholderName,
        public string $number,
        public string $cvv,
        public string $expiryMonth,
        public string $expiryYear,
    ) {}

    /**
     * The last four digits of the card number.
     */
    public function lastFour(): string
    {
        return substr(preg_replace('/\D/', '', $this->number) ?? '', -4);
    }

    /**
     * The card in the shape Geidea's `paymentMethod` field takes it.
     *
     * @return array{cardholderName: string, cardNumber: string, cvv: string, expiryDate: array{month: string, year: string}}
     */
    public function toPayload(): array
    {
        return [
            'cardholderName' => $this->cardholderName,
            'cardNumber' => preg_replace('/\D/', '', $this->number) ?? '',
            'cvv' => $this->cvv,
            'expiryDate' => [
                'month' => str_pad($this->expiryMonth, 2, '0', STR_PAD_LEFT),
                'year' => substr($this->expiryYear, -2),
            ],
        ];
    }

    /**
     * What a dump or trace shows of the card: the masked number only.
     *
     * @return array{number: string}
     */
    public function __debugInfo(): array
    {
        return ['number' => '****'.$this->lastFour()];
    }
}
