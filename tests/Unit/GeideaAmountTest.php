<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAmount;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\UnsupportedGeideaAmount;

it('writes minor units as the exact two-decimal major amount', function (int $minor, string $currency, string $decimal): void {
    $amount = GeideaAmount::fromMoney(Money::minor($minor, $currency));

    expect($amount->decimal())->toBe($decimal)
        ->and($amount->currencyCode())->toBe($currency);
})->with([
    'EGP piastres' => [12345, 'EGP', '123.45'],
    'one piastre' => [1, 'EGP', '0.01'],
    'whole pounds' => [185000, 'EGP', '1850.00'],
    'ten piastres keep the trailing zero' => [1050, 'SAR', '10.50'],
    'USD cents' => [99, 'USD', '0.99'],
]);

it('splices the amount into an encoded body as its exact decimal text, whatever the float precision', function (): void {
    $amount = GeideaAmount::fromMoney(Money::minor(10, 'EGP'));
    $previous = ini_get('serialize_precision');
    ini_set('serialize_precision', '17');

    try {
        $json = GeideaAmount::spliceInto((string) json_encode(['amount' => $amount->jsonToken(), 'note' => 'x']));
    } finally {
        ini_set('serialize_precision', (string) $previous);
    }

    expect($json)->toBe('{"amount":0.10,"note":"x"}');
});

it('widens a scale below two and narrows a higher one only when no digit is lost', function (): void {
    expect(GeideaAmount::fromMoney(Money::minor(1850, 'EGP', 0))->decimal())->toBe('1850.00')
        ->and(GeideaAmount::fromMoney(Money::minor(185, 'EGP', 1))->decimal())->toBe('18.50')
        ->and(GeideaAmount::fromMoney(Money::minor(12350, 'EGP', 3))->decimal())->toBe('12.35');
});

it('refuses an amount whose extra digits would have to be rounded away', function (): void {
    expect(fn (): GeideaAmount => GeideaAmount::fromMoney(Money::minor(12345, 'EGP', 3)))
        ->toThrow(UnsupportedGeideaAmount::class);
});

it('refuses an amount too large to be widened without overflowing', function (): void {
    expect(fn (): GeideaAmount => GeideaAmount::fromMoney(Money::minor(PHP_INT_MAX, 'EGP', 0)))
        ->toThrow(UnsupportedGeideaAmount::class);
});

it('refuses the three-decimal currencies Geidea cannot take in two places', function (string $currency): void {
    expect(fn (): GeideaAmount => GeideaAmount::fromMoney(Money::minor(1234, $currency, 3)))
        ->toThrow(UnsupportedGeideaAmount::class, 'does not accept');
})->with(['KWD', 'BHD', 'OMR', 'JPY']);

it('refuses an amount of zero or less', function (int $minor): void {
    expect(fn (): GeideaAmount => GeideaAmount::fromMoney(Money::minor($minor, 'EGP')))
        ->toThrow(UnsupportedGeideaAmount::class);
})->with([0, -100]);

it('reads an amount Geidea reports back into minor units', function (mixed $reported, ?int $minor): void {
    expect(GeideaAmount::minorFromReported($reported))->toBe($minor);
})->with([
    'string with two places' => ['123.45', 12345],
    'string with one place' => ['10.5', 1050],
    'whole string' => ['10', 1000],
    'float' => [123.45, 12345],
    'int' => [7, 700],
    'three places cannot be read exactly' => ['1.234', null],
    'not a number' => ['abc', null],
    'negative' => ['-1.00', null],
    'null' => [null, null],
]);

it('brings a reported amount back as SDK money in minor units', function (): void {
    $amount = GeideaAmount::fromMoney(Money::minor(12345, 'EGP'));

    expect($amount->toMoney()->minorAmount)->toBe(12345)
        ->and($amount->toMoney()->scale)->toBe(2)
        ->and($amount->toMoney()->toDecimalString())->toBe('123.45');
});

it('splices only the amount keys, leaving the same text under any other key a string', function (): void {
    $token = GeideaAmount::fromMoney(Money::minor(100, 'EGP'))->jsonToken();
    $json = GeideaAmount::spliceInto((string) json_encode(['amount' => $token, 'captureAmount' => $token, 'refundAmount' => $token, 'note' => $token, 'text' => 'a"'.$token]));

    expect($json)->toBe('{"amount":1.00,"captureAmount":1.00,"refundAmount":1.00,"note":"__GEIDEA_AMOUNT_1.00__","text":"a\"__GEIDEA_AMOUNT_1.00__"}');
});
