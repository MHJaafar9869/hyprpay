<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Event;

use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\ValueObject\Money;

/**
 * Emitted once per hosted card fields session, when its charge first reaches an outcome.
 *
 * Listen for this to record a hosted fields payment against the order it was started for. It
 * fires for every outcome, including the one the ordinary {@see PaymentCharged} event cannot
 * report: a charge the driver raised an error for, carried here as a
 * {@see PaymentStatus::Failed} result when the gateway refused it and as a
 * {@see PaymentStatus::Pending} one otherwise. A charge whose answer was lost comes back from the
 * driver as a pending result with `outcomeUnknown` set, and both events report it. Treat a
 * pending outcome as "may have been charged" and settle it before taking another payment for the
 * order: look it up by the order reference, or cancel it with a timeout void or reversal keyed on
 * the session id, which the charge carried as its merchant transaction id.
 *
 * It is dispatched only while `gateway.events.enabled` is on, after the outcome is stored. A
 * replayed pay call for the same session does not emit it again, unless a listener threw on it.
 * Then the error is logged and the event stays owed: it is dispatched again on the session's
 * next pay call, or when the merchant's server calls `HostedFieldsCheckout::announceOwed()`,
 * until it goes through. Every listener sees it again then, including those that handled it the
 * first time, so delivery is at least once and a listener must be idempotent (key it on
 * `sessionId`). The package's own dashboard recorder is: its stores record a repeat of a charge
 * outcome they already hold only once. The same holds for the {@see PaymentCharged} dispatched
 * for the same charge.
 *
 * An owed event is kept with the stored outcome, until the session expires and for at least a
 * day. One still owed after that is never dispatched, so reconciliation by the order reference
 * (or the gateway's webhooks) is the backstop.
 */
final readonly class HostedFieldsCharged implements PaymentEvent
{
    /**
     * @param  GatewayName  $gateway  The gateway that ran the charge.
     * @param  string  $sessionId  Hosted fields session id; also the charge's idempotency key and merchant transaction id.
     * @param  string  $orderReference  Merchant order reference the session was started for.
     * @param  Money  $money  Amount and currency charged, as fixed by the session.
     * @param  PaymentResult  $result  Outcome of the charge; Pending with `outcomeUnknown` set when the gateway gave no outcome for it.
     * @param  bool  $answered  Whether the gateway driver returned a result for the charge, a pending one with no known outcome included. When true, a {@see PaymentCharged} event was dispatched for the same charge; when false (the driver raised an error: the gateway refused the request, or the error left the outcome unknown) this event is the only one.
     */
    public function __construct(
        public GatewayName $gateway,
        public string $sessionId,
        public string $orderReference,
        public Money $money,
        public PaymentResult $result,
        public bool $answered,
    ) {}

    /**
     * The gateway that ran the charge.
     */
    public function gateway(): GatewayName
    {
        return $this->gateway;
    }
}
