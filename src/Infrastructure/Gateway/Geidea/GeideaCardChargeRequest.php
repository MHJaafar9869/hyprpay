<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\ValueObject\Money;

/**
 * Charge a card the merchant keyed in, through Geidea's direct API.
 *
 * The SDK's generic charge request carries a tokenised card, which Geidea has no equivalent of, so a
 * direct card charge has its own request, passed to {@see GeideaGateway::chargeCard()}.
 *
 * `returnUrl` is where Geidea would send a browser after a 3-D Secure challenge; the API requires it
 * even though the charge goes ahead only when the issuer authenticates without a challenge.
 * `deviceId` and `userAgent` identify the device for the payer-authentication step, where Geidea marks
 * both mandatory and refuses a device value repeated across payments, so supply a fresh `deviceId` for
 * every charge. `moto` opens the session as a mail or telephone order, which lets the payer step clear
 * the charge without a 3-D Secure result and needs MOTO enabled on the merchant's account.
 */
final readonly class GeideaCardChargeRequest
{
    /**
     * @param  Money  $money  The amount to charge, in minor units.
     * @param  GeideaCard  $card  The keyed-in card.
     * @param  string  $orderReference  The merchant reference the order is opened under, unique per attempt.
     * @param  string  $returnUrl  Where a browser would return after a 3-D Secure challenge.
     * @param  string  $deviceId  A fresh device identifier for this charge.
     * @param  string  $userAgent  The payer's or operator's browser user agent.
     * @param  bool  $capture  True to take the money at once, false to hold it for a later capture.
     * @param  string|null  $callbackUrl  Where Geidea posts its signed callback, or null to use the configured one.
     * @param  string  $language  Two-letter language of Geidea's messages.
     * @param  bool  $moto  Whether the charge is a mail or telephone order.
     */
    public function __construct(
        public Money $money,
        public GeideaCard $card,
        public string $orderReference,
        public string $returnUrl,
        public string $deviceId,
        public string $userAgent,
        public bool $capture = true,
        public ?string $callbackUrl = null,
        public string $language = 'en',
        public bool $moto = false,
    ) {}
}
