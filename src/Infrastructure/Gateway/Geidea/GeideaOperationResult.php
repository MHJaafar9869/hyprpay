<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaCallStatus;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaReasonCode;

/**
 * The outcome of one call that moves money or opens a payment: whether Geidea accepted it, refused it,
 * or could not be reached, with its codes, the order it returned if any, and the body.
 *
 * The body is kept without the card, wallet, authentication and payer data Geidea may echo back, so
 * nothing downstream can store them by accident.
 */
final readonly class GeideaOperationResult
{
    /**
     * @param  GeideaCallStatus  $status  Accepted, refused or unreachable.
     * @param  GeideaResponseCodes|null  $codes  Geidea's verdict, when it gave one.
     * @param  GeideaOrder|null  $order  The order the answer carried, if any.
     * @param  array<string, mixed>  $payload  The answer's body without sensitive keys.
     */
    public function __construct(
        public GeideaCallStatus $status,
        public ?GeideaResponseCodes $codes = null,
        public ?GeideaOrder $order = null,
        public array $payload = [],
    ) {}

    /**
     * Read a response body that carries Geidea's codes.
     *
     * A call Geidea reports as processed but not submitted to the acquirer (000.006) is read as no
     * answer: nothing is known to have moved, so the caller must not treat it as done. So is a refusal
     * whose code says timed out, submitted or pending, or whose order is still pending or in a state the
     * driver cannot read: the acquirer may yet complete it, and a refusal would fail a payment while
     * money may have moved.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromBody(array $body): self
    {
        $codes = GeideaResponseCodes::fromBody($body);
        $order = GeideaOrder::fromBody($body);

        return match (true) {
            $codes->notSubmitted(), ! $codes->succeeded() && self::inFlight($codes, $order) => self::noAnswer(),
            default => new self(
                status: $codes->succeeded() ? GeideaCallStatus::Accepted : GeideaCallStatus::Refused,
                codes: $codes,
                order: $order,
                payload: GeideaOrder::withoutSensitive($body),
            ),
        };
    }

    /**
     * An answer carrying no response code: the call is accepted with the empty object capture and void
     * answer success with.
     *
     * @param  array<string, mixed>  $body
     */
    public static function acceptedWithoutCodes(array $body): self
    {
        return new self(GeideaCallStatus::Accepted, order: GeideaOrder::fromBody($body), payload: GeideaOrder::withoutSensitive($body));
    }

    /**
     * A refusal with no response code of its own, carrying whatever the body held.
     *
     * @param  array<string, mixed>  $body
     */
    public static function refusedWithoutCodes(array $body): self
    {
        return new self(GeideaCallStatus::Refused, GeideaResponseCodes::fromBody($body), payload: GeideaOrder::withoutSensitive($body));
    }

    /**
     * No answer at all: the call may or may not have been carried out.
     */
    public static function noAnswer(): self
    {
        return new self(GeideaCallStatus::Unreachable);
    }

    /**
     * Whether Geidea accepted the call.
     */
    public function accepted(): bool
    {
        return $this->status === GeideaCallStatus::Accepted;
    }

    /**
     * The "RRR.DDD" code this call is filed under. The order's last transaction names why the order
     * ended as it did, so its code is used when it is a refusal; a transaction code that is itself a
     * success (an earlier 3-D Secure step on an order that then failed) says nothing about the failure,
     * so the call's own response codes are used instead.
     */
    public function reasonCode(): ?string
    {
        $transactionCode = $this->order?->declineCode();
        $isRefusal = filled($transactionCode) && GeideaReasonCode::fromReason($transactionCode)?->isApproved() !== true;

        return $isRefusal ? $transactionCode : ($this->codes?->reasonCode() ?? $transactionCode);
    }

    /**
     * Geidea's wording for how the call ended: the documented text of the code when it is a listed
     * one, else the answer's own wording.
     */
    public function message(): string
    {
        return GeideaReasonCode::fromReason($this->reasonCode())?->message()
            ?? $this->codes?->description()
            ?? 'Geidea could not be reached.';
    }

    /**
     * Whether a refused answer is really still in flight: its response code or its order's last
     * transaction code is a timed-out, submitted or pending one, or the order it returned is pending or
     * unreadable, which can still take money.
     */
    private static function inFlight(GeideaResponseCodes $codes, ?GeideaOrder $order): bool
    {
        if (GeideaReasonCode::fromReason($codes->reasonCode())?->isInFlight() === true) {
            return true;
        }

        if (GeideaReasonCode::fromReason($order?->declineCode())?->isInFlight() === true) {
            return true;
        }

        return $order?->state()->isOpen() === true;
    }
}
