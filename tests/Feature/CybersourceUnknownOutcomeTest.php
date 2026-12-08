<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CreditRequest;
use Hyprpay\Payments\Domain\Command\IncrementAuthorizationRequest;
use Hyprpay\Payments\Domain\Command\PullFundsRequest;
use Hyprpay\Payments\Domain\Command\PushFundsRequest;
use Hyprpay\Payments\Domain\Command\RefundRequest;
use Hyprpay\Payments\Domain\Command\ReversalRequest;
use Hyprpay\Payments\Domain\Command\StoredCredentialChargeRequest;
use Hyprpay\Payments\Domain\Command\TimeoutVoidRequest;
use Hyprpay\Payments\Domain\Command\VoidRequest;
use Hyprpay\Payments\Domain\Command\WalletChargeRequest;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Enum\WalletType;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\Result\FundsTransferResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\Result\RefundResult;
use Hyprpay\Payments\Domain\ValueObject\EncryptedWalletToken;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\LaravelHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as LaravelRequest;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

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
        'increment authorization' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->incrementAuthorization(new IncrementAuthorizationRequest(transactionId: 'auth_1', additionalAmount: $money, orderReference: 'ORD-1'))],
    ];
}

/**
 * Every CyberSource call that returns money and maps its answer to a RefundResult or a
 * FundsTransferResult, each of which carries `status`, `success` and `outcomeUnknown`.
 *
 * @return array<string, array{Closure(CybersourceUnifiedCheckoutGateway): (RefundResult|FundsTransferResult)}>
 */
function unknownOutcomeRefundAndTransferCalls(): array
{
    $money = Money::minor(2500, 'USD');

    return [
        'refund' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): RefundResult => $gateway->refund(new RefundRequest(transactionId: 'pay_1', money: $money, idempotencyKey: 'rf-1'))],
        'refund capture' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): RefundResult => $gateway->refundCapture(new RefundRequest(transactionId: 'cap_1', money: $money, idempotencyKey: 'rf-1'))],
        'push funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): FundsTransferResult => $gateway->pushFunds(new PushFundsRequest(money: $money, cardNumber: '4111111111111111', orderReference: 'ORD-1'))],
        'pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): FundsTransferResult => $gateway->pullFunds(new PullFundsRequest(money: $money, cardNumber: '4111111111111111', orderReference: 'ORD-1'))],
        'refund pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): FundsTransferResult => $gateway->refundPullFunds('aft_1', 'ORD-1')],
        'reverse pull funds' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): FundsTransferResult => $gateway->reversePullFunds('aft_1', 'ORD-1')],
    ];
}

/**
 * Every CyberSource call that voids or reverses money and maps its answer to a PaymentResult.
 *
 * @return array<string, array{Closure(CybersourceUnifiedCheckoutGateway): PaymentResult}>
 */
function unknownOutcomeVoidCalls(): array
{
    return [
        'void' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->void(new VoidRequest(transactionId: 'pay_1', idempotencyKey: 'vd-1'))],
        'reverse authorization' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->reverseAuthorization(new ReversalRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD'), idempotencyKey: 'rv-1'))],
        'void capture' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->voidCapture(new VoidRequest(transactionId: 'cap_1', idempotencyKey: 'vd-1'))],
        'void credit' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->voidCredit(new VoidRequest(transactionId: 'cr_1', idempotencyKey: 'vd-1'))],
        'void refund' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->voidRefund(new VoidRequest(transactionId: 'rf_1', idempotencyKey: 'vd-1'))],
        'timeout void' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->timeoutVoid(new TimeoutVoidRequest(merchantTransactionId: 'mtid-1'))],
        'timeout reversal' => [static fn (CybersourceUnifiedCheckoutGateway $gateway): PaymentResult => $gateway->timeoutReversal(new TimeoutVoidRequest(merchantTransactionId: 'mtid-1'))],
    ];
}

/**
 * The answers that say the request duplicates one CyberSource has already seen, each as the client
 * that gives it on the first attempt.
 *
 * @return array<string, array{Closure(): HttpClient}>
 */
function unknownOutcomeDuplicateAnswers(): array
{
    return [
        'a 409' => [static fn (): HttpClient => (new FakeHttpClient)->queueBody('{}', 409)],
        'a duplicate request' => [static fn (): HttpClient => (new FakeHttpClient)->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'DUPLICATE_REQUEST'], 400)],
    ];
}

/**
 * The ways CyberSource can leave a call without an outcome, each as the client that produces it.
 *
 * @return array<string, array{Closure(): HttpClient}>
 */
function unknownOutcomeAnswers(): array
{
    return [
        'a 504' => [static fn (): HttpClient => (new FakeHttpClient)->queueBody('<html>Gateway Timeout</html>', 504)],
        'a 500 with no CyberSource status' => [static fn (): HttpClient => (new FakeHttpClient)->queueBody('<html>Internal Server Error</html>', 500)],
        'a 502 with no CyberSource status' => [static fn (): HttpClient => (new FakeHttpClient)->queueBody('', 502)],
        'a server timeout' => [static fn (): HttpClient => (new FakeHttpClient)->queueJson(['status' => 'SERVER_ERROR', 'reason' => 'SERVER_TIMEOUT'], 502)],
        'a lost answer' => [static fn (): HttpClient => unknownOutcomeThrowingClient(unknownOutcomeReadTimeout())],
        'a processor timeout' => [static fn (): HttpClient => (new FakeHttpClient)->queueJson(['id' => '7000000000000000002', 'status' => 'DECLINED', 'errorInformation' => ['reason' => 'PROCESSOR_TIMEOUT']], 201)],
        ...unknownOutcomeDuplicateAnswers(),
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

it('keeps a capture answered pending with a processor timeout as an unknown outcome', function (): void {
    $http = (new FakeHttpClient)->queueJson([
        'id' => 'cap_1',
        'status' => 'PENDING',
        'errorInformation' => ['reason' => 'PROCESSOR_TIMEOUT'],
    ], 201);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD')));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->success)->toBeFalse()
        ->and($result->outcomeUnknown)->toBeTrue();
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

/**
 * An HttpClient that ends each attempt with the next outcome in turn: a response is returned and
 * a throwable is thrown. It also counts the attempts.
 *
 * @param  list<HttpResponse|Throwable>  $outcomes
 */
function unknownOutcomeSequence(array $outcomes): HttpClient
{
    return new class($outcomes) implements HttpClient
    {
        public int $attempts = 0;

        /**
         * @param  list<HttpResponse|Throwable>  $outcomes
         */
        public function __construct(private readonly array $outcomes) {}

        public function send(HttpRequest $request): HttpResponse
        {
            $outcome = $this->outcomes[$this->attempts++];

            return $outcome instanceof HttpResponse ? $outcome : throw $outcome;
        }
    };
}

it('holds a keyed charge as pending when the retries after a lost answer are refused', function (): void {
    $inner = unknownOutcomeSequence([unknownOutcomeReadTimeout(), unknownOutcomeConnectionRefused(), unknownOutcomeConnectionRefused()]);
    $http = new RetryingHttpClient($inner, retryableExceptions: [ConnectionException::class], sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($inner->attempts)->toBe(3)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
});

it('holds a keyed capture as pending when the retries after a 504 are answered 503', function (): void {
    $fake = (new FakeHttpClient)
        ->queueBody('<html>Gateway Timeout</html>', 504)
        ->queueBody('<html>Service Unavailable</html>', 503)
        ->queueBody('<html>Service Unavailable</html>', 503);
    $http = new RetryingHttpClient($fake, sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD'), idempotencyKey: 'cap-1'));

    expect($fake->requestCount())->toBe(3)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
});

it('holds a money call answered 502 with no CyberSource status as pending', function (Closure $call, string $body): void {
    $http = (new FakeHttpClient)->queueBody($body, 502);

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
})->with(unknownOutcomeMoneyCalls())->with([
    'an html page' => '<html>Bad Gateway</html>',
    'an empty body' => '',
]);

it('reads a 502 that carries a CyberSource status from that status', function (): void {
    $http = (new FakeHttpClient)->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'INVALID_DATA'], 502);

    expect(fn (): PaymentResult => (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'))))
        ->toThrow(GatewayRequestException::class);
});

it('holds a money call answered 500 with no CyberSource status as pending', function (Closure $call, string $body): void {
    $http = (new FakeHttpClient)->queueBody($body, 500);

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
})->with(unknownOutcomeMoneyCalls())->with([
    'an html page' => '<html>Internal Server Error</html>',
    'an empty body' => '',
]);

it('holds a keyed charge as pending when the retries after a 500 fail too', function (array $later): void {
    $inner = unknownOutcomeSequence([new HttpResponse(500, '<html>Internal Server Error</html>'), ...$later]);
    $http = new RetryingHttpClient($inner, retryableExceptions: [ConnectionException::class], sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($inner->attempts)->toBe(3)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
})->with([
    'two read timeouts' => [[unknownOutcomeReadTimeout(), unknownOutcomeReadTimeout()]],
    'two 503s' => [[new HttpResponse(503, '<html>Service Unavailable</html>'), new HttpResponse(503, '<html>Service Unavailable</html>')]],
]);

it('holds a keyed charge as pending when a retry after a possibly processed attempt is answered as a duplicate', function (HttpResponse|Throwable $earlier, HttpResponse $duplicate): void {
    $inner = unknownOutcomeSequence([$earlier, $duplicate]);
    $http = new RetryingHttpClient($inner, retryableExceptions: [ConnectionException::class], sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($inner->attempts)->toBe(2)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
})->with([
    'a 504 then a duplicate request' => [new HttpResponse(504, '<html>Gateway Timeout</html>'), new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"DUPLICATE_REQUEST"}')],
    'a lost answer then a 409' => [unknownOutcomeReadTimeout(), new HttpResponse(409, '{}')],
]);

it('holds a keyed charge as pending when the retry after a 503 is answered as a duplicate', function (HttpResponse $duplicate): void {
    $inner = unknownOutcomeSequence([new HttpResponse(503, '<html>Service Unavailable</html>'), $duplicate]);
    $http = new RetryingHttpClient($inner, sleeper: static fn (int $microseconds): null => null);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($inner->attempts)->toBe(2)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->success)->toBeFalse()
        ->and($result->outcomeUnknown)->toBeTrue();
})->with([
    'a duplicate request' => [new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"DUPLICATE_REQUEST"}')],
    'a 409' => [new HttpResponse(409, '{}')],
]);

it('holds a money call answered as a duplicate on its first attempt as pending', function (Closure $call, Closure $client): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $client()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->success)->toBeFalse()
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeMoneyCalls())->with(unknownOutcomeDuplicateAnswers());

it('holds a charge sent again under the same key after a lost answer as pending when it is answered as a duplicate', function (): void {
    $inner = unknownOutcomeSequence([
        unknownOutcomeReadTimeout(),
        new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"DUPLICATE_REQUEST"}'),
    ]);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $inner);
    $request = new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1', idempotencyKey: 'pay-ORD-1');

    $first = $gateway->charge($request);
    $again = $gateway->charge($request);

    expect($inner->attempts)->toBe(2)
        ->and($first->outcomeUnknown)->toBeTrue()
        ->and($again->status)->toBe(PaymentStatus::Pending)
        ->and($again->outcomeUnknown)->toBeTrue()
        ->and($again->code)->toBe('DUPLICATE_REQUEST');
});

it('still fails a keyed charge whose retry after a 504 is refused for another reason', function (): void {
    $inner = unknownOutcomeSequence([new HttpResponse(504, '<html>Gateway Timeout</html>'), new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"MISSING_FIELD"}')]);
    $http = new RetryingHttpClient($inner, sleeper: static fn (int $microseconds): null => null);

    expect(fn (): PaymentResult => (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1')))
        ->toThrow(GatewayRequestException::class);
});

it('reads a 500 that carries a CyberSource status from that status', function (): void {
    $http = (new FakeHttpClient)->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'INVALID_DATA'], 500);

    expect(fn (): PaymentResult => (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'))))
        ->toThrow(GatewayRequestException::class);
});

it('holds a charge as pending when a 504 arrived but reading its body timed out', function (): void {
    $factory = new Factory;
    $factory->fake(static fn (LaravelRequest $request): mixed => Create::rejectionFor(new ResponseException(
        'cURL error 28: Operation timed out after 30000 milliseconds',
        $request->toPsrRequest(),
        new Psr7Response(504, ['Content-Type' => 'text/html'], '<html>'),
    )));

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), new LaravelHttpClient($factory, 1)))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
});

it('holds a charge as pending when a PSR-18 client of another kind loses the answer', function (): void {
    $failure = new class('Idle timeout reached') extends RuntimeException implements NetworkExceptionInterface
    {
        public function getRequest(): RequestInterface
        {
            return new Request('POST', 'https://apitest.cybersource.com/pts/v2/payments');
        }
    };

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), unknownOutcomeThrowingClient($failure)))
        ->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD'), orderReference: 'ORD-1'));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue();
});

it('holds a refund or funds transfer CyberSource gave no outcome for as pending', function (Closure $call, Closure $client): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $client()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->success)->toBeFalse()
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeRefundAndTransferCalls())->with(unknownOutcomeAnswers());

it('still fails a refund or funds transfer whose connection never opened', function (Closure $call): void {
    $http = unknownOutcomeThrowingClient(unknownOutcomeConnectionRefused());

    expect(fn (): mixed => $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http)))
        ->toThrow(ConnectionException::class);
})->with(unknownOutcomeRefundAndTransferCalls());

it('holds a void or reversal CyberSource gave no outcome for as pending', function (Closure $call, Closure $client): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $client()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->success)->toBeFalse()
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeVoidCalls())->with(unknownOutcomeAnswers());

it('still fails a void or reversal whose connection never opened', function (Closure $call): void {
    $http = unknownOutcomeThrowingClient(unknownOutcomeConnectionRefused());

    expect(fn (): PaymentResult => $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http)))
        ->toThrow(ConnectionException::class);
})->with(unknownOutcomeVoidCalls());

it('still fails a void or reversal CyberSource refused', function (Closure $call): void {
    $http = (new FakeHttpClient)->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'INVALID_DATA'], 400);

    expect(fn (): PaymentResult => $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http)))
        ->toThrow(GatewayRequestException::class);
})->with(unknownOutcomeVoidCalls());

it('keeps a void or reversal CyberSource answered as it was', function (Closure $call, string $status, PaymentStatus $expected): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'tx_9', 'status' => $status], 201);

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe($expected)
        ->and($result->outcomeUnknown)->toBeFalse()
        ->and($result->transactionId)->toBe('tx_9');
})->with([
    'a void' => [unknownOutcomeVoidCalls()['void'][0], 'VOIDED', PaymentStatus::Voided],
    'a reversal' => [unknownOutcomeVoidCalls()['reverse authorization'][0], 'REVERSED', PaymentStatus::Reversed],
    'a declined void' => [unknownOutcomeVoidCalls()['void'][0], 'DECLINED', PaymentStatus::Declined],
]);

/**
 * The 2xx answers that carry no CyberSource status, each as the client that gives it.
 *
 * @return array<string, array{Closure(): HttpClient}>
 */
function unknownOutcomeStatuslessAnswers(): array
{
    return [
        'an empty JSON object' => [static fn (): HttpClient => (new FakeHttpClient)->queueJson([], 201)],
        'an id and no status' => [static fn (): HttpClient => (new FakeHttpClient)->queueJson(['id' => 'tx_9'], 201)],
        'an empty body' => [static fn (): HttpClient => (new FakeHttpClient)->queueBody('', 200)],
    ];
}

it('holds a void or reversal answered 2xx with no status as pending with an unknown outcome', function (Closure $call, Closure $answer): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $answer()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->success)->toBeFalse()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeVoidCalls())->with(unknownOutcomeStatuslessAnswers());

it('holds a money call answered 2xx with no status as pending with an unknown outcome', function (Closure $call, Closure $answer): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $answer()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->success)->toBeFalse()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeMoneyCalls())->with(unknownOutcomeStatuslessAnswers());

it('holds a refund or funds transfer answered 2xx with no status as pending with an unknown outcome', function (Closure $call, Closure $answer): void {
    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $answer()));

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->outcomeUnknown)->toBeTrue()
        ->and($result->success)->toBeFalse()
        ->and($result->message)->toContain('may still have been processed');
})->with(unknownOutcomeRefundAndTransferCalls())->with(unknownOutcomeStatuslessAnswers());

it('keeps a money call answered with a status the driver does not recognize as before', function (Closure $call, PaymentStatus $expected, bool $success): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'tx_9', 'status' => 'NOT_A_KNOWN_STATUS'], 201);

    $result = $call(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http));

    expect($result->status)->toBe($expected)
        ->and($result->success)->toBe($success)
        ->and($result->outcomeUnknown)->toBeFalse();
})->with([
    'a charge' => [unknownOutcomeMoneyCalls()['charge'][0], PaymentStatus::Failed, false],
    'a capture' => [unknownOutcomeMoneyCalls()['capture'][0], PaymentStatus::Failed, false],
    'a credit' => [unknownOutcomeMoneyCalls()['credit'][0], PaymentStatus::Refunded, true],
    'a refund' => [unknownOutcomeRefundAndTransferCalls()['refund'][0], PaymentStatus::Refunded, true],
    'a push' => [unknownOutcomeRefundAndTransferCalls()['push funds'][0], PaymentStatus::Failed, false],
    'a void' => [unknownOutcomeVoidCalls()['void'][0], PaymentStatus::Voided, true],
]);

it('keeps the ids CyberSource sent on a funds transfer with no outcome', function (): void {
    $http = (new FakeHttpClient)->queueJson([
        'id' => 'oct_9',
        'reconciliationId' => 'recon_9',
        'status' => 'SERVER_ERROR',
        'reason' => 'SERVICE_TIMEOUT',
    ], 502);

    $result = (new CybersourceUnifiedCheckoutGateway(testCredentials(), $http))
        ->pushFunds(new PushFundsRequest(money: Money::minor(2500, 'USD'), cardNumber: '4111111111111111'));

    expect($result->outcomeUnknown)->toBeTrue()
        ->and($result->transferId)->toBe('oct_9')
        ->and($result->reconciliationId)->toBe('recon_9')
        ->and($result->code)->toBe('SERVICE_TIMEOUT');
});
