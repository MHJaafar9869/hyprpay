<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaAgreementType;

/**
 * The card-on-file agreement a saved card is charged under.
 *
 * The id is the merchant's and must be unique per agreement. The same id is sent on the checkout that
 * saves the card and on every merchant-initiated charge made under it, which is how Geidea ties the
 * later charges to the payer's consent.
 */
final readonly class GeideaAgreement
{
    /**
     * @param  string  $id  The merchant's agreement id, unique per agreement.
     * @param  GeideaAgreementType  $type  How the agreement charges; unscheduled is the one value every Geidea page accepts.
     */
    public function __construct(
        public string $id,
        public GeideaAgreementType $type = GeideaAgreementType::Unscheduled,
    ) {}
}
