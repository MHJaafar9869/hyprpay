<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthEnrollRequest;
use Hyprpay\Payments\Domain\Command\ValidatePayerAuthRequest;
use Hyprpay\Payments\Domain\Exception\PaymentVerificationException;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;

/**
 * A frictionless, fully authenticated CyberSource enrolment answer, with the challenge
 * plumbing a payment must not carry beside the outcome fields it must.
 *
 * @return array<string, mixed>
 */
function proofEnrollmentAnswer(): array
{
    return [
        'status' => 'AUTHENTICATION_SUCCESSFUL',
        'consumerAuthenticationInformation' => [
            'cavv' => 'server-cavv',
            'eci' => '05',
            'eciRaw' => '05',
            'xid' => 'server-xid',
            'paresStatus' => 'Y',
            'veresEnrolled' => 'Y',
            'specificationVersion' => '2.2.0',
            'directoryServerTransactionId' => 'ds-1',
            'authenticationTransactionId' => 'auth-1',
            'accessToken' => 'acs-access-token',
            'acsUrl' => 'https://acs.test',
        ],
    ];
}

/**
 * Enrol the given token against a fake gateway and return the gateway, its fake HTTP client
 * and the result CyberSource gave.
 *
 * @return array{CybersourceUnifiedCheckoutGateway, FakeHttpClient, PayerAuthResult}
 */
function proofEnrolledFor(string $transientToken): array
{
    $http = (new FakeHttpClient)->queueJson(proofEnrollmentAnswer(), 201);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);

    $result = $gateway->enrollPayerAuth(new PayerAuthEnrollRequest(transientToken: $transientToken, money: Money::minor(2599, 'USD')));

    return [$gateway, $http, $result];
}

it('records the fingerprint of the token a 3-D Secure result was obtained for', function (): void {
    [, , $result] = proofEnrolledFor('token-a');

    expect($result->transientTokenFingerprint)->toBe(hash('sha256', 'token-a'))
        ->and($result->isFor('token-a'))->toBeTrue()
        ->and($result->isFor('token-b'))->toBeFalse();
});

it('refuses a charge whose token is not the one the 3-D Secure result was obtained for, before any call', function (): void {
    [$gateway, $http, $result] = proofEnrolledFor('token-a');

    expect(fn (): PaymentResult => $gateway->charge(new ChargeRequest(
        transientToken: 'token-b',
        money: Money::minor(2599, 'USD'),
        payerAuthResult: $result,
    )))->toThrow(PaymentVerificationException::class);

    expect($http->requestCount())->toBe(1);
});

it('builds the charge proof only from the server result, never from the raw array', function (): void {
    [$gateway, $http, $result] = proofEnrolledFor('token-a');
    $http->queueJson(['id' => 'pay_1', 'status' => 'AUTHORIZED'], 201);

    $gateway->charge(new ChargeRequest(
        transientToken: 'token-a',
        money: Money::minor(2599, 'USD'),
        consumerAuthentication: ['cavv' => 'browser-cavv', 'eciRaw' => '05', 'paresStatus' => 'Y'],
        payerAuthResult: $result,
    ));

    $body = json_decode((string) $http->lastRequest()?->body, true);

    expect($body['consumerAuthenticationInformation'])->toBe([
        'cavv' => 'server-cavv',
        'eciRaw' => '05',
        'xid' => 'server-xid',
        'paresStatus' => 'Y',
        'veresEnrolled' => 'Y',
        'authenticationTransactionId' => 'auth-1',
        'directoryServerTransactionId' => 'ds-1',
        'paSpecificationVersion' => '2.2.0',
    ]);
});

it('refuses a result validated without the token as proof for any charge', function (): void {
    $http = (new FakeHttpClient)->queueJson(proofEnrollmentAnswer(), 201);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);

    $result = $gateway->validatePayerAuth(new ValidatePayerAuthRequest(authenticationTransactionId: 'auth-1', money: Money::minor(2599, 'USD')));

    expect($result->transientTokenFingerprint)->toBeNull()
        ->and(fn (): PaymentResult => $gateway->charge(new ChargeRequest(
            transientToken: 'token-a',
            money: Money::minor(2599, 'USD'),
            payerAuthResult: $result,
        )))->toThrow(PaymentVerificationException::class);
});

it('still forwards the raw consumer-authentication array when no result is given', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'pay_1', 'status' => 'AUTHORIZED'], 201);

    (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))->charge(new ChargeRequest(
        transientToken: 'token-a',
        money: Money::minor(2599, 'USD'),
        consumerAuthentication: ['cavv' => 'caller-cavv', 'eciRaw' => '05'],
    ));

    $body = json_decode((string) $http->lastRequest()?->body, true);

    expect($body['consumerAuthenticationInformation'])->toBe(['cavv' => 'caller-cavv', 'eciRaw' => '05']);
});

it('refuses a 3-D Secure result that does not prove the payer was authenticated, before any call', function (array $answer): void {
    $http = (new FakeHttpClient)->queueJson($answer, 201);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);
    $result = $gateway->enrollPayerAuth(new PayerAuthEnrollRequest(transientToken: 'token-a', money: Money::minor(2599, 'USD')));

    expect(fn (): PaymentResult => $gateway->charge(new ChargeRequest(
        transientToken: 'token-a',
        money: Money::minor(2599, 'USD'),
        payerAuthResult: $result,
    )))->toThrow(PaymentVerificationException::class, 'does not prove the payer was authenticated');

    expect($http->requestCount())->toBe(1);
})->with([
    'a challenge still pending' => [[
        'status' => 'PENDING_AUTHENTICATION',
        'consumerAuthenticationInformation' => [
            'stepUpUrl' => 'https://acs.test/challenge',
            'accessToken' => 'acs-access-token',
            'veresEnrolled' => 'Y',
            'authenticationTransactionId' => 'auth-2',
            'specificationVersion' => '2.2.0',
        ],
    ]],
    'a failed authentication' => [[
        'status' => 'AUTHENTICATION_FAILED',
        'consumerAuthenticationInformation' => ['eciRaw' => '07', 'paresStatus' => 'N', 'authenticationTransactionId' => 'auth-3'],
    ]],
    'an attempted authentication (ECI 06)' => [[
        'status' => 'AUTHENTICATION_SUCCESSFUL',
        'consumerAuthenticationInformation' => ['cavv' => 'attempt-cavv', 'eciRaw' => '06', 'paresStatus' => 'A'],
    ]],
    'a pending authentication with no step-up URL' => [[
        'status' => 'PENDING_AUTHENTICATION',
        'consumerAuthenticationInformation' => [
            'accessToken' => 'acs-access-token',
            'veresEnrolled' => 'Y',
            'authenticationTransactionId' => 'auth-4',
            'specificationVersion' => '2.2.0',
        ],
    ]],
    'a pending challenge in the older ACS URL and PAReq shape' => [[
        'status' => 'PENDING_AUTHENTICATION',
        'consumerAuthenticationInformation' => [
            'acsUrl' => 'https://acs.test/pareq',
            'pareq' => 'pareq-value',
            'veresEnrolled' => 'Y',
            'xid' => 'xid-5',
            'authenticationTransactionId' => 'auth-5',
            'specificationVersion' => '1.0.2',
        ],
    ]],
]);

/**
 * Charge token-a with the result of a frictionless enrolment whose answer carries the given extra
 * consumer-authentication fields, and return the processingInformation block that was sent.
 *
 * @param  array<string, string>  $extraFields
 * @return array<string, mixed>
 */
function proofChargeProcessing(array $extraFields, ?string $commerceIndicator = null): array
{
    $answer = proofEnrollmentAnswer();
    $answer['consumerAuthenticationInformation'] = [...$answer['consumerAuthenticationInformation'], ...$extraFields];

    $http = (new FakeHttpClient)->queueJson($answer, 201)->queueJson(['id' => 'pay_1', 'status' => 'AUTHORIZED'], 201);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);
    $result = $gateway->enrollPayerAuth(new PayerAuthEnrollRequest(transientToken: 'token-a', money: Money::minor(2599, 'USD')));

    $gateway->charge(new ChargeRequest(
        transientToken: 'token-a',
        money: Money::minor(2599, 'USD'),
        commerceIndicator: $commerceIndicator,
        payerAuthResult: $result,
    ));

    return json_decode((string) $http->lastRequest()?->body, true)['processingInformation'];
}

it('takes the commerce indicator from the 3-D Secure result when the charge sets none', function (array $extraFields, string $expected): void {
    expect(proofChargeProcessing($extraFields)['commerceIndicator'] ?? null)->toBe($expected);
})->with([
    'its indicator' => [['indicator' => 'vbv', 'ecommerceIndicator' => 'internet'], 'vbv'],
    'its ecommerce indicator, when it has no indicator' => [['ecommerceIndicator' => 'spa'], 'spa'],
]);

it('keeps the commerce indicator the charge sets over the one the result calls for', function (): void {
    expect(proofChargeProcessing(['indicator' => 'vbv'], 'internet')['commerceIndicator'])->toBe('internet');
});

it('sends no commerce indicator of its own on the raw consumer-authentication path', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'pay_1', 'status' => 'AUTHORIZED'], 201);

    (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))->charge(new ChargeRequest(
        transientToken: 'token-a',
        money: Money::minor(2599, 'USD'),
        consumerAuthentication: ['cavv' => 'caller-cavv', 'eciRaw' => '05', 'indicator' => 'vbv'],
    ));

    $body = json_decode((string) $http->lastRequest()?->body, true);

    expect($body['processingInformation'])->not->toHaveKey('commerceIndicator');
});
