<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSignature;

/**
 * Credentials with obviously fake keys; the public key is the merchant id and the API password the shared secret.
 */
function geideaSigningCredentials(): GatewayCredentials
{
    return new GatewayCredentials(
        host: 'api.merchant.geidea.net',
        merchantId: 'test_public_key',
        apiKeyId: '',
        sharedSecret: 'test_api_password',
    );
}

it('produces the golden session signature for fixed inputs', function (): void {
    expect(GeideaSignature::forSession(geideaSigningCredentials(), '123.45', 'EGP', 'ORDER-1', '2026/01/02 03:04:05'))
        ->toBe('lw+PG5E5mFZoQFHdF0C9TCviR/nE+rAXy4CpclkI3jY=');
});

it('produces the golden refund signature, timestamp first', function (): void {
    expect(GeideaSignature::forRefund(geideaSigningCredentials(), '2026/01/02 03:04:05', '50.00', 'ord-123'))
        ->toBe('IyZUwiHBEZ0B0zdlTMBJHQCCzTMlKCzJ4YMqQ5ZIDz8=');
});

it('produces the golden saved-card charge signature over key, session and timestamp', function (): void {
    expect(GeideaSignature::forTokenPayment(geideaSigningCredentials(), 'sess-1', '2026/01/02 03:04:05'))
        ->toBe('3FnqY347i8nwfpwJVwilZDn2tCz4WN9ew6M0CqU2NCI=');
});

it('produces the golden callback signature, keyed with the API password or a separate secret', function (): void {
    $sign = fn (string $secret): string => GeideaSignature::forCallback(
        geideaSigningCredentials(),
        $secret,
        '123.45',
        'EGP',
        'ord-123',
        'Success',
        'ORDER-1',
        '2026/01/02 03:04:05',
    );

    expect($sign('test_api_password'))->toBe('Fzv+b6HFiwuI/zh+BT6cV+mScxU8c8EePSYh4JcaOL4=')
        ->and($sign('test_callback_secret'))->toBe('aB2yLs39QspSjMzV5Y/7f5GplkwkA7uho08R+dtqoAo=');
});

it('compares signatures in constant time and refuses a blank one', function (): void {
    expect(GeideaSignature::matches('abc', 'abc'))->toBeTrue()
        ->and(GeideaSignature::matches('abc', 'abd'))->toBeFalse()
        ->and(GeideaSignature::matches('abc', ''))->toBeFalse()
        ->and(GeideaSignature::matches('abc', null))->toBeFalse();
});

it("writes the timestamp in UTC in Geidea's format whatever the moment's zone", function (): void {
    $moment = new DateTimeImmutable('2026-01-02 05:04:05', new DateTimeZone('Africa/Cairo'));

    expect(GeideaSignature::timestamp($moment))->toBe('2026/01/02 03:04:05');
});
