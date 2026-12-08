<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Middleware;

use Closure;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsTokens;
use Hyprpay\Payments\Infrastructure\Http\HostedFieldsResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a hosted card fields call from the payer's browser, and answers its CORS.
 *
 * These routes are the only part of the package a browser calls directly, so they cannot use
 * the merchant's gateway credentials. The credential is the client token the merchant's server
 * minted, read from the `Authorization: Bearer` header only (never the body or the query
 * string, where request logs keep it). The verified session is attached to the request, and
 * every route takes its amount, reference, and flags from it.
 *
 * The request's `Origin` must equal the origin the session is bound to. That stops another
 * site from using a token lifted from a payer's browser; it is not a defence against a caller
 * outside a browser, who can set any header, which is why the token's own scope is the real
 * authority.
 *
 * CORS is answered for one origin at a time. A successful call lets the session's origin read
 * the answer. A preflight carries no token, so it is answered only for an origin that a live
 * session was started for, and a refusal is readable only by such an origin, so the page can
 * tell an expired session from a network error.
 */
final readonly class AuthenticateHostedFieldsSession
{
    /**
     * Request attribute the verified {@see HostedFieldsSession} is stored under.
     */
    public const SESSION = 'hyprpay.hosted_fields.session';

    /**
     * @param  HostedFieldsTokens  $tokens  Verifies the client token and its origin.
     * @param  HostedFieldsCheckout  $checkout  Knows which origins have live sessions, for preflight.
     */
    public function __construct(
        private HostedFieldsTokens $tokens,
        private HostedFieldsCheckout $checkout,
    ) {}

    /**
     * Answer a preflight, or verify the token and origin before passing the call on.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        if ($request->isMethod('OPTIONS')) {
            return $this->preflight($origin);
        }

        try {
            $session = $this->tokens->verify((string) $request->bearerToken(), $origin);
        } catch (HostedFieldsException $hostedFieldsException) {
            return $this->refuse($hostedFieldsException, $origin);
        }

        $request->attributes->set(self::SESSION, $session);

        return HostedFieldsResponse::allowOrigin($next($request), $session->origin);
    }

    /**
     * The session the middleware verified for this request.
     *
     * @throws HostedFieldsException When the request did not pass through this middleware.
     */
    public static function session(Request $request): HostedFieldsSession
    {
        $session = $request->attributes->get(self::SESSION);

        if (! $session instanceof HostedFieldsSession) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        return $session;
    }

    /**
     * Allow a preflight from an origin a live session is bound to, and refuse any other.
     */
    private function preflight(?string $origin): Response
    {
        $normalized = HostedFieldsSession::normalizeOrigin($origin);

        if ($normalized === null || ! $this->checkout->allowsOrigin($normalized)) {
            return HostedFieldsResponse::error(HostedFieldsError::OriginNotAllowed);
        }

        return HostedFieldsResponse::preflight($normalized);
    }

    /**
     * A refusal, readable by the page only when its origin has a live session.
     */
    private function refuse(HostedFieldsException $exception, ?string $origin): Response
    {
        $response = HostedFieldsResponse::error($exception->error, $exception->getMessage());
        $normalized = HostedFieldsSession::normalizeOrigin($origin);

        if ($normalized === null || ! $this->checkout->allowsOrigin($normalized)) {
            return $response;
        }

        return HostedFieldsResponse::allowOrigin($response, $normalized);
    }
}
