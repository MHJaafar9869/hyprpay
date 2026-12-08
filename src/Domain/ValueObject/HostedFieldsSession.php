<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\ValueObject;

use DateTimeImmutable;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * What a hosted card fields client token stands for: one payment, from one page, for a short time.
 *
 * Hosted card fields put the card form on the merchant's own page, so the calls that follow
 * (payer authentication and the charge) arrive from the payer's browser rather than from the
 * merchant's server. This session is the whole authority those calls carry. It fixes the
 * reference and the amount, the gateway, whether the charge captures, whether 3-D Secure is
 * required, the 3-D Secure return URL, and the single browser origin allowed to present it.
 * None of it is ever read from a request body, so a browser holding the token cannot point it
 * at another order or change what is charged.
 *
 * The session is minted server-side by the hosted fields checkout and travels inside a signed
 * client token; the token verifier rebuilds it from the verified claims.
 */
final readonly class HostedFieldsSession
{
    /**
     * @param  string  $id  Unique session id; also the idempotency key and merchant transaction id of the charge
     * @param  string  $reference  Merchant order reference the payment is recorded against
     * @param  Money  $money  Amount and currency to charge, in minor units
     * @param  GatewayName  $gateway  Gateway that runs the payment (only CyberSource supports hosted fields)
     * @param  string  $origin  Normalised browser origin (scheme://host[:port]) allowed to use the session
     * @param  DateTimeImmutable  $expiresAt  Moment after which the session and its token are refused
     * @param  bool  $capture  Whether the charge captures immediately (true) or only authorizes (false)
     * @param  bool  $requirePayerAuth  Whether the charge needs a successful 3-D Secure result the server obtained itself
     * @param  string|null  $returnUrl  URL the card issuer returns the payer to after a 3-D Secure challenge
     */
    public function __construct(
        public string $id,
        public string $reference,
        public Money $money,
        public GatewayName $gateway,
        public string $origin,
        public DateTimeImmutable $expiresAt,
        public bool $capture = true,
        public bool $requirePayerAuth = true,
        public ?string $returnUrl = null,
    ) {}

    /**
     * Whether the session has passed its expiry time.
     */
    public function isExpired(): bool
    {
        return $this->expiresAt <= new DateTimeImmutable;
    }

    /**
     * Reduce an origin to the exact form a browser sends in its `Origin` header.
     *
     * Lowercases the scheme and host and drops the scheme's default port, so that a merchant who
     * configures `https://Shop.example.com:443/` matches the `https://shop.example.com` a browser
     * sends. Only http and https origins are accepted, and anything that is more than an origin
     * (a path, a query, a fragment, or credentials) is refused rather than trimmed, so a page URL
     * pasted by mistake fails loudly. Returns null when no origin can be read, which includes the
     * literal `null` a browser sends from a sandboxed or opaque context.
     *
     * @param  string|null  $origin  Candidate origin, from configuration or a request header.
     */
    public static function normalizeOrigin(?string $origin): ?string
    {
        $parts = parse_url(trim((string) $origin));

        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower(Value::string($parts['scheme'] ?? null));
        $host = strtolower(Value::string($parts['host'] ?? null));
        $hasExtra = isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']);

        if (! in_array($scheme, ['http', 'https'], true) || blank($host) || $hasExtra || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isDefaultPort = $port === null || $port === ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.$host.($isDefaultPort ? '' : ':'.$port);
    }
}
