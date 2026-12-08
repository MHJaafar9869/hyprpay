<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The card-on-file agreement a merchant-initiated charge is made under.
 *
 * A recurring agreement charges on a schedule the payer agreed to; an unscheduled one charges when the
 * merchant needs to. Geidea's pages disagree on the wording: create-session writes "Unscheduled", the
 * pay-with-token reference writes "UNSCHEDULED". Both are produced here, each where it is documented.
 */
enum GeideaAgreementType: string
{
    case Recurring = 'RECURRING';
    case Unscheduled = 'UNSCHEDULED';

    /**
     * The value create-session takes, in sentence case ("Unscheduled").
     */
    public function forSession(): string
    {
        return ucfirst(strtolower($this->value));
    }

    /**
     * The value pay-with-token takes, in capitals ("UNSCHEDULED").
     */
    public function forToken(): string
    {
        return $this->value;
    }
}
