<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Result;

use Hyprpay\Payments\Domain\Enum\PaymentStatus;

/**
 * Result DTO for one leg of a funds transfer — a push (OCT) or a pull (AFT).
 *
 * A transfer is two legs, and they fail independently. A pull that succeeds followed by a push
 * that declines leaves the sender debited and the recipient unpaid, which is a reconciliation
 * problem rather than a failed transfer: the pull must be reversed, not retried. Treat each leg's
 * result as its own fact and record both.
 *
 * {@see $reconciliationId} is the value that ties the leg to the processor's own records, so it is
 * what a support conversation about a missing transfer will turn on — keep it even when the leg
 * succeeded.
 *
 * When the gateway gave no outcome for the leg (the answer was lost in transit, or the gateway
 * said it timed out before it knew), the result is {@see PaymentStatus::Pending} with
 * `outcomeUnknown` set and `success` false. The money may or may not have moved: do not treat the
 * leg as failed, and do not send it again or reverse its pair, until it has been reconciled.
 */
final readonly class FundsTransferResult
{
    /**
     * @param  bool  $success  Whether this leg succeeded
     * @param  PaymentStatus  $status  Normalised status for the leg
     * @param  string|null  $transferId  Gateway identifier for this leg, used to refund or reverse it
     * @param  string|null  $reconciliationId  Processor reconciliation reference, echoed back for support and settlement
     * @param  string|null  $code  Gateway response/status code
     * @param  string|null  $message  Human-readable gateway response message
     * @param  string|null  $approvalCode  Issuer approval code, when the transfer was approved
     * @param  array<string, mixed>  $raw  Raw gateway response payload
     * @param  bool  $outcomeUnknown  True when the gateway gave no outcome, so the leg may still have been processed; the status is then Pending
     */
    public function __construct(
        public bool $success,
        public PaymentStatus $status,
        public ?string $transferId = null,
        public ?string $reconciliationId = null,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $approvalCode = null,
        public array $raw = [],
        public bool $outcomeUnknown = false,
    ) {}
}
