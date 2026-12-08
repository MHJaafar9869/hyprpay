<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Command\BinLookupRequest;
use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Command\IncrementAuthorizationRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthEnrollRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthSetupRequest;
use Hyprpay\Payments\Domain\Command\PullFundsRequest;
use Hyprpay\Payments\Domain\Command\PushFundsRequest;
use Hyprpay\Payments\Domain\Command\RefundRequest;
use Hyprpay\Payments\Domain\Command\ReversalRequest;
use Hyprpay\Payments\Domain\Command\ValidatePayerAuthRequest;
use Hyprpay\Payments\Domain\Command\VoidRequest;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\Enums\CybersourceEndpoint;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;

/**
 * Send one call through a gateway over a fake client and report whether its request was replayable.
 *
 * @param  Closure(CybersourceUnifiedCheckoutGateway): mixed  $call
 */
function replayabilityOf(Closure $call): bool
{
    $http = new FakeHttpClient;
    $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    return $http->lastRequest()?->replayable ?? throw new RuntimeException('No request was sent.');
}

it('keeps a CyberSource POST that only reads replayable without a key', function (Closure $call): void {
    expect(replayabilityOf($call))->toBeTrue();
})->with([
    'checkout session' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(2500, 'USD')))],
    'microform session' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->createMicroformSession(new CheckoutSessionRequest(money: Money::minor(2500, 'USD')))],
    'transaction search' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->listTransactionsByReference('ORD-1')],
    'bin lookup' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->lookupBin(new BinLookupRequest(cardNumber: '4111111111111111'))],
    'payer auth setup' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->setupPayerAuth(new PayerAuthSetupRequest(transientToken: 'tok'))],
    'payer auth enrolment' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->enrollPayerAuth(new PayerAuthEnrollRequest(transientToken: 'tok', money: Money::minor(2500, 'USD')))],
    'payer auth validation' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->validatePayerAuth(new ValidatePayerAuthRequest(authenticationTransactionId: 'auth_1', money: Money::minor(2500, 'USD')))],
]);

it('never marks a keyless CyberSource call that moves money as replayable', function (Closure $call): void {
    expect(replayabilityOf($call))->toBeFalse();
})->with([
    'charge' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD')))],
    'capture' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD')))],
    'refund' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->refund(new RefundRequest(transactionId: 'pay_1', money: Money::minor(2500, 'USD')))],
    'refund capture' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->refundCapture(new RefundRequest(transactionId: 'cap_1', money: Money::minor(2500, 'USD')))],
    'increment authorization' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->incrementAuthorization(new IncrementAuthorizationRequest(transactionId: 'auth_1', additionalAmount: Money::minor(500, 'USD')))],
    'void' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->void(new VoidRequest(transactionId: 'pay_1'))],
    'reversal' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->reverseAuthorization(new ReversalRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD')))],
    'push funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->pushFunds(new PushFundsRequest(money: Money::minor(2500, 'USD'), cardNumber: '4111111111111111'))],
    'pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->pullFunds(new PullFundsRequest(money: Money::minor(2500, 'USD'), cardNumber: '4111111111111111'))],
    'subscription reactivation billing missed cycles' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->activateSubscription('sub_1')],
    'subscription reactivation without missed cycles' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->activateSubscription('sub_1', processMissedPayments: false)],
]);

it('marks a pull refund or reversal replayable under the default key its transfer id gives it', function (Closure $call): void {
    expect(replayabilityOf($call))->toBeTrue();
})->with([
    'refund pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->refundPullFunds('aft_1')],
    'reverse pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): mixed => $gateway->reversePullFunds('aft_1')],
]);

it('never resends a subscription reactivation answered 504 through the retrying client', function (): void {
    $fake = (new FakeHttpClient)
        ->queueBody('<html>Gateway Timeout</html>', 504)
        ->queueJson(['id' => 'sub_1', 'status' => 'ACTIVE']);
    $http = new RetryingHttpClient($fake, sleeper: static fn (int $microseconds): null => null);

    expect(fn (): mixed => (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))->activateSubscription('sub_1'))
        ->toThrow(GatewayRequestException::class);

    expect($fake->requestCount())->toBe(1);
});

it('retries a keyless transaction search after a 503', function (): void {
    $fake = (new FakeHttpClient)
        ->queueBody('<html>Service Unavailable</html>', 503)
        ->queueJson(['_embedded' => ['transactionSummaries' => [['id' => 't1', 'status' => 'CAPTURED']]]]);
    $http = new RetryingHttpClient($fake, sleeper: static fn (int $microseconds): null => null);

    $transactions = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))->listTransactionsByReference('ORD-1');

    expect($fake->requestCount())->toBe(2)
        ->and($transactions)->toHaveCount(1);
});

it('reads from a request path whether the endpoint moves money', function (string $path, bool $movesMoney): void {
    expect(CybersourceEndpoint::movesMoneyAt($path))->toBe($movesMoney);
})->with([
    'a charge' => ['/pts/v2/payments', true],
    'an increment' => ['/pts/v2/payments/7000000000000000001', true],
    'a refund' => ['/pts/v2/payments/7000000000000000001/refunds', true],
    'a pull reversal' => ['/pts/v1/pull-funds-transfer/aft_1/reversal', true],
    'a subscription' => ['/rbs/v1/subscriptions', true],
    'a subscription reactivation' => ['/rbs/v1/subscriptions/sub_1/activate?processMissedPayments=false', true],
    'a subscription suspension' => ['/rbs/v1/subscriptions/sub_1/suspend', false],
    'a search' => ['/tss/v2/searches', false],
    'a payout rate quote' => ['/pts/v2/payouts/fx-rates', false],
    'a payout query' => ['/pts/v2/payouts/transaction-query/oct_1', false],
    'a payment status refresh' => ['/pts/v2/refresh-payment-status/7000000000000000001', false],
    'a plan code' => ['/rbs/v1/plans/code', false],
    'a query string' => ['/pts/v2/payments/7000000000000000001/captures?debug=1', true],
    'a nested path that is no endpoint' => ['/pts/v2/payments/1/2', false],
]);
