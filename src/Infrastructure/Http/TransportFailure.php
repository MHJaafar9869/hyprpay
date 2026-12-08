<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Client\NetworkExceptionInterface;
use Throwable;

/**
 * Reads a failure the HTTP transport threw instead of returning a response.
 *
 * A transport failure leaves two very different situations behind. When the connection never
 * opened (the host name did not resolve, the connection was refused, the TLS handshake failed)
 * nothing reached the gateway, so nothing can have been charged and the call can be called failed
 * or sent again. When the request went out and the answer was lost (a read timeout, a connection
 * reset while waiting) the gateway may have processed it in full, so sending it again can charge
 * twice and calling it failed can tell a payer who was charged that they were not.
 *
 * Laravel's HTTP client wraps every Guzzle transfer failure that carries no response in a
 * {@see ConnectionException}, keeping the Guzzle exception as the previous one. The proof that
 * nothing was sent is read from that Guzzle exception: Guzzle 7 keeps cURL's transfer info on it,
 * where a `request_size` of zero means no request byte left this server; Guzzle 8 raises a
 * {@see ConnectException} only when the connection could not be established. Anything else,
 * including a failure from a transport that is not Guzzle, is treated as possibly sent.
 *
 * A transport that is not Guzzle is recognised when it throws a PSR-18
 * {@see NetworkExceptionInterface} (the request could not be completed and no response was
 * received). It carries no proof of whether the request left, so it is always read as possibly
 * sent. A transport that throws anything else is not recognised as a transport failure at all.
 */
final class TransportFailure
{
    /**
     * Whether the throwable is a transport failure: the call ended without any HTTP response.
     *
     * Covers Laravel's {@see ConnectionException}, any Guzzle {@see TransferException}, and the
     * PSR-18 {@see NetworkExceptionInterface} other HTTP clients throw for a network failure.
     *
     * @param  Throwable  $exception  The failure the HTTP client threw.
     */
    public static function is(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || $exception instanceof TransferException
            || $exception instanceof NetworkExceptionInterface;
    }

    /**
     * Whether the failure proves the request never left this server, so it cannot have been processed.
     *
     * Returns false whenever the proof is missing, so an unproven failure is always read as one
     * that may have reached the gateway.
     *
     * @param  Throwable  $exception  The failure the HTTP client threw.
     */
    public static function neverSent(Throwable $exception): bool
    {
        $cause = self::guzzleCause($exception);

        if (! $cause instanceof TransferException) {
            return false;
        }

        return method_exists($cause, 'getHandlerContext')
            ? self::nothingWritten(Value::array($cause->getHandlerContext()))
            : $cause instanceof ConnectException;
    }

    /**
     * The Guzzle exception behind the failure: the failure itself, or the one it wraps.
     *
     * @param  Throwable  $exception  The failure the HTTP client threw.
     */
    private static function guzzleCause(Throwable $exception): ?TransferException
    {
        $previous = $exception->getPrevious();

        return match (true) {
            $exception instanceof TransferException => $exception,
            $previous instanceof TransferException => $previous,
            default => null,
        };
    }

    /**
     * Whether cURL's transfer info records that no request byte was written.
     *
     * @param  array<string, mixed>  $context  The cURL transfer info Guzzle 7 attaches to its exception.
     */
    private static function nothingWritten(array $context): bool
    {
        return array_key_exists('request_size', $context) && Value::int($context['request_size'], -1) === 0;
    }
}
