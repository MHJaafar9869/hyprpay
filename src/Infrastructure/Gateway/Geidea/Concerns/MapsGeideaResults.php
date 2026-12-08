<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Concerns;

use Closure;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\Result\TransactionSnapshot;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaCallStatus;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaOrderState;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaOperationResult;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaOrder;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaReply;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSession;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * Maps Geidea answers into the SDK's normalised result DTOs, failing closed.
 *
 * Money never moves on a guess: an answer that never came, or that cannot be read as a settled order, is
 * a pending result with `success` false, never a success. A refusal is Geidea's own answer and is a
 * decline. Shared by every operation so the rule lives in one place.
 */
trait MapsGeideaResults
{
    /**
     * Turn a reply into an operation result.
     *
     * Capture and void answer a success with an empty object, so for those alone
     * (`$emptyAnswerIsSuccess`) a 2xx that carries no response code is a success; for a refund, a charge
     * or a token charge it is no answer, so money is never taken or returned on an empty reply. Anything
     * carrying codes is judged by them. A 2xx whose response code says success but whose detailed code is
     * missing is neither: it is read as no answer, so a claim on money that may have moved is never
     * released on half a verdict.
     */
    private function outcome(?GeideaReply $reply, bool $emptyAnswerIsSuccess = false): GeideaOperationResult
    {
        return match (true) {
            ! $reply instanceof GeideaReply => GeideaOperationResult::noAnswer(),
            $reply->successful() && Value::string($reply->body['responseCode'] ?? null) === '000' && blank($reply->body['detailedResponseCode'] ?? null) => GeideaOperationResult::noAnswer(),
            $reply->successful() && ! $reply->carriesResponseCode() => $emptyAnswerIsSuccess ? GeideaOperationResult::acceptedWithoutCodes($reply->body) : GeideaOperationResult::noAnswer(),
            ! $reply->successful() && ! $reply->carriesResponseCode() => GeideaOperationResult::refusedWithoutCodes($reply->body),
            default => GeideaOperationResult::fromBody($reply->body),
        };
    }

    /**
     * Map the answer to a charge (a sale or a hold) into a PaymentResult.
     *
     * Only an accepted answer that carries an order Geidea reports as holding or having taken money is a
     * success; an accepted answer with no order, or a pending or unreadable one, is pending, because the
     * driver cannot confirm the money moved.
     */
    private function chargeResult(GeideaOperationResult $result, string $reference): PaymentResult
    {
        $order = $result->order;
        $state = $order?->state();

        return match ($result->status) {
            GeideaCallStatus::Unreachable => $this->unconfirmed($reference),
            GeideaCallStatus::Refused => new PaymentResult(
                success: false,
                status: PaymentStatus::Declined,
                transactionId: $order?->orderId,
                code: $result->reasonCode(),
                message: $result->message(),
                raw: $result->payload,
            ),
            GeideaCallStatus::Accepted => new PaymentResult(
                success: $state?->tookMoney() === true,
                status: $state?->toPaymentStatus() ?? PaymentStatus::Pending,
                transactionId: $order?->orderId,
                code: $result->reasonCode(),
                message: $result->message(),
                raw: $result->payload,
            ),
        };
    }

    /**
     * Map the answer to a capture or void on an existing order into a PaymentResult.
     *
     * @param  Closure(GeideaOrder): bool  $confirms  Whether an order the answer carries is in the state the operation was meant to reach.
     */
    private function followUpResult(GeideaOperationResult $result, PaymentStatus $done, string $orderId, Closure $confirms): PaymentResult
    {
        $status = $this->followUpStatus($result, $done, $confirms);

        return new PaymentResult(
            success: $status === $done,
            status: $status,
            transactionId: $result->order->orderId ?? $orderId,
            code: $result->reasonCode(),
            message: $this->followUpMessage($result, $status),
            raw: $result->payload,
        );
    }

    /**
     * The status of a follow-up operation. A refused answer is failed and no answer is pending, because
     * a capture, void or refund that may have been carried out is not a failure.
     *
     * Without `$confirms` (a refund) an accepted answer is done. With it (capture and void) a 2xx is
     * done only when the answer is Geidea's empty object, or carries an order in the state the operation
     * should have produced. An order in another state is failed when Geidea reports it failed, and
     * pending otherwise; any other body, such as an error-shaped one with no response code, is pending,
     * because nothing in it says the operation happened.
     *
     * @param  (Closure(GeideaOrder): bool)|null  $confirms  Whether an order the answer carries is in the state the operation was meant to reach.
     */
    private function followUpStatus(GeideaOperationResult $result, PaymentStatus $done, ?Closure $confirms = null): PaymentStatus
    {
        $order = $result->order;

        return match (true) {
            $result->status === GeideaCallStatus::Unreachable => PaymentStatus::Pending,
            $result->status === GeideaCallStatus::Refused => PaymentStatus::Failed,
            ! $confirms instanceof Closure => $done,
            $order instanceof GeideaOrder && $confirms($order) => $done,
            $order instanceof GeideaOrder && $order->state() === GeideaOrderState::Failed => PaymentStatus::Failed,
            $order instanceof GeideaOrder, $result->payload !== [] => PaymentStatus::Pending,
            default => $done,
        };
    }

    /**
     * Geidea's wording for a follow-up, or the instruction to check the order when the outcome is not
     * known.
     */
    private function followUpMessage(GeideaOperationResult $result, PaymentStatus $status): string
    {
        return $status === PaymentStatus::Pending
            ? 'Geidea did not confirm the outcome. Check the order before repeating the operation.'
            : $result->message();
    }

    /**
     * The pending, not-successful result of a charge Geidea never answered: the request may well have
     * been carried out, so the caller must look the order up by its merchant reference before retrying.
     */
    private function unconfirmed(string $reference): PaymentResult
    {
        return new PaymentResult(
            success: false,
            status: PaymentStatus::Pending,
            code: 'unconfirmed',
            message: 'Geidea did not confirm the outcome. Look the order up by its merchant reference before retrying.',
            raw: ['merchantReferenceId' => $reference],
        );
    }

    /**
     * The failed result of a session Geidea refused or never opened: nothing was charged.
     */
    private function sessionFailure(GeideaSession $session): PaymentResult
    {
        return new PaymentResult(
            success: false,
            status: PaymentStatus::Failed,
            code: $session->codes?->reasonCode(),
            message: $session->message(),
            raw: $session->payload,
        );
    }

    /**
     * Map an order Geidea reported into a transaction snapshot.
     */
    private function snapshot(GeideaOrder $order): TransactionSnapshot
    {
        return new TransactionSnapshot(
            transactionId: $order->orderId,
            status: $order->state()->toPaymentStatus(),
            money: $order->money(),
            orderReference: $order->merchantReferenceId,
            raw: $order->payload,
        );
    }
}
