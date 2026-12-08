<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Command\HostedFieldsSessionRequest;
use Hyprpay\Payments\Domain\Contract\EventDispatcher;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Event\HostedFieldsCharged;
use Hyprpay\Payments\Domain\Event\PaymentCharged;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Exception\UnsupportedOperationException;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\Result\IssuedHostedFieldsSession;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\Events\RecordingPaymentEventListener;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Tests\Support\FailingLogger;
use Hyprpay\Payments\Tests\Support\InMemoryPaymentActivity;
use Hyprpay\Payments\Tests\Support\MemoryLogger;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Build a checkout over the given HTTP client, an in-memory cache, and a recording dispatcher.
 *
 * The same dispatcher is given to the gateway factory, so an event a decorated driver raised
 * would be seen alongside the ones the checkout dispatches itself.
 *
 * @param  Repository|null  $cache  Cache to hold the checkout's state; a fresh in-memory one when null.
 * @param  int  $maxEnrollments  How many 3-D Secure enrollments one session may start.
 * @param  LoggerInterface|null  $logger  Logger for what the checkout handles instead of throwing.
 */
function hostedFieldsCheckout(
    HttpClient $http,
    ?EventDispatcher $events = null,
    ?Repository $cache = null,
    int $maxEnrollments = 5,
    ?LoggerInterface $logger = null,
): HostedFieldsCheckout {
    $events ??= new RecordingEventDispatcher;

    return new HostedFieldsCheckout(
        new PaymentGatewayFactory($http, recordingResolver(testCredentials()), $events),
        new HostedFieldsTokens('test-secret'),
        $cache ?? new Repository(new ArrayStore),
        $events,
        maxEnrollments: $maxEnrollments,
        logger: $logger,
    );
}

/**
 * A dispatcher that keeps every event and whose listener throws for one event class, a few times.
 *
 * @param  class-string<PaymentEvent>  $failing  The event class whose listener throws.
 * @param  int  $failures  How many times it throws before it lets that event through.
 */
function hostedFieldsFailingDispatcher(string $failing, int $failures): EventDispatcher
{
    return new class($failing, $failures) implements EventDispatcher
    {
        /**
         * @var list<PaymentEvent>
         */
        public array $dispatched = [];

        /**
         * @param  class-string<PaymentEvent>  $failing
         */
        public function __construct(private readonly string $failing, private int $failures) {}

        /**
         * Keep the event, then throw when it is the failing class and failures remain.
         */
        public function dispatch(PaymentEvent $event): void
        {
            $this->dispatched[] = $event;

            if (! $event instanceof $this->failing || $this->failures === 0) {
                return;
            }

            $this->failures--;

            throw new RuntimeException('Listener down');
        }
    };
}

/**
 * Count the dispatched events of one class.
 *
 * @param  list<PaymentEvent>  $dispatched
 * @param  class-string<PaymentEvent>  $class
 */
function hostedFieldsEventCount(array $dispatched, string $class): int
{
    return count(array_filter($dispatched, static fn (PaymentEvent $event): bool => $event instanceof $class));
}

/**
 * The cache key the checkout keeps a card's 3-D Secure record under, for session-1.
 */
function hostedFieldsPayerAuthKey(string $transientToken): string
{
    return 'hyprpay:hosted-fields:session-1:payer-auth:'.hash('sha256', $transientToken);
}

/**
 * An HTTP client that answers from a queue, and on the charge call runs a hook instead.
 */
function hostedFieldsChargeHook(Closure $onCharge, FakeHttpClient $answers): HttpClient
{
    return new class($onCharge, $answers) implements HttpClient
    {
        public int $charges = 0;

        public function __construct(private readonly Closure $onCharge, private readonly FakeHttpClient $answers) {}

        public function send(HttpRequest $request): HttpResponse
        {
            if (! str_ends_with($request->url, '/pts/v2/payments')) {
                return $this->answers->send($request);
            }

            $this->charges++;

            return ($this->onCharge)($request);
        }
    };
}

/**
 * A CyberSource Microform capture-context answer.
 */
function microformContext(): string
{
    return fakeJwt(['ctx' => [['data' => ['clientLibrary' => 'https://lib.test/microform.js', 'clientLibraryIntegrity' => 'sha256-mf']]]]);
}

/**
 * A frictionless 3-D Secure enrollment answer carrying the server's own cryptogram.
 *
 * @return array<string, mixed>
 */
function frictionlessEnrollment(): array
{
    return [
        'status' => 'AUTHENTICATION_SUCCESSFUL',
        'consumerAuthenticationInformation' => [
            'authenticationTransactionId' => 'auth-1',
            'cavv' => 'SERVER-CAVV',
            'xid' => 'SERVER-XID',
            'eciRaw' => '05',
            'ecommerceIndicator' => 'vbv',
            'specificationVersion' => '2.2.0',
            'directoryServerTransactionId' => 'ds-1',
            'paresStatus' => 'Y',
            'veresEnrolled' => 'Y',
            'accessToken' => 'not-for-the-charge',
        ],
    ];
}

/**
 * A 3-D Secure enrollment answer that asks for a challenge.
 *
 * @return array<string, mixed>
 */
function challengeEnrollment(): array
{
    return [
        'status' => 'PENDING_AUTHENTICATION',
        'consumerAuthenticationInformation' => [
            'authenticationTransactionId' => 'auth-2',
            'stepUpUrl' => 'https://acs.test/step-up',
            'accessToken' => 'step-up-jwt',
            'veresEnrolled' => 'Y',
        ],
    ];
}

/**
 * The body of the last charge request the client recorded.
 *
 * @return array<string, mixed>
 */
function lastChargeBody(FakeHttpClient $http): array
{
    $charges = array_values(array_filter(
        $http->recorded(),
        static fn (HttpRequest $request): bool => str_ends_with($request->url, '/pts/v2/payments'),
    ));

    $last = $charges === [] ? null : $charges[array_key_last($charges)];

    return json_decode((string) $last?->body, true) ?? [];
}

/**
 * Count the charge requests the client recorded.
 */
function chargeCount(FakeHttpClient $http): int
{
    return count(array_filter(
        $http->recorded(),
        static fn (HttpRequest $request): bool => str_ends_with($request->url, '/pts/v2/payments'),
    ));
}

/**
 * The HostedFieldsCharged events a dispatcher recorded.
 *
 * @return list<HostedFieldsCharged>
 */
function hostedFieldsChargedEvents(RecordingEventDispatcher $events): array
{
    return array_values(array_filter(
        $events->dispatched(),
        static fn (PaymentEvent $event): bool => $event instanceof HostedFieldsCharged,
    ));
}

it('starts a session bound to the page origin and signs it into a client token', function (): void {
    $http = (new FakeHttpClient)->queueBody(microformContext());
    $checkout = hostedFieldsCheckout($http);

    $issued = $checkout->start(new HostedFieldsSessionRequest(
        reference: 'ORDER-1',
        money: Money::minor(25000, 'USD'),
        origin: 'https://Shop.example.com/',
        returnUrl: 'https://shop.example.com/3ds/return',
    ));

    $session = (new HostedFieldsTokens('test-secret'))->verify($issued->clientToken, 'https://shop.example.com');
    $body = json_decode((string) $http->lastRequest()?->body, true);

    expect($http->lastRequest()?->url)->toBe('https://apitest.cybersource.com/microform/v2/sessions')
        ->and($body['targetOrigins'])->toBe(['https://shop.example.com'])
        ->and($session->id)->toBe($issued->session->id)
        ->and($session->reference)->toBe('ORDER-1')
        ->and($session->money->minorAmount)->toBe(25000)
        ->and($session->returnUrl)->toBe('https://shop.example.com/3ds/return')
        ->and($issued->toArray())->toMatchArray([
            'client_token' => $issued->clientToken,
            'capture_context' => microformContext(),
            'client_library' => 'https://lib.test/microform.js',
            'client_library_integrity' => 'sha256-mf',
        ])
        ->and($checkout->allowsOrigin('https://shop.example.com'))->toBeTrue()
        ->and($checkout->allowsOrigin('https://evil.example.com'))->toBeFalse();
});

it('keeps the origin allowed for preflight as long as a session can still be called, and never shortens it', function (): void {
    $http = (new FakeHttpClient)->queueBody(microformContext())->queueBody(microformContext())->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $cache = new Repository(new ArrayStore);
    $factory = new PaymentGatewayFactory($http, recordingResolver(testCredentials()));
    $originKey = 'hyprpay:hosted-fields:origin:'.hash('sha256', 'https://shop.example.com');
    $request = new HostedFieldsSessionRequest('ORDER-1', Money::minor(25000, 'USD'), 'https://shop.example.com');
    $session = hostedFieldsSession(['id' => 'session-2', 'requirePayerAuth' => false, 'expiresAt' => new DateTimeImmutable('+2 days')]);

    $first = (new HostedFieldsCheckout($factory, new HostedFieldsTokens('test-secret'), $cache, ttlSeconds: 3600))->start($request);
    $afterFirst = $cache->get($originKey);
    (new HostedFieldsCheckout($factory, new HostedFieldsTokens('test-secret'), $cache, ttlSeconds: 60))->start($request);
    $afterShorter = $cache->get($originKey);
    (new HostedFieldsCheckout($factory, new HostedFieldsTokens('test-secret'), $cache))->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($afterFirst)->toBe($first->session->expiresAt->getTimestamp() + 86400)
        ->and($afterShorter)->toBe($afterFirst)
        ->and($cache->get($originKey))->toBeGreaterThanOrEqual($session->expiresAt->getTimestamp());
});

it('gives every session its own id', function (): void {
    $http = (new FakeHttpClient)->queueBody(microformContext())->queueBody(microformContext());
    $checkout = hostedFieldsCheckout($http);
    $request = new HostedFieldsSessionRequest('ORDER-1', Money::minor(25000, 'USD'), 'https://shop.example.com');

    expect($checkout->start($request)->session->id)->not->toBe($checkout->start($request)->session->id);
});

it('refuses to start a session on a gateway other than CyberSource', function (): void {
    $http = new FakeHttpClient;

    expect(fn (): IssuedHostedFieldsSession => hostedFieldsCheckout($http)->start(new HostedFieldsSessionRequest(
        reference: 'ORDER-1',
        money: Money::minor(25000, 'EGP'),
        origin: 'https://shop.example.com',
        gateway: GatewayName::Fawry,
    )))->toThrow(UnsupportedOperationException::class, "does not support the 'hosted fields' operation")
        ->and($http->requestCount())->toBe(0);
});

it('refuses to start a session without a bare origin, a reference, or a positive amount', function (string $reference, int $amount, string $origin): void {
    $http = new FakeHttpClient;

    expect(fn (): IssuedHostedFieldsSession => hostedFieldsCheckout($http)->start(new HostedFieldsSessionRequest($reference, Money::minor($amount, 'USD'), $origin)))
        ->toThrow(InvalidArgumentException::class)
        ->and($http->requestCount())->toBe(0);
})->with([
    'a page url' => ['ORDER-1', 25000, 'https://shop.example.com/checkout'],
    'no reference' => ['', 25000, 'https://shop.example.com'],
    'a zero amount' => ['ORDER-1', 0, 'https://shop.example.com'],
]);

it('charges with the 3-D Secure result the server received, and the session amount and reference', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(frictionlessEnrollment())
        ->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['capture' => false]);
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);
    $result = $checkout->pay($session, $card);

    $body = lastChargeBody($http);

    expect($result->status)->toBe(PaymentStatus::Authorized)
        ->and($result->transactionId)->toBe('txn-1')
        ->and($body['orderInformation']['amountDetails'])->toBe(['totalAmount' => '250.00', 'currency' => 'USD'])
        ->and($body['clientReferenceInformation'])->toBe(['code' => 'ORDER-1', 'transactionId' => 'session-1'])
        ->and($body['processingInformation'])->toBe(['capture' => false, 'commerceIndicator' => 'vbv'])
        ->and($body['consumerAuthenticationInformation'])->toEqual([
            'cavv' => 'SERVER-CAVV',
            'xid' => 'SERVER-XID',
            'paresStatus' => 'Y',
            'veresEnrolled' => 'Y',
            'directoryServerTransactionId' => 'ds-1',
            'paSpecificationVersion' => '2.2.0',
            'authenticationTransactionId' => 'auth-1',
            'eciRaw' => '05',
        ])
        ->and($http->lastRequest()?->header('v-c-idempotency-id'))->toBe('session-1');
});

it('refuses a 3-D Secure result earned with a different transient token', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment());
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();

    $checkout->enrollPayerAuth($session, fakeJwt(['jti' => 'card-1']));

    expect(hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, fakeJwt(['jti' => 'card-1', 'edited' => true]))))
        ->toBe(HostedFieldsError::PayerAuthRequired)
        ->and(chargeCount($http))->toBe(0);
});

it('does not let one session use the 3-D Secure result of another', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment());
    $checkout = hostedFieldsCheckout($http);
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth(hostedFieldsSession(['id' => 'session-1']), $card);

    expect(hostedFieldsError(fn (): PaymentResult => $checkout->pay(hostedFieldsSession(['id' => 'session-2']), $card)))
        ->toBe(HostedFieldsError::PayerAuthRequired)
        ->and(chargeCount($http))->toBe(0);
});

it('keeps the token fingerprint in the stored 3-D Secure result, so the charge accepts it as proof', function (array $answers, bool $challenge): void {
    $http = new FakeHttpClient;

    foreach ([...$answers, ['id' => 'txn-1', 'status' => 'AUTHORIZED']] as $answer) {
        $http->queueJson($answer);
    }

    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);
    $validated = $challenge ? $checkout->validatePayerAuth($session, $card) : null;
    $stored = $cache->get(hostedFieldsPayerAuthKey($card));
    $result = $checkout->pay($session, $card);

    expect($stored['transientTokenFingerprint'])->toBe(PayerAuthResult::fingerprint($card))
        ->and($validated?->isFor($card) ?? true)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Authorized)
        ->and(chargeCount($http))->toBe(1)
        ->and(lastChargeBody($http)['consumerAuthenticationInformation']['eciRaw'])->toBe('05');
})->with([
    'a frictionless pass' => [[frictionlessEnrollment()], false],
    'a validated challenge whose answer names no authentication id' => [[challengeEnrollment(), ['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['cavv' => 'C', 'eciRaw' => '05']]], true],
]);

it('refuses a stored 3-D Secure result obtained for another card before any charge is sent, and keeps the session payable', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment())->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);
    $other = fakeJwt(['jti' => 'card-2']);

    $checkout->enrollPayerAuth($session, $card);
    $cache->put(hostedFieldsPayerAuthKey($other), $cache->get(hostedFieldsPayerAuthKey($card)), 600);

    $refused = hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $other));
    $chargesAfterRefusal = chargeCount($http);
    $paid = $checkout->pay($session, $card);

    expect($refused)->toBe(HostedFieldsError::PayerAuthRequired)
        ->and($chargesAfterRefusal)->toBe(0)
        ->and($paid->status)->toBe(PaymentStatus::Authorized)
        ->and(chargeCount($http))->toBe(1);
});

it('finishes a challenge with the authentication id the server enrolled, then charges with the validated result', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(challengeEnrollment())
        ->queueJson(['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['cavv' => 'VALIDATED-CAVV', 'eciRaw' => '05', 'ecommerceIndicator' => 'vbv']])
        ->queueJson(['id' => 'txn-2', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $enrolled = $checkout->enrollPayerAuth($session, $card);
    $beforeValidation = hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card));
    $checkout->validatePayerAuth($session, $card);
    $validateBody = json_decode((string) $http->recorded()[1]->body, true);
    $checkout->pay($session, $card);

    expect($enrolled->requiresChallenge())->toBeTrue()
        ->and($beforeValidation)->toBe(HostedFieldsError::PayerAuthRequired)
        ->and($validateBody['consumerAuthenticationInformation']['authenticationTransactionId'])->toBe('auth-2')
        ->and(lastChargeBody($http)['consumerAuthenticationInformation'])->toEqual([
            'authenticationTransactionId' => 'auth-2',
            'eciRaw' => '05',
            'cavv' => 'VALIDATED-CAVV',
        ]);
});

it('refuses to validate a card the session never enrolled', function (): void {
    $http = new FakeHttpClient;

    expect(hostedFieldsError(fn (): PayerAuthResult => hostedFieldsCheckout($http)->validatePayerAuth(hostedFieldsSession(), fakeJwt(['jti' => 'card-1']))))
        ->toBe(HostedFieldsError::PayerAuthRequired)
        ->and($http->requestCount())->toBe(0);
});

it('refuses to charge a card whose authentication failed', function (): void {
    $http = (new FakeHttpClient)->queueJson([
        'status' => 'AUTHENTICATION_FAILED',
        'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-3', 'paresStatus' => 'N'],
    ]);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);

    expect(hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card)))->toBe(HostedFieldsError::PayerAuthFailed)
        ->and(chargeCount($http))->toBe(0);
});

it('stores a 3-D Secure answer as failed unless it proves authentication or asks for a challenge', function (array $answer): void {
    $http = (new FakeHttpClient)->queueJson($answer)->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $enrolled = $checkout->enrollPayerAuth($session, $card);

    expect($enrolled->success)->toBeFalse()
        ->and($enrolled->requiresChallenge())->toBeFalse()
        ->and(hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card)))->toBe(HostedFieldsError::PayerAuthFailed)
        ->and(chargeCount($http))->toBe(0);
})->with([
    'a pending answer without a step-up URL' => [['status' => 'PENDING_AUTHENTICATION', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1']]],
    'a success without an ECI or a cryptogram' => [['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1']]],
    'a status the checkout does not know' => [['status' => 'SOMETHING_NEW', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1', 'cavv' => 'C']]],
    'a success with an attempted Visa ECI (06)' => [['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1', 'cavv' => 'C', 'eciRaw' => '06']]],
    'a success with an attempted Mastercard ECI (01)' => [['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1', 'ucafAuthenticationData' => 'U', 'eciRaw' => '01']]],
]);

it('stores a validation that asks for another challenge as failed, and refuses to pay with it', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(challengeEnrollment())
        ->queueJson(['status' => 'PENDING_AUTHENTICATION', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-3', 'stepUpUrl' => 'https://acs.test/step-up-again', 'accessToken' => 'another-jwt']])
        ->queueJson(['id' => 'txn-19', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);
    $validated = $checkout->validatePayerAuth($session, $card);

    expect($validated->success)->toBeFalse()
        ->and($validated->requiresChallenge())->toBeFalse()
        ->and($validated->accessToken)->toBeNull()
        ->and(hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card)))->toBe(HostedFieldsError::PayerAuthFailed)
        ->and(hostedFieldsError(fn (): PayerAuthResult => $checkout->validatePayerAuth($session, $card)))->toBe(HostedFieldsError::PayerAuthFailed)
        ->and(chargeCount($http))->toBe(0);
});

it('validates only a card whose challenge is in progress', function (array $enrollment, HostedFieldsError $error): void {
    $http = (new FakeHttpClient)->queueJson($enrollment)->queueJson(['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['cavv' => 'C', 'eciRaw' => '05']]);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);

    expect(hostedFieldsError(fn (): PayerAuthResult => $checkout->validatePayerAuth($session, $card)))->toBe($error)
        ->and($http->requestCount())->toBe(1);
})->with([
    'after a failed enrollment' => [['status' => 'AUTHENTICATION_FAILED', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1']], HostedFieldsError::PayerAuthFailed],
    'after a frictionless pass' => [frictionlessEnrollment(), HostedFieldsError::PayerAuthRequired],
]);

it('refuses to pay after a failed enrollment even when validation was attempted', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(['status' => 'AUTHENTICATION_FAILED', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1']])
        ->queueJson(['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['cavv' => 'C', 'eciRaw' => '05']]);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);
    hostedFieldsError(fn (): PayerAuthResult => $checkout->validatePayerAuth($session, $card));

    expect(hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card)))->toBe(HostedFieldsError::PayerAuthFailed)
        ->and(chargeCount($http))->toBe(0);
});

it('charges without 3-D Secure only when the session does not require it', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-3', 'status' => 'AUTHORIZED']);
    $card = fakeJwt(['jti' => 'card-1']);

    $required = hostedFieldsError(fn (): PaymentResult => hostedFieldsCheckout($http)->pay(hostedFieldsSession(), $card));
    $result = hostedFieldsCheckout($http)->pay(hostedFieldsSession(['requirePayerAuth' => false]), $card);

    expect($required)->toBe(HostedFieldsError::PayerAuthRequired)
        ->and($result->status)->toBe(PaymentStatus::Authorized)
        ->and(lastChargeBody($http))->not->toHaveKey('consumerAuthenticationInformation')
        ->and(chargeCount($http))->toBe(1);
});

it('charges a session once and replays the outcome on every later call', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-4', 'status' => 'AUTHORIZED']);
    $events = new RecordingEventDispatcher;
    $checkout = hostedFieldsCheckout($http, $events);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $second = $checkout->pay($session, fakeJwt(['jti' => 'card-2']));
    $charged = hostedFieldsChargedEvents($events);

    expect($first->status)->toBe(PaymentStatus::Authorized)
        ->and($second->status)->toBe(PaymentStatus::Authorized)
        ->and($second->transactionId)->toBe('txn-4')
        ->and(chargeCount($http))->toBe(1)
        ->and($charged)->toHaveCount(1)
        ->and($charged[0]->sessionId)->toBe('session-1')
        ->and($charged[0]->orderReference)->toBe('ORDER-1')
        ->and($charged[0]->money->minorAmount)->toBe(25000)
        ->and($charged[0]->result->transactionId)->toBe('txn-4');
});

it('announces an answered charge with PaymentCharged and HostedFieldsCharged, once each', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-11', 'status' => 'AUTHORIZED']);
    $events = new RecordingEventDispatcher;
    $checkout = hostedFieldsCheckout($http, $events);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect(hostedFieldsEventCount($events->dispatched(), PaymentCharged::class))->toBe(1)
        ->and(hostedFieldsChargedEvents($events))->toHaveCount(1)
        ->and(hostedFieldsChargedEvents($events)[0]->answered)->toBeTrue();
});

it('announces a charge that raised an error with HostedFieldsCharged alone', function (): void {
    $events = new RecordingEventDispatcher;
    $http = hostedFieldsChargeHook(static fn (): HttpResponse => throw new RuntimeException('Connection reset'), new FakeHttpClient);

    hostedFieldsCheckout($http, $events)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect(hostedFieldsEventCount($events->dispatched(), PaymentCharged::class))->toBe(0)
        ->and(hostedFieldsChargedEvents($events))->toHaveCount(1)
        ->and(hostedFieldsChargedEvents($events)[0]->answered)->toBeFalse();
});

it('keeps the charge outcome when a PaymentCharged listener throws, and dispatches it again on the next call', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-12', 'status' => 'AUTHORIZED']);
    $events = hostedFieldsFailingDispatcher(PaymentCharged::class, 1);
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, $events, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Authorized)
        ->and($first->transactionId)->toBe('txn-12')
        ->and($replay->status)->toBe(PaymentStatus::Authorized)
        ->and(chargeCount($http))->toBe(1)
        ->and(hostedFieldsEventCount($events->dispatched, PaymentCharged::class))->toBe(2)
        ->and(hostedFieldsEventCount($events->dispatched, HostedFieldsCharged::class))->toBe(1)
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('error')
        ->and($logger->records[0]['context'])->toMatchArray(['event' => 'PaymentCharged', 'session' => 'session-1', 'order' => 'ORDER-1']);
});

it('returns the stored outcome when a HostedFieldsCharged listener throws, and dispatches it again until it goes through', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-13', 'status' => 'AUTHORIZED']);
    $events = hostedFieldsFailingDispatcher(HostedFieldsCharged::class, 1);
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, $events, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $third = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Authorized)
        ->and($third->transactionId)->toBe('txn-13')
        ->and(chargeCount($http))->toBe(1)
        ->and(hostedFieldsEventCount($events->dispatched, HostedFieldsCharged::class))->toBe(2)
        ->and(hostedFieldsEventCount($events->dispatched, PaymentCharged::class))->toBe(1)
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['context']['event'])->toBe('HostedFieldsCharged');
});

it('dispatches an owed charge event again from the server, without a pay call, and says how many went through', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-15', 'status' => 'AUTHORIZED']);
    $events = hostedFieldsFailingDispatcher(PaymentCharged::class, 1);
    $checkout = hostedFieldsCheckout($http, $events);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $expired = hostedFieldsSession(['requirePayerAuth' => false, 'expiresAt' => new DateTimeImmutable('-1 minute')]);

    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $sent = $checkout->announceOwed($expired);
    $again = $checkout->announceOwed($expired);

    expect($sent)->toBe(1)
        ->and($again)->toBe(0)
        ->and(hostedFieldsEventCount($events->dispatched, PaymentCharged::class))->toBe(2)
        ->and(hostedFieldsEventCount($events->dispatched, HostedFieldsCharged::class))->toBe(1)
        ->and($events->dispatched[2])->toBeInstanceOf(PaymentCharged::class)
        ->and($events->dispatched[2]->result->transactionId)->toBe('txn-15')
        ->and($events->dispatched[2]->merchantTransactionId)->toBe('session-1')
        ->and(chargeCount($http))->toBe(1);
});

it("keeps a charge event owed and logs it when its listener throws again on the server's call", function (): void {
    $http = (new FakeHttpClient)->queue(new HttpResponse(504, ''));
    $events = hostedFieldsFailingDispatcher(HostedFieldsCharged::class, 2);
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, $events, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $failedAgain = $checkout->announceOwed($session);
    $wentThrough = $checkout->announceOwed($session);
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($failedAgain)->toBe(0)
        ->and($wentThrough)->toBe(1)
        ->and(hostedFieldsEventCount($events->dispatched, HostedFieldsCharged::class))->toBe(3)
        ->and(hostedFieldsEventCount($events->dispatched, PaymentCharged::class))->toBe(1)
        ->and($replay->status)->toBe(PaymentStatus::Pending)
        ->and(array_column($logger->records, 'message'))->toBe(['gateway.hosted_fields.outcome_unknown', 'gateway.hosted_fields.listener_failed', 'gateway.hosted_fields.listener_failed'])
        ->and(chargeCount($http))->toBe(1);
});

it('announces nothing from the server for a session with no outcome, or while a pay call holds its lock', function (): void {
    $checkout = null;
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $called = false;
    $duringPay = null;
    $events = new class(function () use (&$checkout, &$called, &$duringPay, $session): void {
        $first = ! $called;
        $called = true;
        $duringPay = $first ? $checkout->announceOwed($session) : $duringPay;
    }) implements EventDispatcher
    {
        /**
         * @var list<PaymentEvent>
         */
        public array $dispatched = [];

        /**
         * @param  Closure(): void  $listener  Runs for every event, as a listener would.
         */
        public function __construct(private readonly Closure $listener) {}

        /**
         * Keep the event, then run the listener.
         */
        public function dispatch(PaymentEvent $event): void
        {
            $this->dispatched[] = $event;
            ($this->listener)();
        }
    };
    $checkout = hostedFieldsCheckout((new FakeHttpClient)->queueJson(['id' => 'txn-16', 'status' => 'AUTHORIZED']), $events);

    $beforePay = $checkout->announceOwed($session);
    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($beforePay)->toBe(0)
        ->and($duringPay)->toBe(0)
        ->and($events->dispatched)->toHaveCount(2);
});

it('stores and returns the charge outcome even when the logger itself fails', function (): void {
    $http = (new FakeHttpClient)->queueBody('{"reason":"SERVER_ERROR"}', 502);
    $logger = new class extends AbstractLogger
    {
        /**
         * Fail, as a logger with an unwritable file would.
         *
         * @param  array<mixed>  $context
         */
        public function log($level, string|Stringable $message, array $context = []): void
        {
            throw new RuntimeException('Log file is not writable');
        }
    };
    $checkout = hostedFieldsCheckout($http, hostedFieldsFailingDispatcher(HostedFieldsCharged::class, 1), logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Pending)
        ->and($replay->status)->toBe(PaymentStatus::Pending)
        ->and(chargeCount($http))->toBe(1);
});

it('stores an authorized charge as authorized when the operations logger around the driver fails', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-14', 'status' => 'AUTHORIZED']);
    $events = new RecordingEventDispatcher;
    $checkout = new HostedFieldsCheckout(
        new PaymentGatewayFactory($http, recordingResolver(testCredentials()), $events, new FailingLogger),
        new HostedFieldsTokens('test-secret'),
        new Repository(new ArrayStore),
        $events,
    );
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Authorized)
        ->and($first->success)->toBeTrue()
        ->and($first->transactionId)->toBe('txn-14')
        ->and($first->outcomeUnknown)->toBeFalse()
        ->and($replay->transactionId)->toBe('txn-14')
        ->and(hostedFieldsChargedEvents($events)[0]->answered)->toBeTrue()
        ->and(chargeCount($http))->toBe(1);
});

it('refuses a second charge while the first is still running', function (): void {
    $checkout = null;
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $nested = null;
    $http = hostedFieldsChargeHook(function () use (&$checkout, &$nested, $session): HttpResponse {
        $nested = hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, fakeJwt(['jti' => 'card-2'])));

        return new HttpResponse(201, (string) json_encode(['id' => 'txn-5', 'status' => 'AUTHORIZED']));
    }, new FakeHttpClient);
    $checkout = hostedFieldsCheckout($http);

    $result = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($nested)->toBe(HostedFieldsError::InProgress)
        ->and($result->transactionId)->toBe('txn-5')
        ->and($http->charges)->toBe(1);
});

it('reports a charge that raised an error the driver does not read as an outcome as pending, and replays it so', function (): void {
    $events = new RecordingEventDispatcher;
    $http = hostedFieldsChargeHook(static fn (): HttpResponse => throw new RuntimeException('Connection timed out'), new FakeHttpClient);
    $checkout = hostedFieldsCheckout($http, $events);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $charged = hostedFieldsChargedEvents($events);

    expect($first->status)->toBe(PaymentStatus::Pending)
        ->and($first->success)->toBeFalse()
        ->and($first->outcomeUnknown)->toBeTrue()
        ->and($first->code)->toBe('outcome_unknown')
        ->and($replay->status)->toBe(PaymentStatus::Pending)
        ->and($replay->outcomeUnknown)->toBeTrue()
        ->and($http->charges)->toBe(1)
        ->and($charged)->toHaveCount(1)
        ->and($charged[0]->result->status)->toBe(PaymentStatus::Pending);
});

it('stores a charge the gateway gave no outcome for as pending, replays it so, and logs it', function (HttpResponse $answer): void {
    $http = (new FakeHttpClient)->queue($answer);
    $events = new RecordingEventDispatcher;
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, $events, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $charged = hostedFieldsChargedEvents($events);

    expect($first->status)->toBe(PaymentStatus::Pending)
        ->and($first->success)->toBeFalse()
        ->and($first->outcomeUnknown)->toBeTrue()
        ->and($replay->status)->toBe(PaymentStatus::Pending)
        ->and($replay->success)->toBeFalse()
        ->and($replay->outcomeUnknown)->toBeTrue()
        ->and(chargeCount($http))->toBe(1)
        ->and(hostedFieldsEventCount($events->dispatched(), PaymentCharged::class))->toBe(1)
        ->and($charged)->toHaveCount(1)
        ->and($charged[0]->answered)->toBeTrue()
        ->and($charged[0]->result->outcomeUnknown)->toBeTrue()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('warning')
        ->and($logger->records[0]['message'])->toBe('gateway.hosted_fields.outcome_unknown')
        ->and($logger->records[0]['context'])->toMatchArray(['session' => 'session-1', 'order' => 'ORDER-1', 'status' => 'pending']);
})->with([
    'a gateway timeout' => fn (): HttpResponse => new HttpResponse(504, ''),
    'a server error with no CyberSource status' => fn (): HttpResponse => new HttpResponse(502, '<html>Bad gateway</html>'),
    'a processor timeout in the answer' => fn (): HttpResponse => new HttpResponse(201, (string) json_encode(['id' => 'txn-u', 'status' => 'SERVER_ERROR', 'errorInformation' => ['reason' => 'PROCESSOR_TIMEOUT']])),
]);

it('stores a charge refused for the merchant credentials as failed with no gateway code, and logs it as a configuration error', function (int $status, array $body): void {
    $http = (new FakeHttpClient)->queueJson($body, $status);
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Failed)
        ->and($first->success)->toBeFalse()
        ->and($first->outcomeUnknown)->toBeFalse()
        ->and($first->code)->toBeNull()
        ->and($first->message)->toBeNull()
        ->and($replay->status)->toBe(PaymentStatus::Failed)
        ->and($replay->code)->toBeNull()
        ->and(chargeCount($http))->toBe(1)
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('error')
        ->and($logger->records[0]['message'])->toBe('gateway.hosted_fields.merchant_credentials_rejected')
        ->and($logger->records[0]['context'])->toMatchArray(['session' => 'session-1', 'order' => 'ORDER-1', 'status' => 'failed']);
})->with([
    'refused credentials' => [401, ['response' => ['rmsg' => 'Authentication Failed']]],
    'missing permissions' => [403, ['status' => 'FORBIDDEN', 'reason' => 'NOT_AUTHORIZED', 'message' => 'The merchant is not enabled for this operation']],
]);

it('records one dashboard row per hosted fields charge, and marks the order paid only when money was taken', function (HttpResponse $answer, string $operation, PaymentStatus $status, bool $paid): void {
    $activity = new InMemoryPaymentActivity;
    $listener = new RecordingPaymentEventListener($activity);
    $events = new class($listener) implements EventDispatcher
    {
        /**
         * @param  RecordingPaymentEventListener  $listener  The dashboard recorder every event goes to.
         */
        public function __construct(private readonly RecordingPaymentEventListener $listener) {}

        /**
         * Hand the event to the dashboard recorder, as the host's event dispatcher would.
         */
        public function dispatch(PaymentEvent $event): void
        {
            $this->listener->handle($event);
        }
    };
    $checkout = hostedFieldsCheckout((new FakeHttpClient)->queue($answer), $events);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($activity->records)->toHaveCount(1)
        ->and($activity->records[0]->operation)->toBe($operation)
        ->and($activity->records[0]->status)->toBe($status)
        ->and($activity->records[0]->isPaid())->toBe($paid);
})->with([
    'an authorized charge' => [fn (): HttpResponse => new HttpResponse(201, (string) json_encode(['id' => 'txn-1', 'status' => 'AUTHORIZED'])), 'PaymentCharged', PaymentStatus::Authorized, true],
    'a charge the gateway gave no outcome for' => [fn (): HttpResponse => new HttpResponse(504, ''), 'PaymentCharged', PaymentStatus::Pending, false],
    'a charge refused with an error' => [fn (): HttpResponse => new HttpResponse(400, (string) json_encode(['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD'])), 'HostedFieldsCharged', PaymentStatus::Failed, false],
    'a charge the gateway answered as a duplicate' => [fn (): HttpResponse => new HttpResponse(409, (string) json_encode(['status' => 'CONFLICT'])), 'PaymentCharged', PaymentStatus::Pending, false],
    'a charge whose error leaves the outcome unknown' => [fn (): HttpResponse => new HttpResponse(429, (string) json_encode(['status' => 'TOO_MANY_REQUESTS'])), 'HostedFieldsCharged', PaymentStatus::Pending, false],
]);

it('reports a server error from the gateway as pending, not failed', function (): void {
    $http = (new FakeHttpClient)->queueBody('{"reason":"SERVER_ERROR"}', 502);

    $result = hostedFieldsCheckout($http)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($result->status)->toBe(PaymentStatus::Pending);
});

it('holds a charge answer that does not prove a refusal as pending, not failed', function (int $status, array $body): void {
    $http = (new FakeHttpClient)->queueJson($body, $status);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe(PaymentStatus::Pending)
        ->and($first->success)->toBeFalse()
        ->and($replay->status)->toBe(PaymentStatus::Pending)
        ->and(chargeCount($http))->toBe(1);
})->with([
    'a conflict' => [409, ['status' => 'CONFLICT']],
    'a duplicate request' => [400, ['status' => 'INVALID_REQUEST', 'reason' => 'DUPLICATE_REQUEST', 'message' => 'Declined - duplicate']],
    'a rate limit' => [429, ['status' => 'TOO_MANY_REQUESTS']],
]);

it('replays a stored outcome after the session has expired, without charging again', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-6', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);

    $checkout->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    $replay = $checkout->pay(hostedFieldsSession(['requirePayerAuth' => false, 'expiresAt' => new DateTimeImmutable('-1 minute')]), fakeJwt(['jti' => 'card-1']));

    expect($replay->status)->toBe(PaymentStatus::Authorized)
        ->and($replay->transactionId)->toBe('txn-6')
        ->and(chargeCount($http))->toBe(1);
});

it('keeps the outcome until the session expires when that is more than a day away', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-7', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['requirePayerAuth' => false, 'expiresAt' => new DateTimeImmutable('+2 days')]);

    $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    Carbon::setTestNow(Carbon::now()->addHours(25));

    try {
        $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    } finally {
        Carbon::setTestNow();
    }

    expect($replay->transactionId)->toBe('txn-7')
        ->and(chargeCount($http))->toBe(1);
});

it('cuts a session lifetime longer than a day to a day', function (): void {
    $http = (new FakeHttpClient)->queueBody(microformContext());
    $checkout = new HostedFieldsCheckout(
        new PaymentGatewayFactory($http, recordingResolver(testCredentials())),
        new HostedFieldsTokens('test-secret'),
        new Repository(new ArrayStore),
        ttlSeconds: 10 * 86400,
    );

    $issued = $checkout->start(new HostedFieldsSessionRequest('ORDER-1', Money::minor(25000, 'USD'), 'https://shop.example.com'));

    expect($issued->session->expiresAt->getTimestamp())->toBeLessThanOrEqual(time() + HostedFieldsCheckout::MAX_TTL_SECONDS);
});

it('deletes the 3-D Secure record of the card that paid once the outcome is stored', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment())->queueJson(['id' => 'txn-8', 'status' => 'AUTHORIZED']);
    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth($session, $card);
    $heldBeforePaying = $cache->has(hostedFieldsPayerAuthKey($card));
    $result = $checkout->pay($session, $card);

    expect($heldBeforePaying)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Authorized)
        ->and($cache->has(hostedFieldsPayerAuthKey($card)))->toBeFalse();
});

it('deletes the 3-D Secure record of every card the session enrolled once the outcome is stored', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(frictionlessEnrollment())
        ->queueJson(challengeEnrollment())
        ->queueJson(frictionlessEnrollment())
        ->queueJson(['id' => 'txn-17', 'status' => 'AUTHORIZED']);
    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $session = hostedFieldsSession();
    $cards = [fakeJwt(['jti' => 'card-1']), fakeJwt(['jti' => 'card-2']), fakeJwt(['jti' => 'card-3'])];

    foreach ($cards as $card) {
        $checkout->enrollPayerAuth($session, $card);
    }

    $heldBeforePaying = array_map(static fn (string $card): bool => $cache->has(hostedFieldsPayerAuthKey($card)), $cards);
    $result = $checkout->pay($session, $cards[2]);

    expect($heldBeforePaying)->toBe([true, true, true])
        ->and($result->status)->toBe(PaymentStatus::Authorized)
        ->and(array_map(static fn (string $card): bool => $cache->has(hostedFieldsPayerAuthKey($card)), $cards))->toBe([false, false, false])
        ->and(array_map(static fn (int $enrollment): bool => $cache->has('hyprpay:hosted-fields:session-1:payer-auth-index:'.$enrollment), [1, 2, 3]))->toBe([false, false, false]);
});

it('keeps only the fields a later step reads in a stored 3-D Secure record', function (array $answer, string $state, array $fields): void {
    $http = (new FakeHttpClient)->queueJson($answer);
    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->enrollPayerAuth(hostedFieldsSession(), $card);
    $record = $cache->get(hostedFieldsPayerAuthKey($card));

    expect(array_keys($record))->toBe(['state', 'success', 'status', 'authenticationTransactionId', 'consumerAuthenticationInformation', 'transientTokenFingerprint'])
        ->and($record['state'])->toBe($state)
        ->and($record['consumerAuthenticationInformation'])->toEqual($fields);
})->with([
    'a frictionless pass' => [
        ['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => [...frictionlessEnrollment()['consumerAuthenticationInformation'], 'pareq' => 'PAREQ', 'acsUrl' => 'https://acs.test/legacy', 'eci' => '05', 'indicator' => 'vbv']],
        'authenticated',
        [
            'cavv' => 'SERVER-CAVV',
            'eciRaw' => '05',
            'xid' => 'SERVER-XID',
            'paresStatus' => 'Y',
            'veresEnrolled' => 'Y',
            'authenticationTransactionId' => 'auth-1',
            'directoryServerTransactionId' => 'ds-1',
            'paSpecificationVersion' => '2.2.0',
            'indicator' => 'vbv',
            'ecommerceIndicator' => 'vbv',
        ],
    ],
    'a challenge' => [
        challengeEnrollment(),
        'challenge',
        ['veresEnrolled' => 'Y', 'authenticationTransactionId' => 'auth-2'],
    ],
]);

it('does not write back the 3-D Secure record of an enrollment that finishes after the session was paid', function (): void {
    $checkout = null;
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $answers = (new FakeHttpClient)->queueJson(['id' => 'txn-18', 'status' => 'AUTHORIZED']);
    $http = new class(function () use (&$checkout, $session): void {
        $checkout->pay($session, fakeJwt(['jti' => 'card-2']));
    }, $answers) implements HttpClient
    {
        /**
         * @param  Closure(): void  $whileEnrolling  Runs while the enrollment call is in flight.
         */
        public function __construct(private readonly Closure $whileEnrolling, private readonly FakeHttpClient $answers) {}

        /**
         * Pay the session while the enrollment is in flight, then answer it with a frictionless pass.
         */
        public function send(HttpRequest $request): HttpResponse
        {
            if (! str_ends_with($request->url, '/risk/v1/authentications')) {
                return $this->answers->send($request);
            }

            ($this->whileEnrolling)();

            return new HttpResponse(201, (string) json_encode(frictionlessEnrollment()));
        }
    };
    $cache = new Repository(new ArrayStore);
    $checkout = hostedFieldsCheckout($http, cache: $cache);
    $card = fakeJwt(['jti' => 'card-1']);

    $enrolled = $checkout->enrollPayerAuth($session, $card);

    expect($enrolled->success)->toBeTrue()
        ->and($cache->has('hyprpay:hosted-fields:session-1:outcome'))->toBeTrue()
        ->and($cache->has(hostedFieldsPayerAuthKey($card)))->toBeFalse()
        ->and($cache->has('hyprpay:hosted-fields:session-1:payer-auth-index:1'))->toBeFalse();
});

it('pays on the same checkout after a refusal raised while holding the pay lock', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment())->queueJson(['id' => 'txn-9', 'status' => 'AUTHORIZED']);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession();
    $card = fakeJwt(['jti' => 'card-1']);

    $refused = hostedFieldsError(fn (): PaymentResult => $checkout->pay($session, $card));
    $checkout->enrollPayerAuth($session, $card);

    expect($refused)->toBe(HostedFieldsError::PayerAuthRequired)
        ->and($checkout->pay($session, $card)->status)->toBe(PaymentStatus::Authorized);
});

it('refuses enrollments past the session limit before calling the gateway', function (): void {
    $http = (new FakeHttpClient)->queueJson(frictionlessEnrollment())->queueJson(frictionlessEnrollment());
    $checkout = hostedFieldsCheckout($http, maxEnrollments: 2);
    $session = hostedFieldsSession();

    $checkout->enrollPayerAuth($session, fakeJwt(['jti' => 'card-1']));
    $checkout->enrollPayerAuth($session, fakeJwt(['jti' => 'card-2']));

    expect(hostedFieldsError(fn (): PayerAuthResult => $checkout->enrollPayerAuth($session, fakeJwt(['jti' => 'card-3']))))->toBe(HostedFieldsError::TooManyAttempts)
        ->and($http->requestCount())->toBe(2);
});

it('refuses every step before the charge once the session has a pay outcome', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-10', 'status' => 'DECLINED'], 201);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);
    $card = fakeJwt(['jti' => 'card-1']);

    $checkout->pay($session, $card);

    expect(hostedFieldsError(fn (): mixed => $checkout->context($session)))->toBe(HostedFieldsError::SessionUsed)
        ->and(hostedFieldsError(fn (): mixed => $checkout->setupPayerAuth($session, $card)))->toBe(HostedFieldsError::SessionUsed)
        ->and(hostedFieldsError(fn (): mixed => $checkout->enrollPayerAuth($session, $card)))->toBe(HostedFieldsError::SessionUsed)
        ->and(hostedFieldsError(fn (): mixed => $checkout->validatePayerAuth($session, $card)))->toBe(HostedFieldsError::SessionUsed)
        ->and($http->requestCount())->toBe(1);
});

it('reports a request the gateway refused outright as failed, and stores it so', function (int $status, array $body, string $code): void {
    $http = (new FakeHttpClient)->queueJson($body, $status);
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $result = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->outcomeUnknown)->toBeFalse()
        ->and($result->code)->toBe($code)
        ->and($replay->status)->toBe(PaymentStatus::Failed)
        ->and($replay->code)->toBe($code)
        ->and(chargeCount($http))->toBe(1);
})->with([
    'a 400' => [400, ['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD', 'message' => 'Declined - The request is missing one or more fields'], 'MISSING_FIELD'],
    'a 404' => [404, ['status' => 'NOT_FOUND', 'reason' => 'NOT_FOUND', 'message' => 'The requested resource does not exist'], 'NOT_FOUND'],
    'a 422' => [422, ['status' => 'INVALID_REQUEST', 'reason' => 'PROCESSOR_ERROR', 'message' => 'Unprocessable entity'], 'PROCESSOR_ERROR'],
]);

it('keeps gateway and transport text out of an outcome built from a charge error, and in the event and the log', function (int $status, PaymentStatus $outcome): void {
    $http = (new FakeHttpClient)->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD', 'message' => 'Declined - The request is missing one or more fields'], $status);
    $events = new RecordingEventDispatcher;
    $logger = new MemoryLogger;
    $checkout = hostedFieldsCheckout($http, $events, logger: $logger);
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    $first = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    $replay = $checkout->pay($session, fakeJwt(['jti' => 'card-1']));

    expect($first->status)->toBe($outcome)
        ->and($first->message)->toBeNull()
        ->and($replay->message)->toBeNull()
        ->and(hostedFieldsChargedEvents($events)[0]->result->raw['message'])->toBe('Declined - The request is missing one or more fields')
        ->and($logger->records[0]['message'])->toBe('gateway.hosted_fields.charge_error')
        ->and($logger->records[0]['context']['session'])->toBe('session-1');
})->with([
    'a refused request' => [400, PaymentStatus::Failed],
    'a server error' => [502, PaymentStatus::Pending],
]);

it('refuses every step of an expired session without calling the gateway', function (): void {
    $http = new FakeHttpClient;
    $checkout = hostedFieldsCheckout($http);
    $session = hostedFieldsSession(['expiresAt' => new DateTimeImmutable('-1 minute'), 'requirePayerAuth' => false]);
    $card = fakeJwt(['jti' => 'card-1']);

    expect(hostedFieldsError(fn (): mixed => $checkout->context($session)))->toBe(HostedFieldsError::SessionExpired)
        ->and(hostedFieldsError(fn (): mixed => $checkout->enrollPayerAuth($session, $card)))->toBe(HostedFieldsError::SessionExpired)
        ->and(hostedFieldsError(fn (): mixed => $checkout->pay($session, $card)))->toBe(HostedFieldsError::SessionExpired)
        ->and($http->requestCount())->toBe(0);
});

it('refuses to pay a session for another gateway', function (): void {
    $http = new FakeHttpClient;
    $session = hostedFieldsSession(['gateway' => GatewayName::Paymob]);

    expect(fn (): PaymentResult => hostedFieldsCheckout($http)->pay($session, fakeJwt(['jti' => 'card-1'])))
        ->toThrow(UnsupportedOperationException::class)
        ->and($http->requestCount())->toBe(0);
});
