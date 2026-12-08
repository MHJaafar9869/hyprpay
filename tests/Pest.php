<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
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
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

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

/**
 * Whether the installed Guzzle is version 8, which has its own exception for each transport failure.
 *
 * PHP 8.2 installs Guzzle 7, which has none of them and raises a ConnectException carrying cURL's
 * transfer info instead.
 */
function guzzleEight(): bool
{
    return class_exists(NetworkTimeoutException::class);
}

/**
 * A read timeout after the request was written, as the installed Guzzle raises it.
 *
 * Guzzle 8 raises a NetworkTimeoutException. Guzzle 7 raises a ConnectException whose cURL info has a
 * non-zero request_size, the record that the request was written. Either way the gateway may have
 * processed the call.
 */
function guzzleReadTimeout(string $url = 'https://gateway.test/charge'): TransferException
{
    $request = new Request('POST', $url);

    return guzzleEight()
        ? new NetworkTimeoutException('cURL error 28: Operation timed out', $request)
        : new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28, 'request_size' => 412]);
}

/**
 * A refused connection, as the installed Guzzle raises it: nothing was sent.
 *
 * Guzzle 8 raises a ConnectException only when no connection was made. Guzzle 7 raises one for
 * timeouts too, so the cURL info with a request_size of zero is what records that nothing was sent.
 */
function guzzleConnectionRefused(string $url = 'https://gateway.test/charge'): ConnectException
{
    $request = new Request('POST', $url);

    return guzzleEight()
        ? new ConnectException('cURL error 7: Failed to connect', $request)
        : new ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7, 'request_size' => 0]);
}

/**
 * A transfer that failed after the response headers arrived, as the installed Guzzle raises it.
 *
 * Guzzle 8 raises a ResponseException, here for a timeout while the body was read. Guzzle 7 raises
 * a timeout as a ConnectException with no response, but any other cURL error after the headers,
 * such as a connection reset while receiving, as a RequestException that carries the response.
 * Either way Laravel's client hands back the response it got.
 */
function guzzleFailedBodyRead(RequestInterface $request, ResponseInterface $response): RequestException
{
    return guzzleEight()
        ? new ResponseException('cURL error 28: Operation timed out after 30000 milliseconds', $request, $response)
        : new RequestException('cURL error 56: Recv failure: Connection reset by peer', $request, $response, null, ['errno' => 56]);
}
