<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Dashboard\Actions;

use Hyprpay\Payments\Domain\Contract\RecordsPaymentActivity;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Http\ApiResponse;
use Hyprpay\Payments\Domain\Result\PaymentActivityRecord;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Record action that persists durable, normalized payment history to the database store.
 *
 * Each record is written in one transaction to four tables, each with one job. Only PII-safe
 * fields are written, never a card number. The one exception is `payment_attempts.api_responses`,
 * which holds the operation's redacted gateway HTTP calls when API-response recording is switched
 * on, and stays null otherwise.
 *
 * - `payment_attempts` is the activity log the dashboard reads: one row for every record, whatever
 *   it reports, except a repeated charge outcome (see the last paragraph but one).
 * - `payments` is the money ledger: one row per authorization or sale, keyed by gateway and the
 *   gateway's transaction id for that authorization or sale ({@see postToLedger()}).
 * - `invoices` is the order, keyed by gateway and order reference: its latest status, its amount,
 *   whether it was paid, and how many records it has.
 * - `webhooks` holds each received webhook.
 *
 * The ledger changes only when money is taken or released:
 *
 * - A charge, stored-credential charge or wallet charge that took the payer's money
 *   ({@see PaymentActivityRecord::isPaid()}) writes its row under its own transaction id, with its
 *   status and amount. A row that has already moved past Authorized (captured, voided or reversed)
 *   keeps what it has, so a charge recorded after its capture does not undo the capture.
 * - A capture that took the money moves the row of the authorization it captures (the record's
 *   `reference`) to Captured, with the total captured so far as its amount. The first capture
 *   replaces the authorized amount and each later one adds to it, so a hold of 100 captured as 60
 *   and then 40 reads Captured 100, a hold of 100 captured once for 60 reads Captured 60, and a hold
 *   of 100 incremented and captured for 150 reads Captured 150. A capture of an authorization the
 *   ledger has no row for (one authorized on a hosted page, say) opens that row.
 * - A void or reversal that succeeded sets the row of the transaction it releases to Voided or
 *   Reversed and leaves its amount when the row is still Authorized, or when it voids a sale
 *   captured in one step that no successful capture references. A release of what was left after a
 *   partial capture leaves the row Captured, since that money was taken. The amount a release
 *   names is not compared: several drivers release the whole hold whatever amount is passed, and
 *   an increment is not recorded, so the row cannot tell a partial release from a full one. A
 *   driver that releases part of a hold (PayTabs) therefore reads Reversed while the rest is still
 *   held. It opens no row.
 * - A refund never changes the ledger; it is in `payment_attempts`. Nor does a webhook, which only
 *   reports a payment the charge or capture records, nor a record that is pending or whose outcome
 *   the gateway did not give.
 *
 * Rows are matched on the transaction id alone, never on the order, so a voided hold and a later
 * authorization on the same order stay two rows. The same event recorded again leaves the ledger as
 * it was: every write sets a value rather than adding one, except a capture's, and a capture already
 * in `payment_attempts` with the same transaction id, authorization, status and amount adds nothing
 * ({@see repeatsRecordedCapture()}). It still gets its own `payment_attempts` row. A record with no
 * transaction id to key a row on opens a new row each time.
 *
 * An invoice takes its amount, currency and scale from the first record for the order that carries
 * an amount, and keeps them: captures, refunds and voids never change them. It is paid once a
 * charge or capture for the order took the money (the records that put a ledger row at Authorized
 * or Captured), and stays paid. Its status is the latest record's.
 *
 * A record that repeats a charge outcome the store already holds
 * ({@see PaymentActivityRecord::repeats()}) is not recorded again: no second attempt row, no
 * second payment, and no change to its invoice. The hosted fields checkout dispatches a charge
 * event again while another listener keeps failing on it, and that must not count the charge
 * twice. The lookup runs in the same transaction as the write.
 *
 * Best-effort: any database failure (a missing table, a dropped connection) is swallowed so
 * that capturing activity can never break the payment flow that produced it.
 */
final readonly class RecordActivityToDatabase implements RecordsPaymentActivity
{
    /**
     * The operations whose record writes a ledger row under its own transaction id when it took the payer's money.
     */
    private const LEDGER_CHARGE_OPERATIONS = ['PaymentCharged', 'StoredCredentialCharged', 'WalletCharged'];

    /**
     * The operations whose record releases the authorization or sale it names, when it succeeded.
     */
    private const LEDGER_RELEASE_OPERATIONS = ['PaymentVoided', 'AuthorizationReversed'];

    /**
     * @param  ConnectionResolverInterface  $resolver  Resolves the database connection the store lives on.
     * @param  string|null  $connection  Connection name to use, or null for the default connection.
     * @param  string  $prefix  Table-name prefix shared by every store table.
     */
    public function __construct(
        private ConnectionResolverInterface $resolver,
        private ?string $connection,
        private string $prefix,
    ) {}

    public function record(PaymentActivityRecord $record): void
    {
        try {
            $this->connection()->transaction(function (ConnectionInterface $db) use ($record): void {
                if ($this->alreadyRecorded($db, $record)) {
                    return;
                }

                $now = Carbon::now();
                $existing = $this->findInvoice($db, $record);
                $invoiceId = $this->upsertInvoice($db, $record, $existing, $now);

                $this->postToLedger($db, $record, $invoiceId, $now);

                $db->table($this->table('payment_attempts'))->insert($this->attemptRow($record, $invoiceId, $now));

                if ($record->operation === 'WebhookReceived') {
                    $db->table($this->table('webhooks'))->insert($this->webhookRow($record, $now));
                }
            });
        } catch (Throwable) {
        }
    }

    /**
     * Whether the store already holds the charge outcome this record announces, so recording it again would count it twice.
     *
     * Looks for an attempt row with the fields {@see PaymentActivityRecord::repeats()} compares:
     * the same gateway, operation, status, transaction id and reference. Only a record that
     * {@see PaymentActivityRecord::identifiesCharge()} is looked up; any other record is always
     * appended.
     */
    private function alreadyRecorded(ConnectionInterface $db, PaymentActivityRecord $record): bool
    {
        if (! $record->identifiesCharge()) {
            return false;
        }

        return $db->table($this->table('payment_attempts'))
            ->where('gateway', $record->gateway->value)
            ->where('operation', $record->operation)
            ->where('status', $record->status?->value)
            ->where('transaction_id', $record->transactionId)
            ->where('reference', $record->reference)
            ->exists();
    }

    /**
     * The invoice a record folds into (by gateway + order reference), or null when there is none yet.
     *
     * Records without an order reference have no invoice.
     *
     * @return array<array-key, mixed>|null The invoice row's columns.
     */
    private function findInvoice(ConnectionInterface $db, PaymentActivityRecord $record): ?array
    {
        if (! filled($record->orderReference)) {
            return null;
        }

        $existing = $db->table($this->table('invoices'))
            ->where('gateway', $record->gateway->value)
            ->where('invoice_number', $record->orderReference)
            ->first();

        return blank($existing) ? null : (array) $existing;
    }

    /**
     * Fold a record into its invoice (by gateway + order reference), returning the invoice id.
     *
     * Records without an order reference are not grouped into an invoice. The invoice keeps the
     * amount the first record for its order carried ({@see firstAmount()}), turns paid when the
     * record took the payer's money ({@see takesMoney()}) and stays paid, and takes the record's
     * status and reference when it has them.
     *
     * @param  array<array-key, mixed>|null  $existing  The record's invoice row, or null when it has none yet ({@see findInvoice()}).
     */
    private function upsertInvoice(ConnectionInterface $db, PaymentActivityRecord $record, ?array $existing, Carbon $now): ?int
    {
        if (! filled($record->orderReference)) {
            return null;
        }

        $invoices = $db->table($this->table('invoices'));
        $paid = $this->takesMoney($record);

        if (filled($existing)) {
            $invoicePaid = ($existing['paid_status'] ?? null) === 'paid' || $paid;
            $status = $record->status?->value;

            $invoices->where('id', Value::int($existing['id']))->update([
                'reference_number' => $record->reference ?? $existing['reference_number'],
                'status' => $status ?? $existing['status'],
                'paid_status' => $invoicePaid ? 'paid' : 'unpaid',
                ...$this->firstAmount($record, $existing),
                'attempts_count' => Value::int($existing['attempts_count'] ?? 0) + 1,
                'last_activity_at' => $now,
                'updated_at' => $now,
            ]);

            return Value::int($existing['id']);
        }

        return (int) $invoices->insertGetId([
            'uid' => $this->uuid(),
            'gateway' => $record->gateway->value,
            'invoice_number' => $record->orderReference,
            'reference_number' => $record->reference,
            'status' => $record->status?->value,
            'paid_status' => $paid ? 'paid' : 'unpaid',
            'amount_minor' => $record->amountMinor,
            'currency' => $record->currency,
            'scale' => $record->scale,
            'test_mode' => true,
            'attempts_count' => 1,
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The amount columns an invoice update writes: the record's amount when the invoice has none yet, and nothing otherwise.
     *
     * An invoice's amount is the order's, set by the first record that carries one (a checkout
     * session, say, or the charge). A later capture may be only part of it, a refund only part of
     * what was taken, and an increment can make a capture larger, so none of them overwrites it.
     *
     * @param  array<array-key, mixed>  $existing  The record's invoice row.
     * @return array<string, int|string|null>
     */
    private function firstAmount(PaymentActivityRecord $record, array $existing): array
    {
        if (filled($existing['amount_minor'] ?? null) || blank($record->amountMinor)) {
            return [];
        }

        return [
            'amount_minor' => $record->amountMinor,
            'currency' => $record->currency,
            'scale' => $record->scale,
        ];
    }

    /**
     * Whether the record is a charge or capture that took the payer's money, so it puts a ledger row at Authorized or Captured and marks its order paid.
     *
     * Money taken is {@see PaymentActivityRecord::isPaid()}: the operation succeeded as Authorized
     * or Captured. Only a charge, a stored-credential charge, a wallet charge or a capture counts. A
     * webhook that reports a paid payment does not: the charge or capture it reports records the
     * money.
     */
    private function takesMoney(PaymentActivityRecord $record): bool
    {
        return $record->isPaid()
            && ($record->operation === 'PaymentCaptured' || in_array($record->operation, self::LEDGER_CHARGE_OPERATIONS, true));
    }

    /**
     * Whether the record is a void or reversal that succeeded, so it releases the ledger row of the transaction it names.
     *
     * A void or reversal still pending, or whose outcome the gateway did not give, releases nothing.
     */
    private function releasesPayment(PaymentActivityRecord $record): bool
    {
        return $record->success === true
            && in_array($record->operation, self::LEDGER_RELEASE_OPERATIONS, true)
            && in_array($record->status, [PaymentStatus::Voided, PaymentStatus::Reversed], true);
    }

    /**
     * Apply a record to the `payments` ledger: a charge or capture that took money, or a void or reversal that released it.
     *
     * Any other record (a refund, a webhook, a checkout session, a 3-D Secure leg, a decline, or
     * anything pending) leaves the ledger as it is. Runs before the record's own attempt row is
     * written, so a capture is compared only with the captures recorded before it
     * ({@see repeatsRecordedCapture()}).
     *
     * @param  int|null  $invoiceId  The record's invoice, given to a row that has none yet.
     */
    private function postToLedger(ConnectionInterface $db, PaymentActivityRecord $record, ?int $invoiceId, Carbon $now): void
    {
        if ($this->releasesPayment($record)) {
            $this->postRelease($db, $record, $invoiceId);

            return;
        }

        if (! $this->takesMoney($record)) {
            return;
        }

        if ($record->operation === 'PaymentCaptured') {
            $this->postCapture($db, $record, $invoiceId, $now);

            return;
        }

        $this->postCharge($db, $record, $invoiceId, $now);
    }

    /**
     * Write a charge that took money to the ledger row of its own transaction id.
     *
     * With no row yet, the charge opens one with its status and amount. A row still Authorized takes
     * the charge's status and amount, which leaves it as it was when the same charge is recorded
     * again. A row that has moved on (captured, voided or reversed) keeps what it has: the charge is
     * older news than what moved it.
     *
     * @param  int|null  $invoiceId  The record's invoice.
     */
    private function postCharge(ConnectionInterface $db, PaymentActivityRecord $record, ?int $invoiceId, Carbon $now): void
    {
        $payment = $this->findPayment($db, $record, $record->transactionId);

        if (blank($payment)) {
            $db->table($this->table('payments'))->insert($this->paymentRow($record, $record->transactionId, $record->status, $invoiceId, $now));

            return;
        }

        if (($payment['status'] ?? null) !== PaymentStatus::Authorized->value) {
            return;
        }

        $this->updatePayment($db, $payment, $invoiceId, [
            'status' => $record->status?->value,
            'amount_minor' => $record->amountMinor,
            'currency' => $record->currency,
            'scale' => $record->scale,
        ]);
    }

    /**
     * Write a capture that took money to the ledger row of the authorization it captures.
     *
     * The authorization is the record's `reference`. Its row moves to Captured, and its amount
     * becomes the total captured so far: the capture's amount when the row was not yet Captured
     * (it held the authorized amount), or the row's amount plus the capture's when it was. A row
     * that does not exist yet is opened under the authorization's id with the capture's amount. A
     * capture already recorded adds nothing ({@see repeatsRecordedCapture()}).
     *
     * @param  int|null  $invoiceId  The record's invoice.
     */
    private function postCapture(ConnectionInterface $db, PaymentActivityRecord $record, ?int $invoiceId, Carbon $now): void
    {
        if ($this->repeatsRecordedCapture($db, $record)) {
            return;
        }

        $payment = $this->findPayment($db, $record, $record->reference);

        if (blank($payment)) {
            $db->table($this->table('payments'))->insert($this->paymentRow($record, $record->reference, PaymentStatus::Captured, $invoiceId, $now));

            return;
        }

        $capturedBefore = ($payment['status'] ?? null) === PaymentStatus::Captured->value ? Value::int($payment['amount_minor'] ?? 0) : 0;

        $this->updatePayment($db, $payment, $invoiceId, [
            'status' => PaymentStatus::Captured->value,
            'amount_minor' => blank($record->amountMinor) ? $payment['amount_minor'] : $capturedBefore + $record->amountMinor,
            'currency' => $record->currency ?? $payment['currency'],
            'scale' => $record->scale ?? $payment['scale'],
        ]);
    }

    /**
     * Set the ledger row of the transaction a void or reversal released (the record's `reference`) to Voided or Reversed.
     *
     * The amount stays: it is what the authorization or sale held or took. A release of a
     * transaction the ledger has no row for opens none. Whether the release frees the row at all
     * is decided by {@see releasesRow()}.
     *
     * @param  int|null  $invoiceId  The record's invoice.
     */
    private function postRelease(ConnectionInterface $db, PaymentActivityRecord $record, ?int $invoiceId): void
    {
        $payment = $this->findPayment($db, $record, $record->reference);

        if (blank($payment) || ! $this->releasesRow($db, $record, $payment)) {
            return;
        }

        $this->updatePayment($db, $payment, $invoiceId, ['status' => $record->status?->value]);
    }

    /**
     * Whether a void or reversal released what its ledger row stands for.
     *
     * A row still Authorized is released by any successful void or reversal of it. The amount the
     * release names is not compared with the row's: several drivers release the whole hold whatever
     * amount is passed, and an increment never reaches the store, so the row's amount says nothing
     * reliable about how much was still held. A Captured row is released only by a void of a sale
     * captured in one step, which no successful capture references; when one does, the void or
     * reversal released what was left of the hold after a partial capture, and the captured money
     * was still taken. A reversal never releases a Captured row.
     *
     * Two cases read wrong, because the store sees only amounts and statuses. A void that cancels
     * a capture before it settles leaves the row Captured: the amounts cannot tell a cancelled
     * capture from what was left after a partial one. A capture answered Pending does not move the
     * row, so a release after one reads the whole hold Voided or Reversed, though that capture may
     * still take the money.
     *
     * @param  array<mixed>  $payment  The ledger row.
     */
    private function releasesRow(ConnectionInterface $db, PaymentActivityRecord $record, array $payment): bool
    {
        return match ($payment['status'] ?? null) {
            PaymentStatus::Authorized->value => true,
            PaymentStatus::Captured->value => $record->operation === 'PaymentVoided' && ! $this->hasRecordedCapture($db, $record, Value::string($payment['transaction_reference'] ?? '')),
            default => false,
        };
    }

    /**
     * Whether the store holds a successful capture of the given authorization or sale.
     *
     * A refused capture took no money, so it does not make a later void of the sale a release of
     * what was left after a capture. A capture answered Pending with `success` true does count: it
     * may still take the money, so the row is kept Captured.
     */
    private function hasRecordedCapture(ConnectionInterface $db, PaymentActivityRecord $record, string $transactionReference): bool
    {
        return $db->table($this->table('payment_attempts'))
            ->where('gateway', $record->gateway->value)
            ->where('operation', 'PaymentCaptured')
            ->where('reference', $transactionReference)
            ->where('success', true)
            ->exists();
    }

    /**
     * Whether `payment_attempts` already holds this capture, so adding its amount again would count it twice.
     *
     * It does when an attempt has the same gateway, operation, transaction id, authorization
     * (`reference`), status and amount. The amount is part of the match because some drivers answer
     * every partial capture of a hold with the hold's own id, and two such captures of different
     * amounts are two captures. Two captures of the same hold, answered with the same id and of the
     * same amount, cannot be told apart and count once. A capture with no transaction id is never
     * taken for a repeat.
     */
    private function repeatsRecordedCapture(ConnectionInterface $db, PaymentActivityRecord $record): bool
    {
        if (blank($record->transactionId)) {
            return false;
        }

        return $db->table($this->table('payment_attempts'))
            ->where('gateway', $record->gateway->value)
            ->where('operation', $record->operation)
            ->where('transaction_id', $record->transactionId)
            ->where('reference', $record->reference)
            ->where('status', $record->status?->value)
            ->where('amount_minor', $record->amountMinor)
            ->exists();
    }

    /**
     * The ledger row for a transaction id on the record's gateway, or null when there is none or the id is blank.
     *
     * A blank id names no transaction, so it never matches a row.
     *
     * @param  string|null  $transactionReference  The gateway's id for the authorization or sale.
     * @return array<array-key, mixed>|null The payment row's columns.
     */
    private function findPayment(ConnectionInterface $db, PaymentActivityRecord $record, ?string $transactionReference): ?array
    {
        if (blank($transactionReference)) {
            return null;
        }

        $payment = $db->table($this->table('payments'))
            ->where('gateway', $record->gateway->value)
            ->where('transaction_reference', $transactionReference)
            ->orderBy('id')
            ->first();

        return blank($payment) ? null : (array) $payment;
    }

    /**
     * Update a ledger row with the given values, linking it to the record's invoice when it has none yet.
     *
     * @param  array<array-key, mixed>  $payment  The payment row ({@see findPayment()}).
     * @param  int|null  $invoiceId  The record's invoice.
     * @param  array<string, mixed>  $values  The columns to set.
     */
    private function updatePayment(ConnectionInterface $db, array $payment, ?int $invoiceId, array $values): void
    {
        $db->table($this->table('payments'))->where('id', Value::int($payment['id']))->update([
            ...$values,
            'invoice_id' => $payment['invoice_id'] ?? $invoiceId,
        ]);
    }

    /**
     * The column values for one appended attempt row (the dashboard's activity feed).
     *
     * @return array<string, mixed>
     */
    private function attemptRow(PaymentActivityRecord $record, ?int $invoiceId, Carbon $now): array
    {
        return [
            'invoice_id' => $invoiceId,
            'gateway' => $record->gateway->value,
            'operation' => $record->operation,
            'status' => $record->status?->value,
            'success' => $record->success,
            'order_reference' => $record->orderReference,
            'transaction_id' => $record->transactionId,
            'reference' => $record->reference,
            'amount_minor' => $record->amountMinor,
            'currency' => $record->currency,
            'scale' => $record->scale,
            'recorded_at' => $record->recordedAt,
            'api_responses' => $this->apiResponses($record),
            'created_at' => $now,
        ];
    }

    /**
     * The column values for a new ledger row: an authorization or sale that took the payer's money.
     *
     * @param  string|null  $transactionReference  The gateway's id for the authorization or sale the row is keyed by.
     * @param  PaymentStatus|null  $status  The status the row opens with.
     * @param  int|null  $invoiceId  The record's invoice.
     * @return array<string, mixed>
     */
    private function paymentRow(PaymentActivityRecord $record, ?string $transactionReference, ?PaymentStatus $status, ?int $invoiceId, Carbon $now): array
    {
        return [
            'uid' => $this->uuid(),
            'invoice_id' => $invoiceId,
            'gateway' => $record->gateway->value,
            'method_type' => $record->operation,
            'transaction_reference' => $transactionReference,
            'status' => $status?->value,
            'amount_minor' => $record->amountMinor,
            'currency' => $record->currency,
            'scale' => $record->scale,
            'paid_at' => $record->recordedAt,
            'created_at' => $now,
        ];
    }

    /**
     * The column values for one received-webhook row.
     *
     * @return array<string, mixed>
     */
    private function webhookRow(PaymentActivityRecord $record, Carbon $now): array
    {
        return [
            'gateway' => $record->gateway->value,
            'event_type' => $record->reference,
            'transaction_id' => $record->transactionId,
            'status' => $record->status?->value,
            'verified' => $record->success,
            'recorded_at' => $record->recordedAt,
            'created_at' => $now,
        ];
    }

    /**
     * Encode the record's redacted API responses for the json column, or null when none.
     */
    private function apiResponses(PaymentActivityRecord $record): ?string
    {
        if ($record->apiResponses === []) {
            return null;
        }

        $encoded = json_encode(array_map(static fn (ApiResponse $e): array => $e->toArray(), $record->apiResponses));

        return $encoded === false ? null : $encoded;
    }

    /**
     * Generate a random RFC-4122 v4 UUID without pulling in an external dependency.
     */
    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0F) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Resolve the configured database connection (or the default when none is set).
     */
    private function connection(): ConnectionInterface
    {
        return $this->resolver->connection($this->connection);
    }

    /**
     * Prefix a bare table name with the configured store prefix.
     */
    private function table(string $name): string
    {
        return $this->prefix.$name;
    }
}
