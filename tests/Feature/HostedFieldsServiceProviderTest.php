<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Contract\EventDispatcher;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Event\HostedFieldsCharged;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\GatewayServiceProvider;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Tests\Support\ArrayConfig;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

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
 * Register the provider's hosted fields bindings into a bare container.
 *
 * Only the hosted fields bindings are registered: the rest of register() wants a full Laravel
 * application (paths, the log manager), which these tests do not need.
 *
 * @param  array<string, mixed>  $config  The whole configuration, `gateway` and `app` keys included.
 * @return array{0: Container, 1: FakeHttpClient, 2: RecordingEventDispatcher, 3: StoreRecordingCacheFactory, 4: LockRecordingArrayStore}
 */
function hostedFieldsProviderContainer(array $config): array
{
    $app = new Container;
    $http = new FakeHttpClient;
    $events = new RecordingEventDispatcher;
    $store = new LockRecordingArrayStore;
    $caches = new StoreRecordingCacheFactory(new Repository($store));

    $app->instance(ConfigRepository::class, new ArrayConfig($config));
    $app->instance(PaymentGatewayFactory::class, new PaymentGatewayFactory($http, recordingResolver(testCredentials())));
    $app->instance(EventDispatcher::class, $events);
    $app->instance(CacheFactory::class, $caches);

    $provider = new GatewayServiceProvider($app);
    (new ReflectionMethod($provider, 'registerHostedFields'))->invoke($provider);

    return [$app, $http, $events, $caches, $store];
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

    expect(array_filter($events->dispatched(), static fn (PaymentEvent $event): bool => $event instanceof HostedFieldsCharged))->toHaveCount($expected);
})->with([
    'enabled' => [true, 1],
    'disabled' => [false, 0],
]);

it('keeps hosted fields state in the configured cache store', function (?string $store): void {
    [$app, , , $caches] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['cache' => $store]]]);

    $app->make(HostedFieldsCheckout::class);

    expect($caches->stores)->toBe([$store]);
})->with([
    'a named store' => 'redis',
    'the default store' => null,
]);

it('holds the pay lock for as long as the transport can take on a charge', function (array $http, int $expected): void {
    [$app, $client, , , $store] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['http' => $http]]);
    $client->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $app->make(HostedFieldsCheckout::class)->pay(hostedFieldsSession(['requirePayerAuth' => false]), fakeJwt(['jti' => 'card-1']));

    expect($store->lockSeconds)->toBe([$expected]);
})->with([
    'three 10 second attempts with 0.6 seconds of backoff' => [['timeout' => 10, 'retries' => 2, 'retry_base_delay_ms' => 200], 61],
    'the transport defaults' => [[], 121],
    'no retries' => [['timeout' => 20, 'retries' => 0, 'retry_base_delay_ms' => 200], 50],
]);

it('limits enrollments per session to the configured number', function (): void {
    [$app, $http] = hostedFieldsProviderContainer(['app' => ['key' => 'base64:app-key'], 'gateway' => ['hosted_fields' => ['max_enrollments' => 1]]]);
    $http->queueJson(['status' => 'AUTHENTICATION_FAILED']);
    $checkout = $app->make(HostedFieldsCheckout::class);

    $checkout->enrollPayerAuth(hostedFieldsSession(), fakeJwt(['jti' => 'card-1']));

    expect(hostedFieldsError(fn (): PayerAuthResult => $checkout->enrollPayerAuth(hostedFieldsSession(), fakeJwt(['jti' => 'card-2']))))->toBe(HostedFieldsError::TooManyAttempts)
        ->and($http->requestCount())->toBe(1);
});
