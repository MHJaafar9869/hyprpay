<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Command;

use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\ValueObject\Money;

/**
 * Input DTO for starting a hosted card fields session on the merchant's server.
 *
 * Everything here is decided server-side and frozen into the signed client token, so the
 * payer's browser can use the session but never change it: the order reference, the amount,
 * the origin of the page that renders the fields, whether the charge captures, whether 3-D
 * Secure is required, and where the card issuer returns the payer after a challenge.
 */
final readonly class HostedFieldsSessionRequest
{
    /**
     * @param  string  $reference  Merchant order reference the payment is recorded against
     * @param  Money  $money  Amount and currency to charge, in minor units; must be positive
     * @param  string  $origin  Scheme and host of the page that renders the card fields (e.g. https://shop.example.com)
     * @param  bool  $capture  Whether the charge captures immediately (true) or only authorizes (false)
     * @param  bool  $requirePayerAuth  Whether the charge needs a successful 3-D Secure result. Leave it on unless the merchant account does not run 3-D Secure: with it off, the payer's browser decides whether authentication happens at all.
     * @param  string|null  $returnUrl  URL the card issuer returns the payer to after a 3-D Secure challenge; needed when the issuer asks for one
     * @param  GatewayName  $gateway  Gateway that runs the payment; only CyberSource Unified Checkout supports hosted fields
     */
    public function __construct(
        public string $reference,
        public Money $money,
        public string $origin,
        public bool $capture = true,
        public bool $requirePayerAuth = true,
        public ?string $returnUrl = null,
        public GatewayName $gateway = GatewayName::CybersourceUnifiedCheckout,
    ) {}
}
