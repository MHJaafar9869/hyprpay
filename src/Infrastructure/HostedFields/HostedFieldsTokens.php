<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\HostedFields;

use DateTimeImmutable;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Support\Value;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * Signs hosted card fields sessions into client tokens, and verifies them on the way back.
 *
 * A client token is an HS256 JWT whose claims are the whole session: id, reference, amount,
 * gateway, bound origin, capture flag, 3-D Secure requirement, return URL, and expiry. It is
 * signed, not encrypted: the page holding it may read it, but any change to a claim breaks the
 * signature, so the browser can present the session but not alter it.
 *
 * The signing key is derived from the configured secret with HMAC-SHA256 under a fixed label.
 * That keeps the key at the 256 bits HS256 calls for whatever the secret's length, and keeps a
 * hosted fields token from ever verifying under a key the same secret signs elsewhere (the
 * application key, when no dedicated secret is set).
 *
 * Verification checks the signature with the algorithm pinned to HS256, the issuer and
 * audience, the expiry, and that the request's `Origin` is the session's bound origin.
 * {@see verifyIgnoringExpiry()} checks the same things except the expiry, for the two places an
 * expired session still matters: replaying its pay outcome, and telling its page it expired.
 */
final readonly class HostedFieldsTokens
{
    private const ALGORITHM = 'HS256';

    private const ISSUER = 'hyprpay';

    private const AUDIENCE = 'hyprpay:hosted-fields';

    /**
     * @param  string  $secret  Secret the signing key is derived from; must not be blank.
     */
    public function __construct(#[SensitiveParameter] private string $secret) {}

    /**
     * Sign a session into a client token that expires with the session.
     *
     * @throws LogicException When no secret is configured.
     */
    public function issue(HostedFieldsSession $session): string
    {
        return JWT::encode([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'jti' => $session->id,
            'iat' => time(),
            'exp' => $session->expiresAt->getTimestamp(),
            'reference' => $session->reference,
            'amount' => $session->money->minorAmount,
            'currency' => $session->money->currency,
            'scale' => $session->money->scale,
            'gateway' => $session->gateway->value,
            'origin' => $session->origin,
            'capture' => $session->capture,
            'payer_auth' => $session->requirePayerAuth,
            'return_url' => $session->returnUrl,
        ], $this->key(), self::ALGORITHM);
    }

    /**
     * Verify a client token presented from a browser and return the session it stands for.
     *
     * The origin is the request's `Origin` header. It must be present and equal the session's
     * bound origin once both are normalised: a browser always sends `Origin` on the POST calls
     * the hosted fields routes take, so a call without one is not the merchant's page.
     *
     * @param  string  $token  Client token from the `Authorization: Bearer` header.
     * @param  string|null  $origin  The request's `Origin` header.
     *
     * @throws HostedFieldsException When the token is missing, forged, tampered with, expired, or presented from another origin.
     * @throws LogicException When no secret is configured.
     */
    public function verify(string $token, ?string $origin): HostedFieldsSession
    {
        return $this->presentedFrom($this->toSession($this->claims($token, allowExpired: false)), $origin);
    }

    /**
     * Verify a client token like {@see verify()}, but accept one that has expired.
     *
     * The signature, issuer, audience, claim shapes, and origin are all checked; only the expiry
     * is not. The returned session still reports {@see HostedFieldsSession::isExpired()}, so the
     * checkout refuses every step with it. Use it only to replay a stored pay outcome, to let the
     * session's own page read a `session_expired` refusal, or to dispatch the charge events its
     * outcome still owes ({@see HostedFieldsCheckout::announceOwed()}).
     *
     * @param  string  $token  Client token from the `Authorization: Bearer` header.
     * @param  string|null  $origin  The request's `Origin` header.
     *
     * @throws HostedFieldsException When the token is missing, forged, tampered with, or presented from another origin.
     * @throws LogicException When no secret is configured.
     */
    public function verifyIgnoringExpiry(string $token, ?string $origin): HostedFieldsSession
    {
        return $this->presentedFrom($this->toSession($this->claims($token, allowExpired: true)), $origin);
    }

    /**
     * The session, once the request's origin is checked against the one it is bound to.
     *
     * @throws HostedFieldsException When the origin is missing or is not the session's origin.
     */
    private function presentedFrom(HostedFieldsSession $session, ?string $origin): HostedFieldsSession
    {
        $requestOrigin = HostedFieldsSession::normalizeOrigin($origin);

        if ($requestOrigin === null || ! hash_equals($session->origin, $requestOrigin)) {
            throw HostedFieldsException::because(HostedFieldsError::OriginNotAllowed);
        }

        return $session;
    }

    /**
     * Decode and verify the token's signature, lifetime, issuer, and audience.
     *
     * An expired token is reported as expired rather than invalid, so the page knows to ask the
     * merchant's server for a new session; every other failure is reported as invalid. With
     * `$allowExpired`, an expired token's claims are returned instead: the JWT library raises the
     * expiry only after it has verified the signature, so they are as trustworthy as a live
     * token's.
     *
     * @param  bool  $allowExpired  Whether to accept a token past its expiry.
     * @return array<string, mixed>
     */
    private function claims(string $token, bool $allowExpired): array
    {
        if (blank($token)) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        $key = $this->key();

        try {
            $claims = Value::array((array) JWT::decode($token, new Key($key, self::ALGORITHM)));
        } catch (ExpiredException $expiredException) {
            $claims = $allowExpired
                ? Value::array((array) $expiredException->getPayload())
                : throw HostedFieldsException::because(HostedFieldsError::SessionExpired);
        } catch (Throwable) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        if (($claims['iss'] ?? null) !== self::ISSUER || ($claims['aud'] ?? null) !== self::AUDIENCE) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        return $claims;
    }

    /**
     * Rebuild the session from verified claims, refusing any claim of the wrong shape.
     *
     * The signature already proves the claims were written by this application, so a shape
     * mismatch means a token from an incompatible version; it is refused as invalid rather than
     * coerced into a session.
     *
     * @param  array<string, mixed>  $claims
     */
    private function toSession(array $claims): HostedFieldsSession
    {
        $gateway = GatewayName::tryFrom(Value::string($claims['gateway'] ?? null));
        $origin = HostedFieldsSession::normalizeOrigin(Value::nullableString($claims['origin'] ?? null));
        $id = Value::nullableString($claims['jti'] ?? null);
        $reference = Value::nullableString($claims['reference'] ?? null);
        $currency = Value::nullableString($claims['currency'] ?? null);
        $amount = $claims['amount'] ?? null;
        $scale = $claims['scale'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        $capture = $claims['capture'] ?? null;
        $requirePayerAuth = $claims['payer_auth'] ?? null;
        $returnUrl = $claims['return_url'] ?? null;

        if (! $gateway instanceof GatewayName || $origin === null || $id === null || $reference === null || $currency === null) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        if (! is_int($amount) || ! is_int($scale) || $scale < 0 || ! is_int($expiresAt) || ! is_bool($capture) || ! is_bool($requirePayerAuth)) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        if ($returnUrl !== null && ! is_string($returnUrl)) {
            throw HostedFieldsException::because(HostedFieldsError::SessionInvalid);
        }

        return new HostedFieldsSession(
            id: $id,
            reference: $reference,
            money: new Money($amount, $currency, $scale),
            gateway: $gateway,
            origin: $origin,
            expiresAt: new DateTimeImmutable('@'.$expiresAt),
            capture: $capture,
            requirePayerAuth: $requirePayerAuth,
            returnUrl: $returnUrl,
        );
    }

    /**
     * The 256-bit HS256 key derived from the configured secret.
     *
     * @throws LogicException When no secret is configured.
     */
    private function key(): string
    {
        if (blank($this->secret)) {
            throw new LogicException('Hosted fields need a signing secret: set GATEWAY_HOSTED_FIELDS_SECRET or the application key.');
        }

        return hash_hmac('sha256', self::AUDIENCE, $this->secret, true);
    }
}
