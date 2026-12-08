<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * Who started a payment: the payer at a checkout, the merchant charging a saved card with the payer
 * absent, or merchant staff keying in a card the payer gave them (mail or telephone order).
 *
 * MOTO is written in lower case, as Geidea's MOTO guide sends it. It follows the MOTO processing flow
 * rather than the e-commerce 3-D Secure one, and Geidea refuses the session until MOTO is enabled on
 * the merchant's account.
 */
enum GeideaInitiatedBy: string
{
    case Internet = 'Internet';
    case Merchant = 'Merchant';
    case Moto = 'moto';
}
