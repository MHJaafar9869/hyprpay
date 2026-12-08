<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Infrastructure\Http\LaravelHttpClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * A Laravel HTTP client whose transfer fails after the response headers arrived, the way cURL
 * reports a timeout while the body of an error response is still being read.
 */
function laravelClientStallingAfterHeaders(int $status, string $partialBody): LaravelHttpClient
{
    $factory = new Factory;
    $factory->fake(static fn (Request $request): mixed => Create::rejectionFor(new ResponseException(
        'cURL error 28: Operation timed out after 30000 milliseconds',
        $request->toPsrRequest(),
        new Psr7Response($status, ['Content-Type' => 'text/html'], $partialBody),
    )));

    return new LaravelHttpClient($factory, 1);
}

it('returns the response of an error whose body read failed instead of throwing', function (): void {
    $response = laravelClientStallingAfterHeaders(504, '<html>Gateway')
        ->send(new HttpRequest('POST', 'https://apitest.cybersource.com/pts/v2/payments', [], '{}'));

    expect($response->status)->toBe(504)
        ->and($response->body)->toBe('<html>Gateway');
})->skip(! guzzleEight(), 'Guzzle 7 raises a timeout while reading the body as a ConnectException, with no response to return.');
