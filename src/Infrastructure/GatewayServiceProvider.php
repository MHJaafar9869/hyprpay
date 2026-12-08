<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure;

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Contract\CredentialResolver;
use Hyprpay\Payments\Domain\Contract\EventDispatcher;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Contract\PrunesPaymentActivity;
use Hyprpay\Payments\Domain\Contract\ReadsLog;
use Hyprpay\Payments\Domain\Contract\ReadsPaymentActivity;
use Hyprpay\Payments\Domain\Contract\RecordsPaymentActivity;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Infrastructure\Console\InstallCommand;
use Hyprpay\Payments\Infrastructure\Console\PruneCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileAirwallexCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileAuthorizeNetCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileCybersourceCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileFawryCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileMpgsCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcilePaylinkCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcilePaymobCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcilePayPalCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcilePaytabsCommand;
use Hyprpay\Payments\Infrastructure\Console\ReconcileTamaraCommand;
use Hyprpay\Payments\Infrastructure\Credentials\ConfigCredentialResolver;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\DiscardActivity;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\PruneActivityInDatabase;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\PruneNothing;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\RecordActivityToCache;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\RecordActivityToDatabase;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\NoRecentActivity;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentActivityFromCache;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentActivityFromDatabase;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentLogEntries;
use Hyprpay\Payments\Infrastructure\Events\LaravelEventDispatcher;
use Hyprpay\Payments\Infrastructure\Events\LoggingPaymentEventListener;
use Hyprpay\Payments\Infrastructure\Events\RecordingPaymentEventListener;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\ApiResponseRecorder;
use Hyprpay\Payments\Infrastructure\Http\Controllers\HostedFieldsController;
use Hyprpay\Payments\Infrastructure\Http\LaravelHttpClient;
use Hyprpay\Payments\Infrastructure\Http\LoggingHttpClient;
use Hyprpay\Payments\Infrastructure\Http\Middleware\AuthenticateHostedFieldsSession;
use Hyprpay\Payments\Infrastructure\Http\Middleware\AuthorizeDashboard;
use Hyprpay\Payments\Infrastructure\Http\RateLimitingHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RecordingHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Laravel service provider that wires the gateway SDK into the container.
 *
 * Merges the package config, registers a dedicated daily "hyprpay" log channel for the
 * SDK's own logs, binds the HttpClient, CredentialResolver, and EventDispatcher ports to
 * their Laravel adapters, registers the PaymentGatewayFactory as a singleton, registers the
 * audit-logging payment-event listener when enabled, and publishes the config file in the console.
 */
final class GatewayServiceProvider extends ServiceProvider
{
    /**
     * Seconds a hosted fields pay lock outlives the longest the transport can take on a charge.
     */
    private const HOSTED_FIELDS_LOCK_MARGIN_SECONDS = 30;

    /**
     * Register SDK bindings: merge config and bind the HTTP client, credential
     * resolver, and the gateway factory singleton into the container.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/gateway.php', 'gateway');

        $this->registerPackageLogChannel($this->app);

        /* scoped, not singleton: a queue worker or Octane server keeps one container alive across
           many jobs/requests, and a singleton buffer would carry a call recorded during one
           payment into the next one's activity record. Scoped bindings are flushed between them. */
        $this->app->scoped(ApiResponseRecorder::class, static fn (): ApiResponseRecorder => new ApiResponseRecorder);

        $this->app->bind(HttpClient::class, static function (Application $app): HttpClient {
            $config = $app->make(ConfigRepository::class);

            $transport = new LaravelHttpClient(
                $app->make(HttpFactory::class),
                self::httpTimeoutSeconds($config),
            );

            if (Value::bool($config->get('gateway.http.rate_limit'))) {
                $transport = new RateLimitingHttpClient(
                    $transport,
                    self::httpRateLimitMaxRequests($config),
                    self::httpRateLimitPerSeconds($config),
                );
            }

            if (Value::bool($config->get('gateway.http.logging'))) {
                $transport = new LoggingHttpClient($transport, $app->make(LoggerInterface::class));
            }

            if (Value::bool($config->get('gateway.dashboard.store.api_responses'))) {
                $transport = new RecordingHttpClient($transport, $app->make(ApiResponseRecorder::class));
            }

            return new RetryingHttpClient(
                $transport,
                self::httpAttempts($config),
                self::httpRetryBaseDelayMs($config),
                retryableExceptions: [ConnectionException::class],
            );
        });

        $this->app->bind(CredentialResolver::class, static fn (Application $app): CredentialResolver => new ConfigCredentialResolver(
            $app->make(ConfigRepository::class),
        ));

        $this->app->bind(EventDispatcher::class, static fn (Application $app): EventDispatcher => new LaravelEventDispatcher(
            $app->make(EventsDispatcher::class),
        ));

        $this->app->bind(RecordsPaymentActivity::class, static function (Application $app): RecordsPaymentActivity {
            $config = $app->make(ConfigRepository::class);

            if (! Value::bool($config->get('gateway.dashboard.store.enabled'))) {
                return new DiscardActivity;
            }

            return match (self::storeDriver($config)) {
                'null' => new DiscardActivity,
                'cache' => new RecordActivityToCache(
                    $app->make(CacheFactory::class),
                    Value::nullableString($config->get('gateway.dashboard.store.cache')),
                    Value::string($config->get('gateway.dashboard.store.key'), 'hyprpay:activity'),
                    Value::int($config->get('gateway.dashboard.store.limit'), 500),
                ),
                default => new RecordActivityToDatabase(
                    $app->make(ConnectionResolverInterface::class),
                    Value::nullableString($config->get('gateway.dashboard.store.database.connection')),
                    Value::string($config->get('gateway.dashboard.store.database.prefix'), 'hyprpay_'),
                ),
            };
        });

        $this->app->bind(PrunesPaymentActivity::class, static function (Application $app): PrunesPaymentActivity {
            $config = $app->make(ConfigRepository::class);

            if (! Value::bool($config->get('gateway.dashboard.store.enabled')) || self::storeDriver($config) !== 'database') {
                return new PruneNothing;
            }

            return new PruneActivityInDatabase(
                $app->make(ConnectionResolverInterface::class),
                Value::nullableString($config->get('gateway.dashboard.store.database.connection')),
                Value::string($config->get('gateway.dashboard.store.database.prefix'), 'hyprpay_'),
            );
        });

        $this->app->bind(ReadsPaymentActivity::class, static function (Application $app): ReadsPaymentActivity {
            $config = $app->make(ConfigRepository::class);

            if (! Value::bool($config->get('gateway.dashboard.store.enabled'))) {
                return new NoRecentActivity;
            }

            return match (self::storeDriver($config)) {
                'null' => new NoRecentActivity,
                'cache' => new RecentActivityFromCache(
                    $app->make(CacheFactory::class),
                    Value::nullableString($config->get('gateway.dashboard.store.cache')),
                    Value::string($config->get('gateway.dashboard.store.key'), 'hyprpay:activity'),
                ),
                default => new RecentActivityFromDatabase(
                    $app->make(ConnectionResolverInterface::class),
                    Value::nullableString($config->get('gateway.dashboard.store.database.connection')),
                    Value::string($config->get('gateway.dashboard.store.database.prefix'), 'hyprpay_'),
                ),
            };
        });

        $this->app->bind(ReadsLog::class, static fn (Application $app): ReadsLog => new RecentLogEntries(
            $app->storagePath('logs'),
            'hyprpay',
        ));

        $this->app->singleton(PaymentGatewayFactory::class, static function (Application $app): PaymentGatewayFactory {
            $config = $app->make(ConfigRepository::class);

            return new PaymentGatewayFactory(
                $app->make(HttpClient::class),
                $app->make(CredentialResolver::class),
                Value::bool($config->get('gateway.events.enabled', true)) ? $app->make(EventDispatcher::class) : null,
                Value::bool($config->get('gateway.logging.operations')) ? self::packageLogger($app) : null,
            );
        });

        $this->app->when(LoggingPaymentEventListener::class)
            ->needs(LoggerInterface::class)
            ->give(static fn (Application $app): LoggerInterface => self::packageLogger($app));

        $this->registerHostedFields();
    }

    /**
     * Bind the hosted card fields token signer and checkout to their configuration.
     *
     * The token secret falls back to the application key when no dedicated secret is set, and
     * the checkout's state lives in the configured cache store. Like the factory, the checkout
     * dispatches events only while `gateway.events.enabled` is on. The checkout and the routes'
     * controller log what they handle instead of throwing (a charge error, a failing charge
     * listener, a gateway error) to the package's log channel. The checkout's pay lock is held for as long as the HTTP
     * transport can take to answer a charge, rate limiting included, or for a session's longest
     * lifetime when the transport sets no timeout (see {@see hostedFieldsLockSeconds()}).
     */
    private function registerHostedFields(): void
    {
        $this->app->bind(HostedFieldsTokens::class, static function (Container $app): HostedFieldsTokens {
            $config = $app->make(ConfigRepository::class);

            return new HostedFieldsTokens(
                Value::nullableString($config->get('gateway.hosted_fields.secret')) ?? Value::string($config->get('app.key')),
            );
        });

        $this->app->bind(HostedFieldsCheckout::class, static function (Container $app): HostedFieldsCheckout {
            $config = $app->make(ConfigRepository::class);

            return new HostedFieldsCheckout(
                gateways: $app->make(PaymentGatewayFactory::class),
                tokens: $app->make(HostedFieldsTokens::class),
                cache: $app->make(CacheFactory::class)->store(Value::nullableString($config->get('gateway.hosted_fields.cache'))),
                events: Value::bool($config->get('gateway.events.enabled', true)) ? $app->make(EventDispatcher::class) : null,
                ttlSeconds: Value::int($config->get('gateway.hosted_fields.ttl'), 1800),
                payLockSeconds: self::hostedFieldsLockSeconds($config),
                maxEnrollments: Value::int($config->get('gateway.hosted_fields.max_enrollments'), 5),
                logger: self::packageLogger($app),
            );
        });

        $this->app->when(HostedFieldsController::class)
            ->needs(LoggerInterface::class)
            ->give(static fn (Container $app): LoggerInterface => self::packageLogger($app));
    }

    /**
     * How long a hosted fields charge may hold its pay lock, from the HTTP transport settings.
     *
     * Read from the same settings the {@see RetryingHttpClient} and the
     * {@see RateLimitingHttpClient} are built with ({@see httpTimeoutSeconds()},
     * {@see httpAttempts()}, {@see httpRetryBaseDelayMs()}, {@see httpRateLimitWaitSeconds()}).
     * The retry client makes up to that many attempts of up to the timeout each, and sleeps
     * `baseDelayMs * 2^(n-1)` after failed attempt n whenever another attempt follows, so the
     * attempts - 1 sleeps add up to `baseDelayMs * (2^(attempts-1) - 1)`. With rate limiting on,
     * each attempt may also wait for the limiter first. The lock covers all of that plus a margin
     * for the work around the call (the cache writes and the event listeners), so it cannot
     * expire while a charge is still waiting on the gateway.
     *
     * A timeout of 0 or less (a blank `GATEWAY_HTTP_TIMEOUT` reads as 0) sets no read timeout, so
     * an attempt has no upper bound. The lock is then held for
     * {@see HostedFieldsCheckout::MAX_TTL_SECONDS}, the longest a session can live: by the time
     * it expires, the session has expired too, and an expired session with no outcome is never
     * charged. A process killed mid-charge (a web server's own request timeout, say) leaves the
     * session refused as in progress until then; settle that order by its reference.
     */
    private static function hostedFieldsLockSeconds(ConfigRepository $config): int
    {
        $timeout = self::httpTimeoutSeconds($config);

        if ($timeout <= 0) {
            return HostedFieldsCheckout::MAX_TTL_SECONDS;
        }

        $attempts = self::httpAttempts($config);
        $backoffMs = self::httpRetryBaseDelayMs($config) * ((2 ** ($attempts - 1)) - 1);

        return ($timeout + self::httpRateLimitWaitSeconds($config)) * $attempts
            + (int) ceil($backoffMs / 1000)
            + self::HOSTED_FIELDS_LOCK_MARGIN_SECONDS;
    }

    /**
     * The longest the rate limiter can hold back one attempt, in whole seconds; 0 when `gateway.http.rate_limit` is off.
     *
     * The {@see RateLimitingHttpClient} refills `max_requests` tokens every `per_seconds`, and an
     * attempt that finds the bucket empty waits for one token: at most `per_seconds / max_requests`.
     */
    private static function httpRateLimitWaitSeconds(ConfigRepository $config): int
    {
        if (! Value::bool($config->get('gateway.http.rate_limit'))) {
            return 0;
        }

        return (int) ceil(self::httpRateLimitPerSeconds($config) / self::httpRateLimitMaxRequests($config));
    }

    /**
     * Requests the rate limiter admits per window (`gateway.http.rate_limit_max_requests`, 10 by default), at least 1.
     */
    private static function httpRateLimitMaxRequests(ConfigRepository $config): int
    {
        return max(1, Value::int($config->get('gateway.http.rate_limit_max_requests'), 10));
    }

    /**
     * Length of the rate limiter's window in seconds (`gateway.http.rate_limit_per_seconds`, 1 by default), at least 1.
     */
    private static function httpRateLimitPerSeconds(ConfigRepository $config): int
    {
        return max(1, Value::int($config->get('gateway.http.rate_limit_per_seconds'), 1));
    }

    /**
     * Seconds the HTTP transport waits for one attempt (`gateway.http.timeout`, 30 by default).
     */
    private static function httpTimeoutSeconds(ConfigRepository $config): int
    {
        return Value::int($config->get('gateway.http.timeout'), 30);
    }

    /**
     * Attempts the HTTP transport makes at most: the first one and `gateway.http.retries` retries (2 by default).
     *
     * A negative retry count makes one attempt, as no retries would.
     */
    private static function httpAttempts(ConfigRepository $config): int
    {
        return max(0, Value::int($config->get('gateway.http.retries'), 2)) + 1;
    }

    /**
     * Milliseconds the HTTP transport backs off before its first retry (`gateway.http.retry_base_delay_ms`, 200 by default), doubled before each later one.
     */
    private static function httpRetryBaseDelayMs(ConfigRepository $config): int
    {
        return Value::int($config->get('gateway.http.retry_base_delay_ms'), 200);
    }

    /**
     * Register a dedicated daily "hyprpay" log channel (hyprpay-YYYY-MM-DD.log) unless the
     * host has already defined one, so the SDK's logs stay out of the default application log.
     */
    private function registerPackageLogChannel(Application $app): void
    {
        $config = $app->make(ConfigRepository::class);

        if (is_array($config->get('logging.channels.hyprpay'))) {
            return;
        }

        $config->set('logging.channels.hyprpay', [
            'driver' => 'daily',
            'path' => $app->storagePath('logs/hyprpay.log'),
            'days' => Value::int($config->get('gateway.logging.days'), 14),
            'level' => Value::string($config->get('gateway.logging.level'), 'debug'),
        ]);
    }

    /**
     * Resolve the PSR-3 logger the SDK writes to — the configured channel, or the
     * dedicated daily "hyprpay" channel.
     */
    private static function packageLogger(Container $app): LoggerInterface
    {
        $channel = $app->make(ConfigRepository::class)->get('gateway.logging.channel');
        $name = is_string($channel) && $channel !== '' ? $channel : 'hyprpay';

        return $app->make(LogManager::class)->channel($name);
    }

    /**
     * The configured activity-store driver ("database", "cache", or "null"); database by default.
     */
    private static function storeDriver(ConfigRepository $config): string
    {
        return Value::string($config->get('gateway.dashboard.store.driver'), 'database');
    }

    /**
     * Register the payment-event listeners and mount the dashboard and the hosted card fields
     * routes (each when enabled); in the console, also publish the package assets and register
     * the reconciliation commands.
     */
    public function boot(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        if (Value::bool($config->get('gateway.events.log'))) {
            $this->app->make(EventsDispatcher::class)->listen(PaymentEvent::class, LoggingPaymentEventListener::class);
        }

        if (Value::bool($config->get('gateway.dashboard.store.enabled'))) {
            $this->app->make(EventsDispatcher::class)->listen(PaymentEvent::class, RecordingPaymentEventListener::class);
        }

        $this->bootDashboard($config);
        $this->bootHostedFields($config);
        $this->bootActivityStore($config);

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../../config/gateway.php' => $this->app->configPath('gateway.php'),
        ], 'gateway-config');

        $this->publishes([
            __DIR__.'/../../resources/views' => $this->app->resourcePath('views/vendor/hyprpay'),
        ], 'gateway-dashboard-views');

        $this->publishes([
            __DIR__.'/../../database/migrations' => $this->app->databasePath('migrations'),
        ], 'gateway-migrations');

        $this->commands([InstallCommand::class, PruneCommand::class]);

        if (Value::bool($config->get('gateway.commands.reconcile', true))) {
            $this->commands([
                ReconcileCybersourceCommand::class,
                ReconcileFawryCommand::class,
                ReconcilePaymobCommand::class,
                ReconcilePaylinkCommand::class,
                ReconcilePaytabsCommand::class,
                ReconcilePayPalCommand::class,
                ReconcileMpgsCommand::class,
                ReconcileAuthorizeNetCommand::class,
                ReconcileAirwallexCommand::class,
                ReconcileTamaraCommand::class,
            ]);
        }
    }

    /**
     * Mount the monitoring dashboard when enabled: its views, its authorization gate, and its routes.
     */
    private function bootDashboard(ConfigRepository $config): void
    {
        if (! Value::bool($config->get('gateway.dashboard.enabled'))) {
            return;
        }

        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'hyprpay');
        $this->registerDashboardGate();
        $this->registerDashboardRoutes($config);
    }

    /**
     * Define the default "viewHyprpay" gate (local-only) unless the host has already defined one.
     */
    private function registerDashboardGate(): void
    {
        if (Gate::has('viewHyprpay')) {
            return;
        }

        Gate::define('viewHyprpay', fn (?Authenticatable $user = null): bool => $this->app->environment('local') === true);
    }

    /**
     * Register the dashboard routes under the configured path, gated by AuthorizeDashboard and the host middleware.
     */
    private function registerDashboardRoutes(ConfigRepository $config): void
    {
        Route::group([
            'prefix' => Value::string($config->get('gateway.dashboard.path'), 'hyprpay'),
            'as' => 'hyprpay.dashboard.',
            'middleware' => [AuthorizeDashboard::class, ...$this->dashboardMiddleware($config)],
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../../routes/dashboard.php');
        });
    }

    /**
     * Resolve the host-configured middleware stack for the dashboard, defaulting to the web group.
     *
     * @return list<string>
     */
    private function dashboardMiddleware(ConfigRepository $config): array
    {
        return $this->configuredMiddleware($config, 'gateway.dashboard.middleware', ['web']);
    }

    /**
     * Mount the hosted card fields routes when enabled.
     *
     * The host's middleware runs first (rate limiting, by default), then
     * AuthenticateHostedFieldsSession verifies the client token and origin and answers CORS.
     */
    private function bootHostedFields(ConfigRepository $config): void
    {
        if (! Value::bool($config->get('gateway.hosted_fields.routes.enabled'))) {
            return;
        }

        Route::group([
            'prefix' => Value::string($config->get('gateway.hosted_fields.routes.prefix'), 'hyprpay/hosted-fields'),
            'as' => 'hyprpay.hosted-fields.',
            'middleware' => [
                ...$this->configuredMiddleware($config, 'gateway.hosted_fields.routes.middleware', []),
                AuthenticateHostedFieldsSession::class,
            ],
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../../routes/hosted-fields.php');
        });
    }

    /**
     * Resolve a host-configured middleware list, falling back to the default when it is not a list.
     *
     * @param  list<string>  $default
     * @return list<string>
     */
    private function configuredMiddleware(ConfigRepository $config, string $key, array $default): array
    {
        $middleware = $config->get($key, $default);

        return is_array($middleware)
            ? array_values(array_map(static fn (mixed $item): string => Value::string($item), $middleware))
            : $default;
    }

    /**
     * Load the payment-store migrations when the durable database store is active.
     *
     * Only registers them when the store is enabled and using the database driver, so a host
     * that never turns the store on keeps a clean migration set. Publishing (for customisation)
     * and `hyprpay:install --migrate` remain available regardless.
     */
    private function bootActivityStore(ConfigRepository $config): void
    {
        if (! Value::bool($config->get('gateway.dashboard.store.enabled'))) {
            return;
        }

        if (self::storeDriver($config) !== 'database') {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }
}
