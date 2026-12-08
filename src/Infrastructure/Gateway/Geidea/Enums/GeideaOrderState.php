<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

use Hyprpay\Payments\Domain\Enum\PaymentStatus;

/**
 * What a Geidea order means, read from the order Geidea returns.
 *
 * Geidea publishes no complete table of order statuses. Its samples show `status` "Success" with
 * `detailedStatus` "Paid" for a captured sale, and its docs name "InProgress" for an order whose payer
 * has not finished and "Failed" for one that will not complete. Only those, a pre-authorisation
 * reported as "Authorized", and an order already voided, refunded or partly refunded are given a
 * meaning. Anything else is {@see self::Unknown}: it is never read as money received, because a guess
 * here decides whether a payer is shown a receipt.
 */
enum GeideaOrderState: string
{
    case Captured = 'captured';
    case Authorized = 'authorized';
    case Pending = 'pending';
    case Failed = 'failed';
    case Voided = 'voided';
    case Refunded = 'refunded';
    case PartlyRefunded = 'partly_refunded';
    case Unknown = 'unknown';

    /**
     * Whether Geidea took or holds money on an order in this state. A partly refunded order did:
     * only part of it went back.
     */
    public function tookMoney(): bool
    {
        return match ($this) {
            self::Captured, self::Authorized, self::PartlyRefunded => true,
            self::Pending, self::Failed, self::Voided, self::Refunded, self::Unknown => false,
        };
    }

    /**
     * Whether the order may still change, or is in a state the driver cannot read, so a refusal
     * answered with it may not be final.
     */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Unknown;
    }

    /**
     * The SDK status for an order in this state. An unreadable order is Pending, never success.
     */
    public function toPaymentStatus(): PaymentStatus
    {
        return match ($this) {
            self::Captured, self::PartlyRefunded => PaymentStatus::Captured,
            self::Authorized => PaymentStatus::Authorized,
            self::Failed => PaymentStatus::Failed,
            self::Voided => PaymentStatus::Voided,
            self::Refunded => PaymentStatus::Refunded,
            self::Pending, self::Unknown => PaymentStatus::Pending,
        };
    }
}
