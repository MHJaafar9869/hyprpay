<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Command\HostedFieldsSessionRequest;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\GatewayServiceProvider;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\Controllers\HostedFieldsController;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\Middleware\AuthenticateHostedFieldsSession;
use Hyprpay\Payments\Tests\Support\ArrayConfig;
use Hyprpay\Payments\Tests\Support\FailingLogger;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

afterEach(function (): void {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
    Container::setInstance();
});

/**
 * Boot the service provider into a bare container and return its router and container.
 *
 * Only boot() runs: it reads the configuration and mounts the routes, which is all these tests
 * need, while register() wants a full Laravel application (paths, log manager).
 *
 * @param  array<string, mixed>  $gatewayConfig  The `gateway` configuration array.
 * @return array{0: Router, 1: Container}
 */
function bootHostedFieldsRoutes(array $gatewayConfig): array
{
    $app = new class extends Container
    {
        /**
         * The provider skips its console-only work outside the console.
         */
        public function runningInConsole(): bool
        {
            return false;
        }
    };

    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);

    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    $app->instance(ConfigRepository::class, new ArrayConfig(['gateway' => $gatewayConfig]));

    (new GatewayServiceProvider($app))->boot();
    $router->getRoutes()->refreshNameLookups();

    return [$router, $app];
}

/**
 * Mount the hosted fields routes (no host middleware) over a checkout driven by the given client.
 *
 * @return array{0: Router, 1: HostedFieldsCheckout}
 */
function hostedFieldsRoutes(HttpClient $http): array
{
    [$router, $app] = bootHostedFieldsRoutes(['hosted_fields' => ['routes' => ['enabled' => true, 'middleware' => []]]]);

    $tokens = new HostedFieldsTokens('test-secret');
    $checkout = new HostedFieldsCheckout(
        new PaymentGatewayFactory($http, recordingResolver(testCredentials())),
        $tokens,
        new Repository(new ArrayStore),
    );

    $app->instance(HostedFieldsTokens::class, $tokens);
    $app->instance(HostedFieldsCheckout::class, $checkout);

    return [$router, $checkout];
}

/**
 * Start a session for ORDER-1 (250.00 USD) on https://shop.example.com, answering the capture context call.
 *
 * @param  bool  $requirePayerAuth  Whether the charge needs a 3-D Secure result.
 */
function startHostedFieldsSession(HostedFieldsCheckout $checkout, FakeHttpClient $http, bool $requirePayerAuth = true): string
{
    $http->queueBody(fakeJwt(['ctx' => [['data' => ['clientLibrary' => 'https://lib.test/microform.js']]]]));

    return $checkout->start(new HostedFieldsSessionRequest(
        reference: 'ORDER-1',
        money: Money::minor(25000, 'USD'),
        origin: 'https://shop.example.com',
        requirePayerAuth: $requirePayerAuth,
    ))->clientToken;
}

/**
 * Send a request through the router the way the HTTP kernel would.
 *
 * @param  array<string, mixed>  $body  JSON body.
 * @param  array<string, string>  $headers  Request headers.
 */
function callHostedFields(Router $router, string $method, string $path, array $body = [], array $headers = []): Response
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $request = Request::create('/hyprpay/hosted-fields'.$path, $method, server: $server, content: (string) json_encode($body));
    Container::getInstance()->instance('request', $request);
    Container::getInstance()->instance(Request::class, $request);

    return $router->dispatch($request);
}

/**
 * Decode a JSON response body.
 *
 * @return array<string, mixed>
 */
function hostedFieldsJson(Response $response): array
{
    return json_decode((string) $response->getContent(), true) ?? [];
}

/**
 * Sign the session behind a client token again with an expiry in the past: the same token, once it has expired.
 */
function expiredHostedFieldsToken(string $token): string
{
    $tokens = new HostedFieldsTokens('test-secret');
    $session = $tokens->verify($token, 'https://shop.example.com');

    return $tokens->issue(new HostedFieldsSession(
        id: $session->id,
        reference: $session->reference,
        money: $session->money,
        gateway: $session->gateway,
        origin: $session->origin,
        expiresAt: new DateTimeImmutable('-1 minute'),
        capture: $session->capture,
        requirePayerAuth: $session->requirePayerAuth,
        returnUrl: $session->returnUrl,
    ));
}

/**
 * Count the charge requests a client recorded.
 */
function hostedFieldsChargeCount(FakeHttpClient $http): int
{
    return count(array_filter(
        $http->recorded(),
        static fn (HttpRequest $request): bool => str_ends_with($request->url, '/pts/v2/payments'),
    ));
}

it('ships with the hosted fields routes switched off', function (): void {
    $config = (string) file_get_contents(__DIR__.'/../../config/gateway.php');

    expect($config)->toContain("'enabled' => (bool) env('GATEWAY_HOSTED_FIELDS_ROUTES', false)");
});

it('mounts no hosted fields routes unless they are enabled', function (array $gatewayConfig): void {
    [$router] = bootHostedFieldsRoutes($gatewayConfig);

    expect($router->getRoutes()->getByName('hyprpay.hosted-fields.pay'))->toBeNull()
        ->and($router->getRoutes()->count())->toBe(0);
})->with([
    'no hosted fields configuration' => [[]],
    'routes switched off' => [['hosted_fields' => ['routes' => ['enabled' => false, 'middleware' => []]]]],
]);

it('mounts the hosted fields routes under the configured prefix behind the host middleware and the session check', function (): void {
    [$router] = bootHostedFieldsRoutes(['hosted_fields' => ['routes' => [
        'enabled' => true,
        'prefix' => 'checkout/fields',
        'middleware' => ['throttle:30,1'],
    ]]]);

    $pay = $router->getRoutes()->getByName('hyprpay.hosted-fields.pay');

    expect($pay?->uri())->toBe('checkout/fields/pay')
        ->and($pay?->methods())->toBe(['POST'])
        ->and($pay?->middleware())->toBe(['throttle:30,1', AuthenticateHostedFieldsSession::class])
        ->and($router->getRoutes()->getByName('hyprpay.hosted-fields.context'))->not->toBeNull()
        ->and($router->getRoutes()->getByName('hyprpay.hosted-fields.payer-auth.setup'))->not->toBeNull()
        ->and($router->getRoutes()->getByName('hyprpay.hosted-fields.payer-auth.enroll'))->not->toBeNull()
        ->and($router->getRoutes()->getByName('hyprpay.hosted-fields.payer-auth.validate'))->not->toBeNull();
});

it('answers a CORS preflight for the bound origin only', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    startHostedFieldsSession($checkout, $http);

    $allowed = callHostedFields($router, 'OPTIONS', '/pay', headers: ['Origin' => 'https://shop.example.com', 'Access-Control-Request-Method' => 'POST']);
    $refused = callHostedFields($router, 'OPTIONS', '/pay', headers: ['Origin' => 'https://evil.example.com', 'Access-Control-Request-Method' => 'POST']);

    expect($allowed->getStatusCode())->toBe(204)
        ->and($allowed->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and($allowed->headers->get('Access-Control-Allow-Methods'))->toBe('POST')
        ->and($allowed->headers->get('Access-Control-Allow-Headers'))->toContain('Authorization')
        ->and($allowed->headers->has('Access-Control-Allow-Credentials'))->toBeFalse()
        ->and($refused->getStatusCode())->toBe(403)
        ->and($refused->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('lets only the bound origin call with the client token, and read the answer', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http);
    $http->queueBody(fakeJwt(['ctx' => [['data' => ['clientLibrary' => 'https://lib.test/microform.js']]]]));

    $allowed = callHostedFields($router, 'POST', '/context', headers: ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);
    $refused = callHostedFields($router, 'POST', '/context', headers: ['Origin' => 'https://evil.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($allowed->getStatusCode())->toBe(200)
        ->and($allowed->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and($allowed->headers->get('Vary'))->toContain('Origin')
        ->and(hostedFieldsJson($allowed)['data']['client_library'])->toBe('https://lib.test/microform.js')
        ->and($refused->getStatusCode())->toBe(403)
        ->and(hostedFieldsJson($refused)['code'])->toBe('origin_not_allowed')
        ->and($refused->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('refuses a call without a valid client token, readably for the bound origin', function (?string $authorization): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    startHostedFieldsSession($checkout, $http);

    $response = callHostedFields($router, 'POST', '/pay', ['transient_token' => 'card'], array_filter([
        'Origin' => 'https://shop.example.com',
        'Authorization' => $authorization,
    ]));

    expect($response->getStatusCode())->toBe(401)
        ->and(hostedFieldsJson($response)['code'])->toBe('session_invalid')
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and(hostedFieldsChargeCount($http))->toBe(0);
})->with([
    'no header' => null,
    'a forged token' => 'Bearer not.a.token',
]);

it('takes the amount and reference from the token and the 3-D Secure proof from the server, never the body', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http);
    $headers = ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"];
    $card = fakeJwt(['jti' => 'card-1']);
    $http->queueJson(['status' => 'AUTHENTICATION_SUCCESSFUL', 'consumerAuthenticationInformation' => ['authenticationTransactionId' => 'auth-1', 'cavv' => 'SERVER-CAVV', 'eciRaw' => '05', 'ecommerceIndicator' => 'vbv']])
        ->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $enrolled = callHostedFields($router, 'POST', '/payer-auth/enroll', ['transient_token' => $card, 'device' => ['screen_width' => 1280]], $headers);
    $paid = callHostedFields($router, 'POST', '/pay', [
        'transient_token' => $card,
        'amount' => 1,
        'currency' => 'EGP',
        'reference' => 'ORDER-EVIL',
        'cavv' => 'BROWSER-CAVV',
        'eci' => '05',
        'pares_status' => 'Y',
        'consumer_authentication' => ['cavv' => 'BROWSER-CAVV', 'eciRaw' => '05'],
    ], $headers);

    $charge = json_decode((string) $http->lastRequest()?->body, true);

    expect(hostedFieldsJson($enrolled)['data'])->toMatchArray(['authenticated' => true, 'challenge_required' => false])
        ->and(hostedFieldsJson($enrolled)['data'])->not->toHaveKey('cavv')
        ->and($paid->getStatusCode())->toBe(200)
        ->and(hostedFieldsJson($paid))->toMatchArray(['success' => true])
        ->and(hostedFieldsJson($paid)['data'])->toMatchArray(['status' => 'authorized', 'pending' => false, 'reference' => 'ORDER-1', 'transaction_id' => 'txn-1'])
        ->and($charge['orderInformation']['amountDetails'])->toBe(['totalAmount' => '250.00', 'currency' => 'USD'])
        ->and($charge['clientReferenceInformation']['code'])->toBe('ORDER-1')
        ->and($charge['consumerAuthenticationInformation']['cavv'])->toBe('SERVER-CAVV');
});

it('ignores 3-D Secure fields posted by the browser when the server holds no result', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http);

    $response = callHostedFields($router, 'POST', '/pay', [
        'transient_token' => fakeJwt(['jti' => 'card-1']),
        'cavv' => 'BROWSER-CAVV',
        'eci' => '05',
        'consumer_authentication' => ['cavv' => 'BROWSER-CAVV', 'eciRaw' => '05', 'paresStatus' => 'Y'],
    ], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(409)
        ->and(hostedFieldsJson($response)['code'])->toBe('payer_auth_required')
        ->and(hostedFieldsChargeCount($http))->toBe(0);
});

it('answers a charge whose outcome was lost as pending, and a retry with the same answer', function (): void {
    $answers = new FakeHttpClient;
    $http = new class($answers) implements HttpClient
    {
        public function __construct(private readonly FakeHttpClient $answers) {}

        /**
         * Answer from the queue, except that the charge never comes back.
         */
        public function send(HttpRequest $request): HttpResponse
        {
            if (str_ends_with($request->url, '/pts/v2/payments')) {
                throw new RuntimeException('Operation timed out');
            }

            return $this->answers->send($request);
        }
    };
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $answers, requirePayerAuth: false);
    $headers = ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"];

    $first = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], $headers);
    $retry = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], $headers);

    expect($first->getStatusCode())->toBe(202)
        ->and(hostedFieldsJson($first))->toMatchArray(['success' => false, 'code' => 'payment_pending'])
        ->and(hostedFieldsJson($first)['data']['pending'])->toBeTrue()
        ->and(hostedFieldsJson($first)['data']['message'])->not->toContain('timed out')
        ->and($retry->getStatusCode())->toBe(202)
        ->and(hostedFieldsJson($retry)['code'])->toBe('payment_pending');
});

it('answers a charge the gateway gave no outcome for with 202 payment_pending, never as declined or failed', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $headers = ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"];
    $http->queueBody('', 504);

    $first = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], $headers);
    $retry = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], $headers);

    expect($first->getStatusCode())->toBe(202)
        ->and(hostedFieldsJson($first))->toMatchArray(['success' => false, 'code' => 'payment_pending'])
        ->and(hostedFieldsJson($first)['data'])->toMatchArray(['status' => 'pending', 'pending' => true, 'reason_code' => null])
        ->and((string) $first->getContent())->not->toContain('CyberSource')
        ->and($retry->getStatusCode())->toBe(202)
        ->and(hostedFieldsJson($retry)['code'])->toBe('payment_pending')
        ->and(hostedFieldsChargeCount($http))->toBe(1);
});

it('answers a charge refused for the merchant credentials as failed, with no reason code or gateway text', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['status' => 'FORBIDDEN', 'reason' => 'NOT_AUTHORIZED', 'message' => 'The merchant is not enabled for this operation'], 403);

    $response = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(402)
        ->and(hostedFieldsJson($response))->toMatchArray(['success' => false, 'code' => 'payment_failed'])
        ->and(hostedFieldsJson($response)['data'])->toMatchArray(['status' => 'failed', 'pending' => false, 'reason_code' => null, 'message' => 'The payment did not go through.'])
        ->and((string) $response->getContent())->not->toContain('NOT_AUTHORIZED')
        ->and((string) $response->getContent())->not->toContain('merchant');
});

it('answers a declined charge with 402 and its reason', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['id' => 'txn-9', 'status' => 'DECLINED', 'errorInformation' => ['reason' => 'INSUFFICIENT_FUND', 'message' => 'Decline - Insufficient funds in the account.']], 201);

    $response = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(402)
        ->and(hostedFieldsJson($response))->toMatchArray(['success' => false, 'code' => 'payment_declined'])
        ->and(hostedFieldsJson($response)['data'])->toMatchArray(['status' => 'declined', 'reason_code' => 'INSUFFICIENT_FUND']);
});

it('reads the transient token from the JSON body only, never the query string', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);

    $response = callHostedFields($router, 'POST', '/pay?transient_token='.fakeJwt(['jti' => 'card-1']), [], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(422)
        ->and(hostedFieldsJson($response)['code'])->toBe('invalid_request')
        ->and(hostedFieldsJson($response)['message'])->toContain('transient_token')
        ->and(hostedFieldsChargeCount($http))->toBe(0);
});

it('answers a step whose gateway call fails with gateway_error, and no exception text', function (): void {
    $answers = new FakeHttpClient;
    $http = new class($answers) implements HttpClient
    {
        public function __construct(private readonly FakeHttpClient $answers) {}

        /**
         * Answer from the queue, except that the enrollment call cannot connect.
         */
        public function send(HttpRequest $request): HttpResponse
        {
            if (str_contains($request->url, '/risk/v1/authentications')) {
                throw new ConnectionException("cURL error 28: Operation timed out for {$request->url}");
            }

            return $this->answers->send($request);
        }
    };
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $answers);

    $response = callHostedFields($router, 'POST', '/payer-auth/enroll', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(502)
        ->and(hostedFieldsJson($response))->toBe(['success' => false, 'code' => 'gateway_error', 'message' => HostedFieldsError::GatewayError->message()])
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com');
});

it('answers a charge the gateway refused without passing on the gateway text', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD', 'message' => 'Declined - The request is missing one or more fields'], 400);

    $response = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(402)
        ->and(hostedFieldsJson($response))->toMatchArray(['success' => false, 'code' => 'payment_failed'])
        ->and(hostedFieldsJson($response)['data']['message'])->toBe('The payment did not go through.')
        ->and((string) $response->getContent())->not->toContain('Declined');
});

it('lets the page of an expired session read session_expired, even with no live session left for its origin', function (): void {
    $http = new FakeHttpClient;
    [$router] = hostedFieldsRoutes($http);
    $token = (new HostedFieldsTokens('test-secret'))->issue(hostedFieldsSession(['expiresAt' => new DateTimeImmutable('-1 minute')]));

    $own = callHostedFields($router, 'POST', '/context', headers: ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);
    $other = callHostedFields($router, 'POST', '/context', headers: ['Origin' => 'https://evil.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($own->getStatusCode())->toBe(401)
        ->and(hostedFieldsJson($own)['code'])->toBe('session_expired')
        ->and($own->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and($other->getStatusCode())->toBe(401)
        ->and($other->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($http->requestCount())->toBe(0);
});

it('replays a charge made in time to a pay call with the expired token, and refuses every other step', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $card = fakeJwt(['jti' => 'card-1']);

    callHostedFields($router, 'POST', '/pay', ['transient_token' => $card], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);
    $expired = ['Origin' => 'https://shop.example.com', 'Authorization' => 'Bearer '.expiredHostedFieldsToken($token)];
    $replay = callHostedFields($router, 'POST', '/pay', ['transient_token' => $card], $expired);
    $enroll = callHostedFields($router, 'POST', '/payer-auth/enroll', headers: $expired);

    expect($replay->getStatusCode())->toBe(200)
        ->and(hostedFieldsJson($replay)['data'])->toMatchArray(['status' => 'authorized', 'transaction_id' => 'txn-1'])
        ->and($replay->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and($enroll->getStatusCode())->toBe(401)
        ->and(hostedFieldsJson($enroll)['code'])->toBe('session_expired')
        ->and(hostedFieldsChargeCount($http))->toBe(1);
});

it("answers the preflight of an expired session's page, so the browser can reach the replay of its outcome", function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);
    $http->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $card = fakeJwt(['jti' => 'card-1']);
    $preflight = ['Origin' => 'https://shop.example.com', 'Access-Control-Request-Method' => 'POST'];

    callHostedFields($router, 'POST', '/pay', ['transient_token' => $card], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    try {
        Carbon::setTestNow(Carbon::now()->addSeconds(1800 + 60));
        $afterExpiry = callHostedFields($router, 'OPTIONS', '/pay', headers: $preflight);
        $replay = callHostedFields($router, 'POST', '/pay', ['transient_token' => $card], ['Origin' => 'https://shop.example.com', 'Authorization' => 'Bearer '.expiredHostedFieldsToken($token)]);
        Carbon::setTestNow(Carbon::now()->addSeconds(86400));
        $afterADay = callHostedFields($router, 'OPTIONS', '/pay', headers: $preflight);
    } finally {
        Carbon::setTestNow();
    }

    expect($afterExpiry->getStatusCode())->toBe(204)
        ->and($afterExpiry->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com')
        ->and($replay->getStatusCode())->toBe(200)
        ->and(hostedFieldsJson($replay)['data'])->toMatchArray(['status' => 'authorized', 'transaction_id' => 'txn-1'])
        ->and($afterADay->getStatusCode())->toBe(403)
        ->and(hostedFieldsChargeCount($http))->toBe(1);
});

it('refuses a pay call with an expired token when the session was never charged', function (): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http, requirePayerAuth: false);

    $response = callHostedFields($router, 'POST', '/pay', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => 'Bearer '.expiredHostedFieldsToken($token)]);

    expect($response->getStatusCode())->toBe(401)
        ->and(hostedFieldsJson($response)['code'])->toBe('session_expired')
        ->and(hostedFieldsChargeCount($http))->toBe(0);
});

it('refuses a malformed body with invalid_request and names the field', function (array $body, string $field): void {
    $http = new FakeHttpClient;
    [$router, $checkout] = hostedFieldsRoutes($http);
    $token = startHostedFieldsSession($checkout, $http);

    $response = callHostedFields($router, 'POST', '/payer-auth/enroll', $body, ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(422)
        ->and(hostedFieldsJson($response)['code'])->toBe('invalid_request')
        ->and(hostedFieldsJson($response)['message'])->toContain($field);
})->with([
    'no transient token' => [[], 'transient_token'],
    'a non-string transient token' => [['transient_token' => ['x']], 'transient_token'],
    'a non-object bill_to' => [['transient_token' => 'card', 'bill_to' => 'Main St'], 'bill_to'],
    'a non-integer screen width' => [['transient_token' => 'card', 'device' => ['screen_width' => '1280']], 'device.screen_width'],
]);

it('still answers gateway_error with its CORS header when the logger throws', function (): void {
    $answers = new FakeHttpClient;
    $http = new class($answers) implements HttpClient
    {
        public function __construct(private readonly FakeHttpClient $answers) {}

        /**
         * Answer from the queue, except that the enrollment call cannot connect.
         */
        public function send(HttpRequest $request): HttpResponse
        {
            if (str_contains($request->url, '/risk/v1/authentications')) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return $this->answers->send($request);
        }
    };
    [$router, $checkout] = hostedFieldsRoutes($http);
    Container::getInstance()->instance(HostedFieldsController::class, new HostedFieldsController($checkout, new FailingLogger));
    $token = startHostedFieldsSession($checkout, $answers);

    $response = callHostedFields($router, 'POST', '/payer-auth/enroll', ['transient_token' => fakeJwt(['jti' => 'card-1'])], ['Origin' => 'https://shop.example.com', 'Authorization' => "Bearer {$token}"]);

    expect($response->getStatusCode())->toBe(502)
        ->and(hostedFieldsJson($response)['code'])->toBe('gateway_error')
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://shop.example.com');
});
