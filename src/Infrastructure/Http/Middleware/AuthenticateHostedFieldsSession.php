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
 * the answer. A preflight carries no token, so it is answered only for an origin a session was
 * started for, while that session is live or its pay outcome may still be replayed (until a day
 * after it expires, at least; see {@see HostedFieldsCheckout::allowsOrigin()}). Every call from
 * a browser needs that preflight, the replay of an expired session's outcome included. A
 * refusal is readable only by such an origin, so the page can tell an expired session from a
 * network error. The client token and the `Origin` check stay the real gate: an answered
 * preflight lets the browser send the call, not pass it.
 *
 * A correctly signed token whose session has expired, presented from its own origin, is
 * handled apart. On the pay route it is let through, so the checkout can replay the stored
 * outcome of a charge that was made in time (and refuse with `session_expired` when there is
 * none). On every other route it is refused with `session_expired`, readable by the session's
 * origin even when no session that can still be called is left for it.
 */
final readonly class AuthenticateHostedFieldsSession
{
    /**
     * Request attribute the verified {@see HostedFieldsSession} is stored under.
     */
    public const SESSION = 'hyprpay.hosted_fields.session';

    /**
     * Name of the pay route, the one route an expired session may still reach.
     */
    private const PAY_ROUTE = 'hyprpay.hosted-fields.pay';

    /**
     * @param  HostedFieldsTokens  $tokens  Verifies the client token and its origin.
     * @param  HostedFieldsCheckout  $checkout  Knows which origins have sessions that can still be called, for preflight.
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

        $token = (string) $request->bearerToken();

        try {
            $session = $this->tokens->verify($token, $origin);
        } catch (HostedFieldsException $hostedFieldsException) {
            return $this->refuseOrReplay($request, $next, $hostedFieldsException, $token, $origin);
        }

        return $this->pass($request, $next, $session);
    }

    /**
     * Attach the session to the request, run it, and let the session's origin read the answer.
     *
     * @param  Closure(Request): Response  $next
     */
    private function pass(Request $request, Closure $next, HostedFieldsSession $session): Response
    {
        $request->attributes->set(self::SESSION, $session);

        return HostedFieldsResponse::allowOrigin($next($request), $session->origin);
    }

    /**
     * Answer a token that failed verification: replay on the pay route, or refuse.
     *
     * Only an expired token gets a second look, and only when it is correctly signed and
     * presented from its own origin (see {@see HostedFieldsTokens::verifyIgnoringExpiry()}).
     *
     * @param  Closure(Request): Response  $next
     */
    private function refuseOrReplay(Request $request, Closure $next, HostedFieldsException $exception, string $token, ?string $origin): Response
    {
        $expired = $exception->error === HostedFieldsError::SessionExpired ? $this->expiredSession($token, $origin) : null;

        return match (true) {
            $expired instanceof HostedFieldsSession && $request->routeIs(self::PAY_ROUTE) => $this->pass($request, $next, $expired),
            $expired instanceof HostedFieldsSession => HostedFieldsResponse::allowOrigin(HostedFieldsResponse::error($exception->error, $exception->getMessage()), $expired->origin),
            default => $this->refuse($exception, $origin),
        };
    }

    /**
     * The session behind a correctly signed but expired token presented from its own origin, or null.
     */
    private function expiredSession(string $token, ?string $origin): ?HostedFieldsSession
    {
        try {
            return $this->tokens->verifyIgnoringExpiry($token, $origin);
        } catch (HostedFieldsException) {
            return null;
        }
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
     * Allow a preflight from an origin a session that can still be called is bound to, and refuse any other.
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
     * A refusal, readable by the page only when its origin has a session that can still be called.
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
