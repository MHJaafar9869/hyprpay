<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Events;

use Hyprpay\Payments\Domain\Event\AuthorizationReversed;
use Hyprpay\Payments\Domain\Event\CheckoutSessionCreated;
use Hyprpay\Payments\Domain\Event\HostedFieldsCharged;
use Hyprpay\Payments\Domain\Event\InstrumentVaulted;
use Hyprpay\Payments\Domain\Event\PayerAuthenticationEciRejected;
use Hyprpay\Payments\Domain\Event\PaymentCaptured;
use Hyprpay\Payments\Domain\Event\PaymentCharged;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Event\PaymentRefunded;
use Hyprpay\Payments\Domain\Event\PaymentVoided;
use Hyprpay\Payments\Domain\Event\StoredCredentialCharged;
use Hyprpay\Payments\Domain\Event\WalletCharged;
use Hyprpay\Payments\Domain\Event\WebhookReceived;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Infrastructure\Http\LoggingHttpClient;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Listener that writes a redaction-safe audit line for every payment event via PSR-3.
 *
 * Subscribes to the {@see PaymentEvent} interface, so one registration covers every event.
 * It logs metadata ONLY — the event name, gateway, correlation ids (order/transaction),
 * and the normalized status/outcome. Following {@see LoggingHttpClient},
 * it never logs the result's `raw` payload or any card data, keeping an audit trail without
 * leaking sensitive information.
 */
final readonly class LoggingPaymentEventListener
{
    /**
     * @param  LoggerInterface  $logger  PSR-3 logger the audit line is written to.
     */
    public function __construct(private LoggerInterface $logger) {}

    /**
     * Handle any payment event by logging its safe metadata.
     *
     * A logger that throws (an unwritable log file, a full disk) is ignored. Events are dispatched
     * after the gateway answered and before the call returns, so a failure here would otherwise
     * replace a payment the gateway already took with an exception, and stop the listeners after
     * this one from recording it.
     */
    public function handle(PaymentEvent $event): void
    {
        try {
            $this->logger->info('gateway.payment.event', [
                'event' => class_basename($event),
                'gateway' => $event->gateway()->value,
                ...$this->context($event),
            ]);
        } catch (Throwable) {
        }
    }

    /**
     * Build the per-event safe context (no raw payloads, no card data).
     *
     * @return array<string, mixed>
     */
    private function context(PaymentEvent $event): array
    {
        return match (true) {
            $event instanceof CheckoutSessionCreated => ['order' => $event->orderReference, 'reference' => $event->session->reference],
            $event instanceof PaymentCharged => ['order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof HostedFieldsCharged => ['order' => $event->orderReference, 'session' => $event->sessionId, 'amount' => $event->money->toDecimalString(), 'currency' => $event->money->currency, ...$this->outcome($event->result)],
            $event instanceof PaymentCaptured => ['authorization' => $event->transactionId, 'order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof PaymentVoided => ['authorization' => $event->transactionId, 'order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof AuthorizationReversed => ['authorization' => $event->transactionId, 'order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof PaymentRefunded => ['transaction' => $event->transactionId, 'order' => $event->orderReference, 'refund' => $event->result->refundId, 'status' => $event->result->status->value, 'success' => $event->result->success],
            $event instanceof StoredCredentialCharged => ['instrument' => $event->paymentInstrumentId, 'order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof WalletCharged => ['wallet' => $event->wallet->value, 'order' => $event->orderReference, ...$this->outcome($event->result)],
            $event instanceof InstrumentVaulted => ['customer' => $event->customerReference, 'instrument' => $event->result->paymentInstrumentId, 'success' => $event->result->success],
            $event instanceof WebhookReceived => ['transaction' => $event->webhook->transactionId, 'verified' => $event->webhook->verified, 'status' => $event->webhook->status?->value, 'type' => $event->webhook->eventType],
            $event instanceof PayerAuthenticationEciRejected => ['authentication' => $event->authenticationTransactionId, 'eci' => $event->eci, 'accepted' => $event->acceptedEci, 'outcome' => $event->outcome, 'status' => $event->status->value, 'success' => false],
            default => [],
        };
    }

    /**
     * Extract the safe outcome fields from a PaymentResult.
     *
     * @return array<string, mixed>
     */
    private function outcome(PaymentResult $result): array
    {
        return ['transaction' => $result->transactionId, 'status' => $result->status->value, 'success' => $result->success];
    }
}
