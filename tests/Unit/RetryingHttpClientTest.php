<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Inner HttpClient double that throws a given exception for the first N calls,
 * then returns a fixed response. Used to exercise the retry-on-exception path.
 */
final class ThrowingHttpClient implements HttpClient
{
    private int $calls = 0;

    /**
     * @param  Throwable  $exception  The exception thrown on the first $failures calls.
     * @param  int  $failures  How many leading calls should throw before succeeding.
     * @param  HttpResponse  $response  The response returned once the throwing calls are exhausted.
     */
    public function __construct(
        private readonly Throwable $exception,
        private readonly int $failures,
        private readonly HttpResponse $response,
    ) {}

    public function send(HttpRequest $request): HttpResponse
    {
        $this->calls++;

        if ($this->calls <= $this->failures) {
            throw $this->exception;
        }

        return $this->response;
    }

    public function calls(): int
    {
        return $this->calls;
    }
}

/**
 * Marker exception configured as retryable in the exception-retry tests.
 */
final class RetryableTransportException extends RuntimeException {}

/**
 * Build a RetryingHttpClient around $inner with a no-op sleeper so tests never wait.
 *
 * @param  array<int, class-string<Throwable>>  $retryableExceptions
 */
function retrying(
    HttpClient $inner,
    int $maxAttempts = 3,
    int $baseDelayMs = 200,
    array $retryableExceptions = [],
    ?Closure $sleeper = null,
): RetryingHttpClient {
    return new RetryingHttpClient(
        $inner,
        $maxAttempts,
        $baseDelayMs,
        retryableExceptions: $retryableExceptions,
        sleeper: $sleeper ?? static fn (int $microseconds): null => null,
    );
}

function retryRequest(): HttpRequest
{
    return new HttpRequest('POST', 'https://gateway.test/charge');
}

it('retries a retryable status then succeeds', function (): void {
    $fake = (new FakeHttpClient)
        ->queue(new HttpResponse(503, '{}'))
        ->queue(new HttpResponse(200, '{"ok":true}'));

    $response = retrying($fake, maxAttempts: 3)->send(retryRequest());

    expect($response->status)->toBe(200)
        ->and($fake->requestCount())->toBe(2);
});

it('returns the last response after exhausting all attempts on a retryable status', function (): void {
    $fake = (new FakeHttpClient)
        ->queue(new HttpResponse(500, '{}'))
        ->queue(new HttpResponse(500, '{}'))
        ->queue(new HttpResponse(500, '{}'));

    $response = retrying($fake, maxAttempts: 3)->send(retryRequest());

    expect($response->status)->toBe(500)
        ->and($fake->requestCount())->toBe(3);
});

it('does not retry a non-retryable status', function (): void {
    $fake = (new FakeHttpClient)->queue(new HttpResponse(400, '{}'));

    $response = retrying($fake, maxAttempts: 3)->send(retryRequest());

    expect($response->status)->toBe(400)
        ->and($fake->requestCount())->toBe(1);
});

it('retries a retryable exception then succeeds', function (): void {
    $inner = new ThrowingHttpClient(
        new RetryableTransportException('connection reset'),
        failures: 1,
        response: new HttpResponse(200, '{"ok":true}'),
    );

    $client = retrying($inner, maxAttempts: 3, retryableExceptions: [RetryableTransportException::class]);

    $response = $client->send(retryRequest());

    expect($response->status)->toBe(200)
        ->and($inner->calls())->toBe(2);
});

it('re-throws a non-retryable exception immediately', function (): void {
    $inner = new ThrowingHttpClient(
        new LogicException('not retryable'),
        failures: 1,
        response: new HttpResponse(200, '{}'),
    );

    $client = retrying($inner, maxAttempts: 3, retryableExceptions: [RetryableTransportException::class]);

    expect(fn (): HttpResponse => $client->send(retryRequest()))
        ->toThrow(LogicException::class, 'not retryable');

    expect($inner->calls())->toBe(1);
});

it('sleeps for an exponential backoff schedule between retries', function (): void {
    $delays = [];
    $recorder = static function (int $microseconds) use (&$delays): void {
        $delays[] = $microseconds;
    };

    $fake = (new FakeHttpClient)
        ->queue(new HttpResponse(503, '{}'))
        ->queue(new HttpResponse(503, '{}'))
        ->queue(new HttpResponse(200, '{}'));

    retrying($fake, maxAttempts: 3, baseDelayMs: 200, sleeper: $recorder)->send(retryRequest());

    expect($delays)->toBe([200000, 400000]);
});

/**
 * A POST that carries no idempotency key, which the driver marks as not replayable.
 */
function unreplayableRequest(): HttpRequest
{
    return new HttpRequest('POST', 'https://gateway.test/charge', replayable: false);
}

it('never resends a request that is not replayable after a retryable status', function (): void {
    $fake = (new FakeHttpClient)
        ->queue(new HttpResponse(503, '{}'))
        ->queue(new HttpResponse(200, '{}'));

    $response = retrying($fake, maxAttempts: 3)->send(unreplayableRequest());

    expect($response->status)->toBe(503)
        ->and($fake->requestCount())->toBe(1);
});

it('never resends a request that is not replayable after a failure that may have been sent', function (): void {
    $inner = new ThrowingHttpClient(
        new RetryableTransportException('operation timed out'),
        failures: 1,
        response: new HttpResponse(200, '{}'),
    );

    $client = retrying($inner, maxAttempts: 3, retryableExceptions: [RetryableTransportException::class]);

    expect(fn (): HttpResponse => $client->send(unreplayableRequest()))
        ->toThrow(RetryableTransportException::class);

    expect($inner->calls())->toBe(1);
});

it('resends a request that is not replayable when the connection never opened', function (): void {
    $refused = new ConnectionException(
        'cURL error 7: Failed to connect',
        0,
        new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'https://gateway.test/charge')),
    );
    $inner = new ThrowingHttpClient($refused, failures: 1, response: new HttpResponse(200, '{"ok":true}'));

    $response = retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(unreplayableRequest());

    expect($response->status)->toBe(200)
        ->and($inner->calls())->toBe(2);
});

/**
 * An inner client that ends each attempt with the next outcome in turn: a response is returned and
 * a throwable is thrown. It also counts the attempts.
 *
 * @param  list<HttpResponse|Throwable>  $outcomes
 */
function sequencedOutcomes(array $outcomes): HttpClient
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

/**
 * A read timeout after the request was written, as Laravel's client throws it: it may have been processed.
 */
function timedOutAfterSending(): ConnectionException
{
    return new ConnectionException('cURL error 28: Operation timed out', 0, new NetworkTimeoutException('cURL error 28: Operation timed out', new Request('POST', 'https://gateway.test/charge')));
}

/**
 * A refused connection, as Laravel's client throws it: nothing was sent.
 */
function refusedConnection(): ConnectionException
{
    return new ConnectionException('cURL error 7: Failed to connect', 0, new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'https://gateway.test/charge')));
}

it('reports an earlier attempt that may have been processed when the retries are refused', function (): void {
    $inner = sequencedOutcomes([timedOutAfterSending(), refusedConnection(), refusedConnection()]);

    expect(fn (): HttpResponse => retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(retryRequest()))
        ->toThrow(ConnectionException::class, 'cURL error 28: Operation timed out');

    expect($inner->attempts)->toBe(3);
});

it('reports an earlier 504 over later 503s and refused connections', function (array $later): void {
    $inner = sequencedOutcomes([new HttpResponse(504, ''), ...$later]);

    $response = retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(retryRequest());

    expect($response->status)->toBe(504)
        ->and($inner->attempts)->toBe(3);
})->with([
    'two 503s' => [[new HttpResponse(503, ''), new HttpResponse(503, '')]],
    'two refusals' => [[refusedConnection(), refusedConnection()]],
]);

it('reports a 502 that came after a 503 over the 503 that followed it', function (): void {
    $inner = sequencedOutcomes([new HttpResponse(503, ''), new HttpResponse(502, ''), new HttpResponse(503, '')]);

    expect(retrying($inner, maxAttempts: 3)->send(retryRequest())->status)->toBe(502);
});

it('still reports the last failure when no attempt may have been processed', function (): void {
    $inner = sequencedOutcomes([new HttpResponse(503, ''), refusedConnection(), refusedConnection()]);

    expect(fn (): HttpResponse => retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(retryRequest()))
        ->toThrow(ConnectionException::class, 'cURL error 7: Failed to connect');
});

it('returns a later answer once the gateway gives one', function (): void {
    $inner = sequencedOutcomes([timedOutAfterSending(), new HttpResponse(201, '{"id":"pay_1"}')]);

    expect(retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(retryRequest())->status)->toBe(201);
});

/**
 * CyberSource's answer to a request it has already seen under the same idempotency key.
 */
function duplicateRequestAnswer(): HttpResponse
{
    return new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"DUPLICATE_REQUEST","message":"Duplicate request"}');
}

it('reports an earlier answer that may have been processed when a retry is answered as a duplicate', function (int $earlier, HttpResponse $duplicate): void {
    $inner = sequencedOutcomes([new HttpResponse($earlier, '<html>'), $duplicate]);

    $response = retrying($inner, maxAttempts: 3)->send(retryRequest());

    expect($response->status)->toBe($earlier)
        ->and($inner->attempts)->toBe(2);
})->with([
    'a 504 then a 409' => [504, new HttpResponse(409, '{}')],
    'a 500 then a duplicate request' => [500, duplicateRequestAnswer()],
]);

it('reports an earlier failure that may have been processed when a retry is answered as a duplicate', function (HttpResponse $duplicate): void {
    $inner = sequencedOutcomes([timedOutAfterSending(), $duplicate]);

    expect(fn (): HttpResponse => retrying($inner, maxAttempts: 3, retryableExceptions: [ConnectionException::class])->send(retryRequest()))
        ->toThrow(ConnectionException::class, 'cURL error 28: Operation timed out');

    expect($inner->attempts)->toBe(2);
})->with([
    'a 409' => [new HttpResponse(409, '{}')],
    'a duplicate request' => [duplicateRequestAnswer()],
]);

it('returns a duplicate answer to the first attempt as is', function (HttpResponse $duplicate): void {
    $inner = sequencedOutcomes([$duplicate]);

    expect(retrying($inner, maxAttempts: 3)->send(retryRequest())->status)->toBe($duplicate->status)
        ->and($inner->attempts)->toBe(1);
})->with([
    'a 409' => [new HttpResponse(409, '{}')],
    'a duplicate request' => [duplicateRequestAnswer()],
]);

it('returns any other 4xx after an earlier attempt that may have been processed as is', function (HttpResponse $refusal): void {
    $inner = sequencedOutcomes([new HttpResponse(504, ''), $refusal]);

    expect(retrying($inner, maxAttempts: 3)->send(retryRequest())->status)->toBe($refusal->status);
})->with([
    'a 400 for a missing field' => [new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"MISSING_FIELD"}')],
    'a 422' => [new HttpResponse(422, '{}')],
]);

/**
 * Whether running the call decoded a body that is not JSON, read from json_last_error().
 *
 * json_last_error() reports the last json_decode() call. A valid decode first resets it, so only a
 * decode the call itself made can leave it set.
 *
 * @param  Closure(): mixed  $call
 */
function decodedInvalidJsonDuring(Closure $call): bool
{
    json_decode('{}');
    $call();

    return json_last_error() !== JSON_ERROR_NONE;
}

it('decodes the body of an answer it returns as is only when it is a 400', function (int $status, bool $decoded): void {
    $client = retrying((new FakeHttpClient)->queueBody('<html>not json</html>', $status), maxAttempts: 3);

    expect(decodedInvalidJsonDuring(static fn (): HttpResponse => $client->send(retryRequest())))->toBe($decoded);
})->with([
    'a 200' => [200, false],
    'a 201' => [201, false],
    'a 404' => [404, false],
    'a 409' => [409, false],
    'a 400, which may name a duplicate request' => [400, true],
]);
