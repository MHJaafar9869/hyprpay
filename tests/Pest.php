<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Contract\CredentialResolver;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Contract\RecordsPaymentActivity;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Events\LaravelEventDispatcher;
use Hyprpay\Payments\Infrastructure\Events\RecordingPaymentEventListener;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;

/**
 * A recording CredentialResolver that returns fixed credentials and notes when it ran.
 */
function recordingResolver(GatewayCredentials $credentials): CredentialResolver
{
    return new class($credentials) implements CredentialResolver
    {
        public bool $called = false;

        public function __construct(private readonly GatewayCredentials $credentials) {}

        public function resolve(GatewayName $gateway): GatewayCredentials
        {
            $this->called = true;

            return $this->credentials;
        }
    };
}

/**
 * @param  array<string, mixed>  $overrides
 */
function testCredentials(array $overrides = []): GatewayCredentials
{
    return new GatewayCredentials(
        host: $overrides['host'] ?? 'apitest.cybersource.com',
        merchantId: $overrides['merchantId'] ?? 'test_merchant',
        apiKeyId: $overrides['apiKeyId'] ?? 'test_key',
        sharedSecret: $overrides['sharedSecret'] ?? base64_encode('test_secret'),
        testMode: true,
        webhookSecret: $overrides['webhookSecret'] ?? base64_encode('webhook_secret'),
        extra: $overrides['extra'] ?? [],
    );
}

/**
 * Build an unsigned-payload JWT (header.payload.signature) for token-parsing tests.
 *
 * @param  array<string, mixed>  $claims
 */
function fakeJwt(array $claims): string
{
    $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

    return $encode('{"alg":"none"}').'.'.$encode((string) json_encode($claims)).'.signature';
}

/**
 * Load the shared PayLink golden-signature fixtures (cross-SDK parity vectors).
 *
 * @return array{hashToken: string, cases: array<int, array<string, mixed>>}
 */
function goldenFixtures(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/golden-signatures.json'), true);
}

/**
 * A per-process RSA test signing key (PEM) used to sign fixture result JWTs.
 */
function testResultJwtPrivateKey(): string
{
    static $pem = null;

    if ($pem === null) {
        openssl_pkey_export(
            openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]),
            $pem,
        );
    }

    return (string) $pem;
}

/**
 * Derive the public JWK for a signing key, shaped like CyberSource's capture-context flx.jwk.
 *
 * @param  string|null  $privateKeyPem  Signing key to derive from; defaults to the committed test key.
 * @return array<string, string>
 */
function testResultJwtPublicJwk(string $kid = 'test-kid', ?string $privateKeyPem = null): array
{
    $key = openssl_pkey_get_private($privateKeyPem ?? testResultJwtPrivateKey());
    $details = openssl_pkey_get_details($key);
    $b64url = static fn (string $binary): string => rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');

    return [
        'kty' => 'RSA',
        'use' => 'sig',
        'alg' => 'RS256',
        'kid' => $kid,
        'n' => $b64url((string) $details['rsa']['n']),
        'e' => $b64url((string) $details['rsa']['e']),
    ];
}

/**
 * Sign a set of claims into an RS256 result JWT with the given (or default test) key.
 *
 * @param  array<string, mixed>  $claims
 */
function signedResultJwt(array $claims, string $kid = 'test-kid', ?string $privateKeyPem = null): string
{
    return JWT::encode($claims, $privateKeyPem ?? testResultJwtPrivateKey(), 'RS256', $kid);
}

/**
 * Build a hosted card fields session for a 250.00 USD order on https://shop.example.com.
 *
 * @param  array<string, mixed>  $overrides  Constructor arguments to replace, by name.
 */
function hostedFieldsSession(array $overrides = []): HostedFieldsSession
{
    return new HostedFieldsSession(...[
        'id' => 'session-1',
        'reference' => 'ORDER-1',
        'money' => Money::minor(25000, 'USD'),
        'gateway' => GatewayName::CybersourceUnifiedCheckout,
        'origin' => 'https://shop.example.com',
        'expiresAt' => new DateTimeImmutable('+15 minutes'),
        'capture' => true,
        'requirePayerAuth' => true,
        'returnUrl' => 'https://shop.example.com/3ds/return',
        ...$overrides,
    ]);
}

/**
 * A hosted fields checkout whose events go to the package's dashboard recorder, then to a listener that always throws.
 *
 * The events run through Laravel's own dispatcher, as in an application. The recorder runs
 * first and the failing listener after it, so each charge event the checkout dispatches again
 * reaches the recorder again.
 *
 * @param  RecordsPaymentActivity  $activity  The store the recorder writes to.
 * @param  HttpClient  $http  The client answering the gateway calls.
 */
function hostedFieldsCheckoutRecordingTo(RecordsPaymentActivity $activity, HttpClient $http): HostedFieldsCheckout
{
    $laravel = new Dispatcher;
    $laravel->listen(PaymentEvent::class, (new RecordingPaymentEventListener($activity))->handle(...));
    $laravel->listen(PaymentEvent::class, static function (PaymentEvent $event): void {
        throw new RuntimeException('Listener down');
    });
    $events = new LaravelEventDispatcher($laravel);

    return new HostedFieldsCheckout(
        new PaymentGatewayFactory($http, recordingResolver(testCredentials()), $events),
        new HostedFieldsTokens('test-secret'),
        new Repository(new ArrayStore),
        $events,
    );
}

/**
 * Run a call and return the hosted fields refusal it raised, or null when it raised none.
 */
function hostedFieldsError(Closure $call): ?HostedFieldsError
{
    try {
        $call();
    } catch (HostedFieldsException $hostedFieldsException) {
        return $hostedFieldsException->error;
    }

    return null;
}

/**
 * Build a capture-context JWT embedding the given verification JWK at flx.jwk.
 *
 * @param  array<string, string>|null  $jwk  The public JWK to embed; defaults to the test key's JWK.
 */
function captureContextWithJwk(?array $jwk = null): string
{
    return fakeJwt(['flx' => ['jwk' => $jwk ?? testResultJwtPublicJwk()]]);
}
