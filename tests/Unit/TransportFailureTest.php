<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Hyprpay\Payments\Infrastructure\Http\TransportFailure;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

/**
 * A Guzzle 7 style transfer failure: it carries cURL's transfer info as its handler context.
 *
 * It extends RequestException because that constructor takes the message and the request in both
 * Guzzle 7 and Guzzle 8, where TransferException's constructor differs between the two.
 */
final class CurlInfoTransferException extends RequestException
{
    /**
     * @param  array<string, mixed>  $context  cURL transfer info, as Guzzle 7 attaches it.
     */
    public function __construct(private readonly array $context)
    {
        parent::__construct('cURL error 28: Operation timed out', new Request('POST', 'https://gateway.test/charge'));
    }

    /**
     * @return array<string, mixed>
     */
    public function getHandlerContext(): array
    {
        return $this->context;
    }
}

/**
 * A network failure thrown by a PSR-18 client that is not Guzzle.
 */
final class Psr18NetworkFailure extends RuntimeException implements NetworkExceptionInterface
{
    public function getRequest(): RequestInterface
    {
        return new Request('POST', 'https://gateway.test/charge');
    }
}

/**
 * Wrap a Guzzle failure the way Laravel's HTTP client does when no response came back.
 */
function wrappedTransportFailure(Throwable $guzzle): ConnectionException
{
    return new ConnectionException($guzzle->getMessage(), 0, $guzzle);
}

/**
 * A Guzzle request to attach to a fabricated transport failure.
 */
function transportRequest(): Request
{
    return new Request('POST', 'https://gateway.test/charge');
}

it('reads a refused connection and a connect timeout as never sent', function (): void {
    expect(TransportFailure::neverSent(wrappedTransportFailure(new ConnectException('refused', transportRequest()))))->toBeTrue()
        ->and(TransportFailure::neverSent(wrappedTransportFailure(new ConnectTimeoutException('connect timeout', transportRequest()))))->toBeTrue();
})->skip(! guzzleEight(), 'The exception for each transport failure is new in Guzzle 8.');

it('reads a read timeout and a reset after sending as possibly sent', function (): void {
    expect(TransportFailure::neverSent(wrappedTransportFailure(new NetworkTimeoutException('timed out', transportRequest()))))->toBeFalse()
        ->and(TransportFailure::neverSent(wrappedTransportFailure(new NetworkException('reset', transportRequest()))))->toBeFalse();
})->skip(! guzzleEight(), 'The exception for each transport failure is new in Guzzle 8.');

it('reads a refused connection as never sent and a read timeout as possibly sent, as the installed Guzzle raises them', function (): void {
    expect(TransportFailure::neverSent(wrappedTransportFailure(guzzleConnectionRefused())))->toBeTrue()
        ->and(TransportFailure::neverSent(wrappedTransportFailure(guzzleReadTimeout())))->toBeFalse();
});

it('reads the request size from cURL info when the exception carries it', function (): void {
    expect(TransportFailure::neverSent(wrappedTransportFailure(new CurlInfoTransferException(['request_size' => 0]))))->toBeTrue()
        ->and(TransportFailure::neverSent(wrappedTransportFailure(new CurlInfoTransferException(['request_size' => 412]))))->toBeFalse()
        ->and(TransportFailure::neverSent(wrappedTransportFailure(new CurlInfoTransferException([]))))->toBeFalse();
});

it('treats a failure with no transport proof as possibly sent', function (): void {
    expect(TransportFailure::neverSent(new ConnectionException('no previous')))->toBeFalse()
        ->and(TransportFailure::neverSent(new RuntimeException('not a transport failure')))->toBeFalse()
        ->and(TransportFailure::is(new RuntimeException('not a transport failure')))->toBeFalse()
        ->and(TransportFailure::is(new ConnectionException('timed out')))->toBeTrue();
});

it('reads a PSR-18 network failure from another client as a transport failure that may have been sent', function (): void {
    $failure = new Psr18NetworkFailure('Idle timeout reached');

    expect(TransportFailure::is($failure))->toBeTrue()
        ->and(TransportFailure::neverSent($failure))->toBeFalse();
});
