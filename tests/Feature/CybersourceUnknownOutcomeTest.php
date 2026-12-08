<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CreditRequest;
use Hyprpay\Payments\Domain\Command\StoredCredentialChargeRequest;
use Hyprpay\Payments\Domain\Command\WalletChargeRequest;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Enum\WalletType;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\ValueObject\EncryptedWalletToken;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * An HttpClient that records each request and throws the given failure for it, the way
 * Laravel's HTTP client does when no response came back.
 */
function unknownOutcomeThrowingClient(Throwable $failure): HttpClient
{
    return new class($failure) implements HttpClient
    {
        /**
         * @var array<int, HttpRequest>
         */
        public array $recorded = [];

        public function __construct(private readonly Throwable $failure) {}

        public function send(HttpRequest $request): HttpResponse
        {
            $this->recorded[] = $request;

            throw $this->failure;
        }
    };
}

/**
 * A read timeout after the request went out: Laravel's wrapper around Guzzle's timeout.
 */
function unknownOutcomeReadTimeout(): ConnectionException
{
    return new ConnectionException(
        'cURL error 28: Operation timed out',
        0,
        new NetworkTimeoutException('cURL error 28: Operation timed out', new Request('POST', 'https://apitest.cybersource.com/pts/v2/payments')),
    );
}

/**
 * A refused connection: Laravel's wrapper around Guzzle's connect failure. Nothing was sent.
 */
function unknownOutcomeConnectionRefused(): ConnectionException
{
    return new ConnectionException(
        'cURL error 7: Failed to connect',
        0,
        new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'https://apitest.cybersource.com/pts/v2/payments')),
    );
}

/**
 * Every CyberSource call that moves money and maps its answer to a PaymentResult.
 *
 * @return array<string, array{Closure(CybersourceUnifiedCheckoutGateway): PaymentResult}>
 */
function unknownOutcomeMoneyCalls(): array
{
    $money = Money::minor(2500, 'USD');

    return [
        'charge' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->charge(new ChargeRequest(transientToken: 'tok', money: $money, orderReference: 'ORD-1'))],
        'capture' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: $money))],
        'stored credential' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->chargeStoredCredential(new StoredCredentialChargeRequest(paymentInstrumentId: 'pi_1', money: $money, orderReference: 'ORD-1'))],
        'wallet' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->chargeWallet(new WalletChargeRequest(token: new EncryptedWalletToken('{"data":"x"}'), wallet: WalletType::ApplePay, money: $money, orderReference: 'ORD-1'))],
        'credit' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->creditPayment(new CreditRequest(money: $money, paymentInstrumentId: 'pi_1', orderReference: 'ORD-1'))],
    ];
}

it('holds a money call CyberSource answered 504 as pending with an unknown outcome', function (Closure $call): void {
    $http = (new FakeHttpClient)->queueBody('<html>Gateway Timeout</html>', 504);

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->success)->toBeFalse()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeMoneyCalls());

it('holds a money call whose answer was lost after it was sent as pending', function (Closure $call): void {
    $http = unknownOutcomeThrowingClient(unknownOutcomeReadTimeout());

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->raw)->toBe([]);
})->with(unknownOutcomeMoneyCalls());

it('still fails a money call whose connection never opened', function (Closure $call): void {
    $http = unknownOutcomeThrowingClient(unknownOutcomeConnectionRefused());

    expect(fn (): PaymentResult => $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http)))
        ->toThrow(ConnectionException::class);
})->with(unknownOutcomeMoneyCalls());

it('holds a charge CyberSource answered with a server timeout as pending', function (): void {
    $http = (new FakeHttpClient)->queueJson(['status' => 'SERVER_ERROR', 'reason' => 'SERVER_TIMEOUT', 'message' => 'Server timeout'], 502);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD')));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->code)->toBe('SERVER_TIMEOUT');
});

it('does not read a processor timeout in a 2xx answer as a decline', function (): void {
    $http = (new FakeHttpClient)->queueJson([
        'id' => '7000000000000000001',
        'status' => 'DECLINED',
        'errorInformation' => ['reason' => 'PROCESSOR_TIMEOUT', 'message' => 'Processor timeout'],
    ], 201);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD')));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->transactionId)->toBe('7000000000000000001')
        ->and($result->code)->toBe('PROCESSOR_TIMEOUT');
});

it('keeps a real decline and a rejected request as they were', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(['id' => 't1', 'status' => 'DECLINED', 'errorInformation' => ['reason' => 'INSUFFICIENT_FUND']], 201)
        ->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD'], 400);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);
    $request = new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'));

    $declined = $gateway->charge($request);

    expect($declined->status)->toBe(PaymentStatus::Declined)
        ->and($declined->outcomeUnknown)->toBeFalse()
        ->and(fn (): PaymentResult => $gateway->charge($request))->toThrow(GatewayRequestException::class);
});

it('marks a keyless CyberSource write as not replayable and a keyed one as replayable', function (): void {
    $http = new FakeHttpClient;
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);

    $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD')));
    $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD'), idempotencyKey: 'cap-1'));
    $gateway->getTransaction('t1');

    [$keyless, $keyed, $read] = $http->recorded();

    expect($keyless->replayable)->toBeFalse()
        ->and($keyed->replayable)->toBeTrue()
        ->and($read->replayable)->toBeTrue();
});

it('never resends a keyless capture that got a 504 through the retrying client', function (): void {
    $fake = (new FakeHttpClient)
        ->queueBody('', 504)
        ->queueJson(['id' => 'cap_1', 'status' => 'PENDING'], 201);
    $http = new RetryingHttpClient($fake, sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD')));

    expect($fake->requestCount())->toBe(1)
        ->and($result->outcomeUnknown)->toBeTrue();
});
