<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http;

use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds the JSON and CORS parts of the hosted card fields routes' answers.
 *
 * Shared by the session middleware and the controller so every refusal has one shape,
 * `{"success": false, "code": "...", "message": "..."}`, with the HTTP status its
 * {@see HostedFieldsError} names, and so cross-origin headers are only ever written for a single,
 * explicit origin (never `*`, and never with credentials, since the token travels in a header
 * rather than a cookie).
 *
 * @internal
 */
final class HostedFieldsResponse
{
    private const PREFLIGHT_MAX_AGE_SECONDS = 600;

    /**
     * A refusal in the routes' error shape.
     *
     * @param  HostedFieldsError  $error  Stable reason for the refusal.
     * @param  string|null  $message  Detail to show instead of the reason's default message.
     */
    public static function error(HostedFieldsError $error, ?string $message = null): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'code' => $error->value,
            'message' => $message ?? $error->message(),
        ], $error->httpStatus());
    }

    /**
     * An empty answer to a CORS preflight, allowing the given origin to POST with a bearer token.
     *
     * @param  string  $origin  The single origin allowed to make the call.
     */
    public static function preflight(string $origin): Response
    {
        $response = new Response('', 204, [
            'Access-Control-Allow-Methods' => 'POST',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept',
            'Access-Control-Max-Age' => (string) self::PREFLIGHT_MAX_AGE_SECONDS,
        ]);

        return self::allowOrigin($response, $origin);
    }

    /**
     * Let the given origin read the response, and tell caches the answer varies by origin.
     *
     * @param  Response  $response  The response to mark.
     * @param  string  $origin  The single origin allowed to read it.
     */
    public static function allowOrigin(Response $response, string $origin): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Vary', 'Origin', false);

        return $response;
    }
}
