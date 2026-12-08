<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Command\CreditRequest;
use Hyprpay\Payments\Domain\Command\IncrementAuthorizationRequest;
use Hyprpay\Payments\Domain\Command\PullFundsRequest;
use Hyprpay\Payments\Domain\Command\PushFundsRequest;
use Hyprpay\Payments\Domain\Command\TimeoutVoidRequest;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\Fawry\FawryGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;

function cybersourceWith(FakeHttpClient $http): CybersourceUnifiedCheckoutGateway
{
    return new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);
}

it('sends the CyberSource idempotency header from an explicit key', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 't', 'status' => 'AUTHORIZED']);

    cybersourceWith($http)->charge(new ChargeRequest(
        transientToken: 'tok',
        money: Money::minor(1000, 'USD'),
        idempotencyKey: 'idem-123',
    ));

    expect($http->lastRequest()?->header('v-c-idempotency-id'))->toBe('idem-123');
});

it('defaults the CyberSource idempotency key to the order reference', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 't', 'status' => 'AUTHORIZED']);

    cybersourceWith($http)->charge(new ChargeRequest(
        transientToken: 'tok',
        money: Money::minor(1000, 'USD'),
        orderReference: 'ORD-9',
    ));

    expect($http->lastRequest()?->header('v-c-idempotency-id'))->toBe('ORD-9');
});

it('omits the CyberSource idempotency header when no key or order reference is given', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 't', 'status' => 'AUTHORIZED']);

    cybersourceWith($http)->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(1000, 'USD')));

    expect($http->lastRequest()?->header('v-c-idempotency-id'))->toBeNull();
});

/**
 * The idempotency key each request a fake CyberSource client recorded was sent with.
 *
 * @return list<string|null>
 */
function idempotencyKeysSent(FakeHttpClient $http): array
{
    return array_map(static fn (HttpRequest $request): ?string => $request->header('v-c-idempotency-id'), $http->recorded());
}

it('never sends a timeout void or reversal under the key of the transfer it undoes', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->pushFunds(new PushFundsRequest(money: Money::minor(1000, 'USD'), cardNumber: '4111111111111111', merchantTransactionId: 'mtid-1'));
    $gateway->timeoutVoid(new TimeoutVoidRequest(merchantTransactionId: 'mtid-1'));
    $gateway->timeoutReversal(new TimeoutVoidRequest(merchantTransactionId: 'mtid-1'));
    $gateway->timeoutVoid(new TimeoutVoidRequest(merchantTransactionId: 'mtid-1', idempotencyKey: 'own-key'));

    expect(idempotencyKeysSent($http))->toBe(['push-funds:mtid-1', 'timeout-void:mtid-1', 'timeout-reversal:mtid-1', 'own-key']);
});

it('never sends a pull refund or reversal under the key of the pull it undoes', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->pullFunds(new PullFundsRequest(money: Money::minor(1000, 'USD'), cardNumber: '4111111111111111', orderReference: 'TRANSFER-1'));
    $gateway->refundPullFunds('aft_1', 'TRANSFER-1');
    $gateway->reversePullFunds('aft_1', 'TRANSFER-1');
    $gateway->refundPullFunds('aft_1', 'TRANSFER-1', 'own-key');

    expect(idempotencyKeysSent($http))->toBe(['pull-funds:TRANSFER-1', 'refund-pull-funds:aft_1', 'reverse-pull-funds:aft_1', 'own-key']);
});

it('never sends a pull, a push and a charge on one order under the same key', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->pullFunds(new PullFundsRequest(money: Money::minor(1000, 'USD'), cardNumber: '4111111111111111', orderReference: 'ORD-1'));
    $gateway->pushFunds(new PushFundsRequest(money: Money::minor(1000, 'USD'), cardNumber: '4111111111111111', orderReference: 'ORD-1'));
    $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(1000, 'USD'), orderReference: 'ORD-1'));
    $gateway->pushFunds(new PushFundsRequest(money: Money::minor(1000, 'USD'), cardNumber: '4111111111111111', orderReference: 'ORD-1', idempotencyKey: 'own-key'));

    expect(idempotencyKeysSent($http))->toBe(['pull-funds:ORD-1', 'push-funds:ORD-1', 'ORD-1', 'own-key']);
});

it('refunds and reverses two pulls on one order under keys of their own', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->refundPullFunds('aft_1', 'ORD-1');
    $gateway->refundPullFunds('aft_2', 'ORD-1');
    $gateway->reversePullFunds('aft_1', 'ORD-1');
    $gateway->reversePullFunds('aft_2', 'ORD-1');

    expect(idempotencyKeysSent($http))->toBe(['refund-pull-funds:aft_1', 'refund-pull-funds:aft_2', 'reverse-pull-funds:aft_1', 'reverse-pull-funds:aft_2']);
});

it('never sends a credit under the key of the charge on the same order', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(10000, 'USD'), orderReference: 'ORD-1'));
    $gateway->creditPayment(new CreditRequest(money: Money::minor(500, 'USD'), paymentInstrumentId: 'pi_1', orderReference: 'ORD-1'));
    $gateway->creditPayment(new CreditRequest(money: Money::minor(500, 'USD'), paymentInstrumentId: 'pi_1', orderReference: 'ORD-1', idempotencyKey: 'own-key'));
    $gateway->creditPayment(new CreditRequest(money: Money::minor(500, 'USD'), paymentInstrumentId: 'pi_1'));

    expect(idempotencyKeysSent($http))->toBe(['ORD-1', 'credit:ORD-1', 'own-key', null])
        ->and($http->recorded()[3]->replayable)->toBeFalse();
});

it('sends an increment under its own key only, never the key of the authorization or another increment', function (): void {
    $http = new FakeHttpClient;
    $gateway = cybersourceWith($http);

    $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(10000, 'USD'), capture: false, orderReference: 'ORD-1'));
    $gateway->incrementAuthorization(new IncrementAuthorizationRequest(transactionId: 'auth_1', additionalAmount: Money::minor(500, 'USD'), orderReference: 'ORD-1'));
    $gateway->incrementAuthorization(new IncrementAuthorizationRequest(transactionId: 'auth_1', additionalAmount: Money::minor(500, 'USD'), orderReference: 'ORD-1'));
    $gateway->incrementAuthorization(new IncrementAuthorizationRequest(transactionId: 'auth_1', additionalAmount: Money::minor(500, 'USD'), orderReference: 'ORD-1', idempotencyKey: 'increment:ORD-1:3'));

    expect(idempotencyKeysSent($http))->toBe(['ORD-1', null, null, 'increment:ORD-1:3']);
});

it('builds an identical CyberSource charge body on repeated calls', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(['id' => 't', 'status' => 'AUTHORIZED'])
        ->queueJson(['id' => 't', 'status' => 'AUTHORIZED']);
    $gateway = cybersourceWith($http);
    $request = new ChargeRequest(transientToken: 'tok', money: Money::minor(2599, 'USD'), orderReference: 'ORD-1');

    $gateway->charge($request);
    $gateway->charge($request);

    expect($http->recorded()[0]->body)->toBe($http->recorded()[1]->body);
});

it('builds an identical Fawry request with a stable merchant reference on repeated calls', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(['statusCode' => 200, 'referenceNumber' => 'r'])
        ->queueJson(['statusCode' => 200, 'referenceNumber' => 'r']);
    $gateway = new FawryGateway(testCredentials(), $http);
    $request = new CheckoutSessionRequest(money: Money::minor(10000, 'EGP'), orderReference: 'ORD-1', paymentMethod: 'PAYATFAWRY');

    $gateway->createCheckoutSession($request);
    $gateway->createCheckoutSession($request);

    expect($http->recorded()[0]->body)->toBe($http->recorded()[1]->body)
        ->and(json_decode((string) $http->recorded()[0]->body, true)['merchantRefNum'])->toBe('ORD-1');
});
