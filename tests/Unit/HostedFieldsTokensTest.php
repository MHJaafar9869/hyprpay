<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;

/**
 * Replace one claim in a signed token while keeping its original signature.
 */
function tamperedHostedFieldsToken(string $token, string $claim, mixed $value): string
{
    [$header, $payload, $signature] = explode('.', $token);
    $claims = json_decode(JWT::urlsafeB64Decode($payload), true);
    $claims[$claim] = $value;

    return $header.'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.'.$signature;
}

it('signs a session into a token that verifies back to the same session', function (): void {
    $tokens = new HostedFieldsTokens('test-secret');
    $session = hostedFieldsSession(['capture' => false, 'requirePayerAuth' => false]);

    $verified = $tokens->verify($tokens->issue($session), 'https://shop.example.com');

    expect($verified->id)->toBe('session-1')
        ->and($verified->reference)->toBe('ORDER-1')
        ->and($verified->money->minorAmount)->toBe(25000)
        ->and($verified->money->currency)->toBe('USD')
        ->and($verified->money->scale)->toBe(2)
        ->and($verified->gateway)->toBe(GatewayName::CybersourceUnifiedCheckout)
        ->and($verified->origin)->toBe('https://shop.example.com')
        ->and($verified->expiresAt->getTimestamp())->toBe($session->expiresAt->getTimestamp())
        ->and($verified->capture)->toBeFalse()
        ->and($verified->requirePayerAuth)->toBeFalse()
        ->and($verified->returnUrl)->toBe('https://shop.example.com/3ds/return');
});

it('accepts the bound origin however its spelling varies', function (string $origin): void {
    $tokens = new HostedFieldsTokens('test-secret');

    expect($tokens->verify($tokens->issue(hostedFieldsSession()), $origin)->origin)->toBe('https://shop.example.com');
})->with([
    'exact' => 'https://shop.example.com',
    'upper case host' => 'https://SHOP.example.com',
    'explicit default port' => 'https://shop.example.com:443',
    'trailing slash' => 'https://shop.example.com/',
]);

it('refuses a token whose claims were changed after signing', function (string $claim, mixed $value): void {
    $tokens = new HostedFieldsTokens('test-secret');
    $token = tamperedHostedFieldsToken($tokens->issue(hostedFieldsSession()), $claim, $value);

    expect(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verify($token, 'https://shop.example.com')))
        ->toBe(HostedFieldsError::SessionInvalid);
})->with([
    'amount' => ['amount', 1],
    'reference' => ['reference', 'ORDER-2'],
    'origin' => ['origin', 'https://evil.example.com'],
    'payer auth requirement' => ['payer_auth', false],
]);

it('refuses a token signed with another secret', function (): void {
    $token = (new HostedFieldsTokens('another-secret'))->issue(hostedFieldsSession());

    expect(hostedFieldsError(fn (): HostedFieldsSession => (new HostedFieldsTokens('test-secret'))->verify($token, 'https://shop.example.com')))
        ->toBe(HostedFieldsError::SessionInvalid);
});

it('refuses an unsigned token, even with well-formed claims', function (): void {
    $tokens = new HostedFieldsTokens('test-secret');
    [, $payload] = explode('.', $tokens->issue(hostedFieldsSession()));
    $unsigned = JWT::urlsafeB64Encode('{"alg":"none","typ":"JWT"}').'.'.$payload.'.';

    expect(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verify($unsigned, 'https://shop.example.com')))
        ->toBe(HostedFieldsError::SessionInvalid);
});

it('refuses a missing token as invalid', function (): void {
    expect(hostedFieldsError(fn (): HostedFieldsSession => (new HostedFieldsTokens('test-secret'))->verify('', 'https://shop.example.com')))
        ->toBe(HostedFieldsError::SessionInvalid);
});

it('refuses an expired token as expired, not invalid', function (): void {
    $tokens = new HostedFieldsTokens('test-secret');
    $token = $tokens->issue(hostedFieldsSession(['expiresAt' => new DateTimeImmutable('-1 minute')]));

    expect(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verify($token, 'https://shop.example.com')))
        ->toBe(HostedFieldsError::SessionExpired);
});

it('verifies an expired token, ignoring only its expiry, for a replay', function (): void {
    $tokens = new HostedFieldsTokens('test-secret');
    $expired = $tokens->issue(hostedFieldsSession(['expiresAt' => new DateTimeImmutable('-1 minute')]));

    $session = $tokens->verifyIgnoringExpiry($expired, 'https://shop.example.com');

    expect($session->id)->toBe('session-1')
        ->and($session->isExpired())->toBeTrue()
        ->and(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verifyIgnoringExpiry($expired, 'https://evil.example.com')))->toBe(HostedFieldsError::OriginNotAllowed)
        ->and(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verifyIgnoringExpiry(tamperedHostedFieldsToken($expired, 'amount', 1), 'https://shop.example.com')))->toBe(HostedFieldsError::SessionInvalid)
        ->and(hostedFieldsError(fn (): HostedFieldsSession => (new HostedFieldsTokens('another-secret'))->verifyIgnoringExpiry($expired, 'https://shop.example.com')))->toBe(HostedFieldsError::SessionInvalid);
});

it('refuses a token presented from any origin but the bound one', function (?string $origin): void {
    $tokens = new HostedFieldsTokens('test-secret');
    $token = $tokens->issue(hostedFieldsSession());

    expect(hostedFieldsError(fn (): HostedFieldsSession => $tokens->verify($token, $origin)))
        ->toBe(HostedFieldsError::OriginNotAllowed);
})->with([
    'another site' => 'https://evil.example.com',
    'a subdomain' => 'https://pay.shop.example.com',
    'plain http' => 'http://shop.example.com',
    'another port' => 'https://shop.example.com:8443',
    'an opaque origin' => 'null',
    'no origin header' => null,
]);

it('refuses to sign or verify without a secret', function (): void {
    $token = (new HostedFieldsTokens('test-secret'))->issue(hostedFieldsSession());

    expect(fn (): string => (new HostedFieldsTokens(''))->issue(hostedFieldsSession()))->toThrow(LogicException::class)
        ->and(fn (): HostedFieldsSession => (new HostedFieldsTokens(''))->verify($token, 'https://shop.example.com'))->toThrow(LogicException::class);
});

it('normalizes an origin to the form a browser sends, or refuses it', function (?string $origin, ?string $expected): void {
    expect(HostedFieldsSession::normalizeOrigin($origin))->toBe($expected);
})->with([
    'bare' => ['https://shop.example.com', 'https://shop.example.com'],
    'mixed case' => ['HTTPS://Shop.Example.com', 'https://shop.example.com'],
    'default https port' => ['https://shop.example.com:443', 'https://shop.example.com'],
    'default http port' => ['http://localhost:80', 'http://localhost'],
    'custom port' => ['http://localhost:8000', 'http://localhost:8000'],
    'trailing slash' => ['https://shop.example.com/', 'https://shop.example.com'],
    'a path' => ['https://shop.example.com/checkout', null],
    'a query' => ['https://shop.example.com?a=1', null],
    'credentials' => ['https://user:pass@shop.example.com', null],
    'no scheme' => ['shop.example.com', null],
    'another scheme' => ['ftp://shop.example.com', null],
    'opaque' => ['null', null],
    'empty' => ['', null],
    'missing' => [null, null],
]);
