<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Result;

use Hyprpay\Payments\Domain\Enum\PaymentStatus;

/**
 * Result DTO describing the normalised outcome of a charge, capture, void, or reversal.
 *
 * Returned by the gateway's payment operations, exposing a success flag, a normalised
 * {@see PaymentStatus}, the resulting transaction id, and any gateway response code and
 * message.
 *
 * When the gateway gave no outcome for a call that moves money (the answer was lost in
 * transit, or the gateway said it timed out before it knew), the result is
 * {@see PaymentStatus::Pending} with `outcomeUnknown` set and `success` false. The money may
 * or may not have moved: do not treat the payment as failed and do not send it again until it
 * has been reconciled, for example by order reference or with a timeout void or reversal.
 */
final readonly class PaymentResult
{
    /**
     * @param  bool  $success  Whether the payment operation succeeded
     * @param  PaymentStatus  $status  Normalised payment status enum
     * @param  string|null  $transactionId  Gateway transaction identifier for the payment
     * @param  string|null  $code  Gateway response/status code
     * @param  string|null  $message  Human-readable gateway response message
     * @param  array<string, mixed>  $raw  Raw gateway response payload
     * @param  bool  $outcomeUnknown  True when the gateway gave no outcome, so the operation may still have been processed; the status is then Pending
     */
    public function __construct(
        public bool $success,
        public PaymentStatus $status,
        public ?string $transactionId = null,
        public ?string $code = null,
        public ?string $message = null,
        public array $raw = [],
        public bool $outcomeUnknown = false,
    ) {}
}
