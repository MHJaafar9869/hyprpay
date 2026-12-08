<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Contract\EventDispatcher;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Event\HostedFieldsCharged;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\GatewayServiceProvider;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\Controllers\HostedFieldsController;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\Middleware\AuthenticateHostedFieldsSession;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;
use Hyprpay\Payments\Tests\Support\ArrayConfig;
use Hyprpay\Payments\Tests\Support\MemoryLogger;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;

/**
 * An in-memory cache store that notes how long each lock it hands out is held for.
 */
final class LockRecordingArrayStore extends ArrayStore
{
    /**
     * @var list<int>
     */
    public array $lockSeconds = [];

    /**
     * Hand out an in-memory lock, noting its lifetime.
     *
     * @param  string  $name
     * @param  int  $seconds
     * @param  string|null  $owner
     */
    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->lockSeconds[] = $seconds;

        return parent::lock($name, $seconds, $owner);
    }
}

/**
 * A cache factory that hands out one repository and notes every store name asked for.
 */
final class StoreRecordingCacheFactory implements CacheFactory
{
    /**
     * @var list<string|null>
     */
    public array $stores = [];

    public function __construct(public readonly Repository $repository) {}

    /**
     * Note the store name and return the one repository.
     *
     * @param  string|null  $name
     */
    public function store($name = null): Repository
    {
        $this->stores[] = $name;

        return $this->repository;
    }
}

/**
 * A log manager that hands out one in-memory logger and notes every channel asked for.
 */
final class ChannelRecordingLogManager extends LogManager
{
    /**
     * @var list<mixed>
     */
    public array $requested = [];

    public function __construct(Container $app, public readonly MemoryLogger $logger)
    {
        parent::__construct($app);
    }

    /**
     * Note the channel and return the one logger.
     *
     * @param  mixed  $channel
     */
    public function channel($channel = null): MemoryLogger
    {
        $this->requested[] = $channel;

        return $this->logger;
    }
}

/**
 * Register the provider's hosted fields bindings into a bare container.
 *
 * Only the hosted fields bindings are registered: the rest of register() wants a full Laravel
 * application (paths, the real log manager), which these tests do not need.
 *
 * @param  array<string, mixed>  $config  The whole configuration, `gateway` and `app` keys included.
 * @param  EventDispatcher|null  $events  The dispatcher to bind; a recording one when null.
 * @return array{0: Container, 1: FakeHttpClient, 2: EventDispatcher, 3: StoreRecordingCacheFactory, 4: LockRecordingArrayStore, 5: ChannelRecordingLogManager}
 */
function hostedFieldsProviderContainer(array $config, ?EventDispatcher $events = null): array
{
    $app = new Container;
    $http = new FakeHttpClient;
    $events ??= new RecordingEventDispatcher;
    $store = new LockRecordingArrayStore;
    $caches = new StoreRecordingCacheFactory(new Repository($store));
    $logs = new ChannelRecordingLogManager($app, new MemoryLogger);

    $app->instance(ConfigRepository::class, new ArrayConfig($config));
    $app->instance(PaymentGatewayFactory::class, new PaymentGatewayFactory($http, recordingResolver(testCredentials())));
    $app->instance(EventDispatcher::class, $events);
    $app->instance(CacheFactory::class, $caches);
    $app->instance(LogManager::class, $logs);

    $provider = new GatewayServiceProvider($app);
    (new ReflectionMethod($provider, 'registerHostedFields'))->invoke($provider);

    return [$app, $http, $events, $caches, $store, $logs];
}

it('signs client tokens with the application key when no hosted fields secret is set', function (?string $secret): void {
    [$app] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['secret' => $secret]]]);

    $token = $app->make(HostedFieldsTokens::class)->issue(hostedFieldsSession());

    expect((new HostedFieldsTokens('base64:app-key'))->verify($token, 'https://shop.example.com')->id)->toBe('session-1');
})->with([
    'no secret' => null,
    'a blank secret' => '',
]);

it('signs client tokens with the hosted fields secret when one is set', function (): void {
    [$app] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['secret' => 'fields-secret']]]);

    $token = $app->make(HostedFieldsTokens::class)->issue(hostedFieldsSession());

    expect((new HostedFieldsTokens('fields-secret'))->verify($token, 'https://shop.example.com')->id)->toBe('session-1');
});

it('refuses to sign client tokens when neither a secret nor an application key is set', function (): void {
    [$app] = hostedFieldsProviderContainer(['app' => ['key' => ''], 'gateway' => ['hosted_fields' => ['secret' => '']]]);

    expect(fn (): string => $app->make(HostedFieldsTokens::class)->issue(hostedFieldsSession()))->toThrow(LogicException::class);
});

it('dispatches hosted fields events only while events are enabled', function (bool $enabled, int $expected): void {
    [$app, $http, $events] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['events' => ['enabled' => $enabled]]]);
    $http->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($events)->toBeInstanceOf(RecordingEventDispatcher::class)
        ->and(array_filter($events->dispatched(), static fn (PaymentEvent $event): bool => $event instanceof HostedFieldsCharged))->toHaveCount($expected);
})->with([
    'enabled' => [true, 1],
    'disabled' => [false, 0],
]);

it('logs a failing charge listener to the package log channel', function (): void {
    $events = new class implements EventDispatcher
    {
        /**
         * Throw for every event, as a broken listener would.
         */
        public function dispatch(PaymentEvent $event): void
        {
            throw new RuntimeException('Listener down');
        }
    };
    [$app, $http, , , , $logs] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key']], $events);
    $http->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $result = $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($result->transactionId)->toBe('txn-1')
        ->and($logs->requested)->toBe(['hyprpay'])
        ->and($logs->logger->records)->toHaveCount(2)
        ->and($logs->logger->records[0]['message'])->toBe('gateway.hosted_fields.listener_failed');
});

it('logs a gateway error the routes answer as gateway_error to the package log channel', function (): void {
    [$app, $http, , , , $logs] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key']]);
    $http->queueJson(['reason' => 'SERVER_ERROR'], 500);
    $request = Request::create('/hyprpay/hosted-fields/context', 'POST');
    $request->attributes->set(AuthenticateHostedFieldsSession::SESSION, hostedFieldsSession());

    $response = $app->make(HostedFieldsController::class)->context($request);

    expect($response->getStatusCode())->toBe(502)
        ->and(array_column($logs->logger->records, 'message'))->toBe(['gateway.hosted_fields.gateway_error']);
});

it('keeps hosted fields state in the configured cache store', function (?string $store): void {
    [$app, , , $caches] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['cache' => $store]]]);

    $app->make(HostedFieldsCheckout::class);

    expect($caches->stores)->toBe([$store]);
})->with([
    'a named store' => 'redis',
    'the default store' => null,
]);

it('holds the pay lock for every attempt the retry client makes and every backoff it sleeps, plus a margin', function (array $http, int $timeout, int $attempts, int $baseDelayMs, int $expected): void {
    [$app, $client, , , $store] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['http' => $http]]);
    $client->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $unavailable = new FakeHttpClient;
    $sleptMicroseconds = 0;

    foreach (range(1, $attempts) as $ignored) {
        $unavailable->queueBody('', 503);
    }

    $retrying = new RetryingHttpClient($unavailable, $attempts, $baseDelayMs, sleeper: static function (int $microseconds) use (&$sleptMicroseconds): void {
        $sleptMicroseconds += $microseconds;
    });
    $retrying->send(new HttpRequest('POST', 'https://apitest.cybersource.com/pts/v2/payments'));

    $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($unavailable->requestCount())->toBe($attempts)
        ->and($timeout * $attempts + (int) ceil($sleptMicroseconds / 1_000_000) + 30)->toBe($expected)
        ->and($store->lockSeconds)->toBe([$expected]);
})->with([
    'three 10 second attempts with 0.6 seconds of backoff' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200], 10, 3, 200, 61],
    'five 5 second attempts with 22.5 seconds of backoff' => [['timeout' => 5, 'retries' => 4, 'retry_base_delay_ms' => 1500], 5, 5, 1500, 78],
    'the transport defaults' => [[], 30, 3, 200, 121],
    'no retries' => [['timeout' => 20, 'retries' => 0, 'retry_base_delay_ms' => 200], 20, 1, 200, 50],
    'a negative retry count' => [['timeout' => 20, 'retries' => -1, 'retry_base_delay_ms' => 200], 20, 1, 200, 50],
]);

it("adds the rate limiter's longest wait to every attempt the pay lock covers", function (array $http, int $expected): void {
    [$app, $client, , , $store] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['http' => $http]]);
    $client->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($store->lockSeconds)->toBe([$expected]);
})->with([
    'two requests per five seconds, so up to 3 seconds per attempt' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200, 'rate_limit' => true, 'rate_limit_max_requests' => 2, 'rate_limit_per_seconds' => 5], 70],
    'the limiter defaults, so up to 1 second per attempt' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200, 'rate_limit' => true], 64],
    'a zero window and limit, read as one request per second' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200, 'rate_limit' => true, 'rate_limit_max_requests' => 0, 'rate_limit_per_seconds' => 0], 64],
    'rate limiting off' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200, 'rate_limit' => false, 'rate_limit_max_requests' => 2, 'rate_limit_per_seconds' => 5], 61],
]);

it('holds the pay lock for the longest session lifetime when the transport sets no timeout', function (int $timeout): void {
    [$app, $client, , , $store] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['http' => ['timeout' => $timeout, 'retries' => 2, 'rate_limit' => true]]]);
    $client->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($store->lockSeconds)->toBe([HostedFieldsCheckout::MAX_TTL_SECONDS]);
})->with([
    'a timeout of 0, which a blank GATEWAY_HTTP_TIMEOUT also gives' => 0,
    'a negative timeout' => -1,
]);

it('limits enrollments per session to the configured number', function (): void {
    [$app, $http] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['max_enrollments' => 1]]]);
    $http->queueJson(['status' => 'AUTHENTICATION_FAILED']);
    $checkout = $app->make(HostedFieldsCheckout::class);

    $checkout->enrollPayerAuth(hostedFieldsSession(), fakeJwt(['jti' => 'card-1']));

    expect(hostedFieldsError(fn (): PayerAuthResult => $checkout->enrollPayerAuth(hostedFieldsSession(), fakeJwt(['jti' => 'card-2']))))->toBe(HostedFieldsError::TooManyAttempts)
        ->and($http->requestCount())->toBe(1);
});
