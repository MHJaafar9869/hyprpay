<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\Result\PaymentActivityRecord;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\PruneActivityInDatabase;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\RecordActivityToDatabase;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentActivityFromDatabase;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\Events\RecordingPaymentEventListener;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\EventDispatchingGateway;
use Hyprpay\Payments\Infrastructure\Gateway\Tamara\TamaraGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;

/**
 * Build a database-backed record action + read query over a fresh in-memory SQLite store.
 *
 * @return array{0: RecordActivityToDatabase, 1: RecentActivityFromDatabase, 2: ConnectionInterface}
 */
function databaseActivityStore(): array
{
    $capsule = new Capsule;
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'default');

    $schema = $capsule->getConnection('default')->getSchemaBuilder();

    $schema->create('hyprpay_invoices', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->char('uid', 36);
        $table->string('gateway', 40);
        $table->string('invoice_number', 191)->nullable();
        $table->string('reference_number', 191)->nullable();
        $table->string('status', 40)->nullable();
        $table->string('paid_status', 20)->nullable();
        $table->bigInteger('amount_minor')->nullable();
        $table->string('currency', 3)->nullable();
        $table->unsignedTinyInteger('scale')->nullable();
        $table->boolean('test_mode')->default(true);
        $table->unsignedInteger('attempts_count')->default(0);
        $table->timestamp('last_activity_at')->nullable();
        $table->timestamps();
        $table->unique(['gateway', 'invoice_number']);
    });

    $schema->create('hyprpay_payments', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->char('uid', 36);
        $table->unsignedBigInteger('invoice_id')->nullable();
        $table->string('gateway', 40);
        $table->string('method_type', 80)->nullable();
        $table->string('transaction_reference', 191)->nullable();
        $table->string('status', 40)->nullable();
        $table->bigInteger('amount_minor')->nullable();
        $table->string('currency', 3)->nullable();
        $table->unsignedTinyInteger('scale')->nullable();
        $table->string('paid_at', 40)->nullable();
        $table->timestamp('created_at')->nullable();
    });

    $schema->create('hyprpay_payment_attempts', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->unsignedBigInteger('invoice_id')->nullable();
        $table->string('gateway', 40);
        $table->string('operation', 80);
        $table->string('status', 40)->nullable();
        $table->boolean('success')->nullable();
        $table->string('reason_code', 60)->nullable();
        $table->string('message', 500)->nullable();
        $table->string('order_reference', 191)->nullable();
        $table->string('transaction_id', 191)->nullable();
        $table->string('reference', 191)->nullable();
        $table->bigInteger('amount_minor')->nullable();
        $table->string('currency', 3)->nullable();
        $table->unsignedTinyInteger('scale')->nullable();
        $table->string('recorded_at', 40);
        $table->json('api_responses')->nullable();
        $table->timestamp('created_at')->nullable();
    });

    $schema->create('hyprpay_webhooks', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('gateway', 40);
        $table->string('event_type', 120)->nullable();
        $table->string('transaction_id', 191)->nullable();
        $table->string('status', 40)->nullable();
        $table->boolean('verified')->nullable();
        $table->string('recorded_at', 40);
        $table->timestamp('created_at')->nullable();
    });

    $manager = $capsule->getDatabaseManager();

    return [
        new RecordActivityToDatabase($manager, 'default', 'hyprpay_'),
        new RecentActivityFromDatabase($manager, 'default', 'hyprpay_'),
        $capsule->getConnection('default'),
        new PruneActivityInDatabase($manager, 'default', 'hyprpay_'),
    ];
}

/**
 * Build an activity record identified by its transaction id, order, status, and operation.
 */
function dbRecord(string $transactionId, ?string $orderReference = 'ORD', PaymentStatus $status = PaymentStatus::Captured, string $operation = 'PaymentCaptured'): PaymentActivityRecord
{
    return PaymentActivityRecord::make($operation, GatewayName::Fawry, $status, $status->isSuccessful(), $orderReference, $transactionId, 'ref', null, '2026-08-24T00:00:00+00:00');
}

it('persists attempts and reads them back newest first', function (): void {
    [$write, $read] = databaseActivityStore();
    $write->record(dbRecord('a'));
    $write->record(dbRecord('b'));

    $recent = $read->recent(10);

    expect($recent)->toHaveCount(2)
        ->and($recent[0]->transactionId)->toBe('b')
        ->and($recent[1]->transactionId)->toBe('a');
});

it('groups attempts under one invoice per order reference and counts them', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbRecord('a', 'ORD-1'));
    $write->record(dbRecord('b', 'ORD-1'));
    $write->record(dbRecord('c', 'ORD-2'));

    $invoices = $connection->table('hyprpay_invoices')->orderBy('invoice_number')->get();

    expect($invoices)->toHaveCount(2)
        ->and((int) $invoices[0]->attempts_count)->toBe(2)
        ->and($invoices[0]->paid_status)->toBe('paid')
        ->and((int) $invoices[1]->attempts_count)->toBe(1);
});

it('records a payment only for successful outcomes', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbRecord('ok-1', 'ORD-1', PaymentStatus::Captured, 'PaymentCharged'));
    $write->record(dbRecord('ok-2', 'ORD-2', PaymentStatus::Captured, 'PaymentCharged'));
    $write->record(dbRecord('no-1', 'ORD-3', PaymentStatus::Declined, 'PaymentCharged'));

    expect($connection->table('hyprpay_payments')->count())->toBe(2)
        ->and($connection->table('hyprpay_payment_attempts')->count())->toBe(3)
        ->and($connection->table('hyprpay_invoices')->where('paid_status', 'unpaid')->count())->toBe(1);
});

it('captures webhook events in their own table without an invoice', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbRecord('txn', null, PaymentStatus::Captured, 'WebhookReceived'));

    expect($connection->table('hyprpay_webhooks')->count())->toBe(1)
        ->and($connection->table('hyprpay_invoices')->count())->toBe(0);
});

it('honours the read limit', function (): void {
    [$write, $read] = databaseActivityStore();
    $write->record(dbRecord('a'));
    $write->record(dbRecord('b'));
    $write->record(dbRecord('c'));

    expect($read->recent(2))->toHaveCount(2);
});

it('returns a reference lifecycle oldest first, by order or transaction id', function (): void {
    [$write, $read] = databaseActivityStore();
    $write->record(dbRecord('t1', 'ORD-1', PaymentStatus::Declined, 'PaymentCharged'));
    $write->record(dbRecord('t2', 'ORD-1', PaymentStatus::Captured));
    $write->record(dbRecord('t3', 'ORD-2'));

    $byOrder = $read->lifecycle('ORD-1');
    expect($byOrder)->toHaveCount(2)
        ->and($byOrder[0]->transactionId)->toBe('t1')
        ->and($byOrder[1]->transactionId)->toBe('t2');

    expect($read->lifecycle('t3'))->toHaveCount(1)
        ->and($read->lifecycle('t3')[0]->transactionId)->toBe('t3');
});

it('stamps each attempt with a monotonic sequence the feed can poll from', function (): void {
    [$write, $read] = databaseActivityStore();
    $write->record(dbRecord('a'));
    $write->record(dbRecord('b'));

    $recent = $read->recent(10);

    expect($recent[0]->sequence)->toBeInt()
        ->and($recent[1]->sequence)->toBeInt()
        ->and($recent[0]->sequence)->toBeGreaterThan($recent[1]->sequence);
});

it('returns only what landed after the cursor', function (): void {
    [$write, $read] = databaseActivityStore();
    $write->record(dbRecord('a'));
    $write->record(dbRecord('b'));

    $cursor = $read->recent(10)[0]->sequence;

    expect($read->recent(10, $cursor))->toBe([]);

    $write->record(dbRecord('c'));

    $fresh = $read->recent(10, $cursor);

    expect($fresh)->toHaveCount(1)
        ->and($fresh[0]->transactionId)->toBe('c');
});

it('prunes activity older than the cutoff and leaves the rest', function (): void {
    [$write, $read, $connection, $prune] = databaseActivityStore();
    $write->record(dbRecord('old'));
    $write->record(dbRecord('new', 'ORD-2'));

    $connection->table('hyprpay_payment_attempts')
        ->where('transaction_id', 'old')
        ->update(['recorded_at' => '2020-01-01T00:00:00+00:00']);

    $pruned = $prune->prune(new DateTimeImmutable('2021-01-01T00:00:00+00:00'));

    expect($pruned)->toBeGreaterThan(0)
        ->and(array_map(static fn (PaymentActivityRecord $r): ?string => $r->transactionId, $read->recent(10)))->toBe(['new']);
});

it('prunes nothing when everything is inside the window', function (): void {
    [$write, $read, , $prune] = databaseActivityStore();
    $write->record(dbRecord('keep'));

    expect($prune->prune(new DateTimeImmutable('2000-01-01T00:00:00+00:00')))->toBe(0)
        ->and($read->recent(10))->toHaveCount(1);
});

/**
 * A charge on the given order whose outcome the gateway did not give: Pending, but not successful.
 */
function dbUnknownOutcomeRecord(string $transactionId, string $orderReference): PaymentActivityRecord
{
    return PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, PaymentStatus::Pending, false, $orderReference, $transactionId, null, null, '2026-08-24T00:00:00+00:00');
}

it('records no payment and leaves the order unpaid when the outcome is unknown', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbUnknownOutcomeRecord('t1', 'ORD-U'));

    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-U')->first();

    expect($connection->table('hyprpay_payments')->count())->toBe(0)
        ->and($invoice?->paid_status)->toBe('unpaid')
        ->and($invoice?->status)->toBe('pending');
});

it('settles an order whose outcome was unknown by the definite result that follows', function (PaymentStatus $definite, string $paidStatus, int $payments): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbUnknownOutcomeRecord('t1', 'ORD-U'));
    $write->record(PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, $definite, $definite->isSuccessful(), 'ORD-U', 't1', null, null, '2026-08-24T00:01:00+00:00'));

    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-U')->first();

    expect($invoice?->paid_status)->toBe($paidStatus)
        ->and($invoice?->status)->toBe($definite->value)
        ->and((int) $invoice?->attempts_count)->toBe(2)
        ->and($connection->table('hyprpay_payments')->count())->toBe($payments);
})->with([
    'an authorization' => [PaymentStatus::Authorized, 'paid', 1],
    'a decline' => [PaymentStatus::Declined, 'unpaid', 0],
]);

it('records no payment and leaves the order unpaid for a pending step that succeeded', function (string $operation): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(PaymentActivityRecord::make($operation, GatewayName::CybersourceUnifiedCheckout, PaymentStatus::Pending, true, 'ORD-P', 'auth_1', null, null, '2026-08-24T00:00:00+00:00'));

    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-P')->first();

    expect($connection->table('hyprpay_payments')->count())->toBe(0)
        ->and($invoice?->paid_status)->toBe('unpaid')
        ->and($invoice?->status)->toBe('pending');
})->with([
    'a 3-D Secure enrolment' => ['PayerAuthenticationEnrolled'],
    'a 3-D Secure validation' => ['PayerAuthenticationValidated'],
    'a redirect charge waiting on the payer' => ['PaymentCharged'],
]);

it('records no payment for a verified webhook that reports a payment still pending', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(PaymentActivityRecord::make('WebhookReceived', GatewayName::Fawry, PaymentStatus::Pending, true, null, 'txn_1', 'payment.updated', null, '2026-08-24T00:00:00+00:00'));

    expect($connection->table('hyprpay_payments')->count())->toBe(0)
        ->and($connection->table('hyprpay_webhooks')->count())->toBe(1);
});

it('records no payment for a verified webhook that reports a payment taken', function (PaymentStatus $status): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(PaymentActivityRecord::make('WebhookReceived', GatewayName::Fawry, $status, true, null, 'txn_1', 'payment.updated', null, '2026-08-24T00:00:00+00:00'));

    expect($connection->table('hyprpay_payments')->count())->toBe(0)
        ->and($connection->table('hyprpay_webhooks')->count())->toBe(1);
})->with([
    'an authorization' => [PaymentStatus::Authorized],
    'a capture' => [PaymentStatus::Captured],
]);

it('records a payment and marks the order paid for an outcome that took money', function (PaymentStatus $status): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbRecord('t1', 'ORD-M', $status, 'PaymentCharged'));

    expect($connection->table('hyprpay_payments')->count())->toBe(1)
        ->and($connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-M')->first()?->paid_status)->toBe('paid');
})->with([
    'an authorization' => [PaymentStatus::Authorized],
    'a capture' => [PaymentStatus::Captured],
]);

/**
 * Build a CyberSource activity record from its operation, outcome, ids and amount in US cents.
 */
function dbLedgerRecord(string $operation, PaymentStatus $status, ?string $transactionId, ?string $reference, ?int $amountMinor, ?string $orderReference = 'ORD-L', bool $success = true): PaymentActivityRecord
{
    $money = is_int($amountMinor) ? Money::minor($amountMinor, 'USD') : null;

    return PaymentActivityRecord::make($operation, GatewayName::CybersourceUnifiedCheckout, $status, $success, $orderReference, $transactionId, $reference, $money, '2026-08-24T00:00:00+00:00');
}

/**
 * Each ledger row as "transaction reference, status, amount in minor units", oldest first.
 *
 * @return list<string>
 */
function dbLedger(ConnectionInterface $connection): array
{
    return array_values(array_map(
        static fn (object $row): string => "{$row->transaction_reference} {$row->status} {$row->amount_minor}",
        $connection->table('hyprpay_payments')->orderBy('id')->get()->all(),
    ));
}

/**
 * The invoice of an order as "status, paid status, amount in minor units", or null when the order has none.
 */
function dbInvoice(ConnectionInterface $connection, string $orderReference = 'ORD-L'): ?string
{
    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', $orderReference)->first();

    return $invoice === null ? null : "{$invoice->status} {$invoice->paid_status} {$invoice->amount_minor}";
}

it('leaves the payment and the order amount as they were after a refund', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 10000));
    $write->record(dbLedgerRecord('PaymentRefunded', PaymentStatus::Refunded, 'rf_1', 'cap_1', 3000));
    $write->record(dbLedgerRecord('PaymentRefunded', PaymentStatus::Refunded, 'rf_2', 'auth_1', 2000));

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and(dbInvoice($connection))->toBe('refunded paid 10000');
});

it('marks the payment a void or reversal released and keeps a paid order paid', function (string $operation, PaymentStatus $status): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord($operation, $status, 'rel_1', 'auth_1', null));

    expect(dbLedger($connection))->toBe(["auth_1 {$status->value} 10000"])
        ->and(dbInvoice($connection))->toBe("{$status->value} paid 10000");
})->with([
    'a void' => ['PaymentVoided', PaymentStatus::Voided],
    'a reversal' => ['AuthorizationReversed', PaymentStatus::Reversed],
]);

it('keeps a voided hold and a later capture of another authorization on the same order apart', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'auth_1', null));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_2', 'auth_2', 7000));

    expect(dbLedger($connection))->toBe(['auth_1 voided 10000', 'auth_2 captured 7000'])
        ->and(dbInvoice($connection))->toBe('captured paid 10000');
});

it('records the amount captured, not the amount authorized', function (int $captured): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', $captured));

    expect(dbLedger($connection))->toBe(["auth_1 captured {$captured}"])
        ->and((int) $connection->table('hyprpay_payments')->sum('amount_minor'))->toBe($captured)
        ->and(dbInvoice($connection))->toBe('captured paid 10000');
})->with([
    'a hold incremented and captured for more' => [15000],
    'a final capture below the hold' => [6000],
    'a capture in full' => [10000],
]);

it('records one captured payment for a hosted checkout captured in two parts', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(PaymentActivityRecord::make('CheckoutSessionCreated', GatewayName::CybersourceUnifiedCheckout, null, null, 'ORD-L', 'sess_1', null, Money::minor(10000, 'USD'), '2026-08-24T00:00:00+00:00'));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 6000));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_2', 'auth_1', 4000));

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and(dbInvoice($connection))->toBe('captured paid 10000');
});

it('records one captured payment for a hold captured after a verified webhook reported it', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(PaymentActivityRecord::make('CheckoutSessionCreated', GatewayName::CybersourceUnifiedCheckout, null, null, 'ORD-L', 'sess_1', null, Money::minor(10000, 'USD'), '2026-08-24T00:00:00+00:00'));
    $write->record(dbLedgerRecord('WebhookReceived', PaymentStatus::Authorized, 'auth_1', 'payments.payments.accept', null, null));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 10000));
    $write->record(dbLedgerRecord('WebhookReceived', PaymentStatus::Captured, 'cap_1', 'payments.captures.accept', null, null));

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and($connection->table('hyprpay_webhooks')->count())->toBe(2)
        ->and(dbInvoice($connection))->toBe('captured paid 10000');
});

it('records one captured payment for a Tamara order captured after its authorised webhook', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $http = (new FakeHttpClient)
        ->queueJson(['order_id' => 'tam_1', 'checkout_id' => 'chk_1', 'checkout_url' => 'https://checkout.tamara.co/c/chk_1', 'status' => 'new'])
        ->queueJson(['order_id' => 'tam_1', 'capture_id' => 'cap_1', 'status' => 'fully_captured']);
    $events = new RecordingEventDispatcher;
    $gateway = new EventDispatchingGateway(new TamaraGateway(testCredentials(['host' => 'api-sandbox.tamara.co']), $http), $events);

    $gateway->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(10000, 'SAR'), orderReference: 'ORD-T', returnUrl: 'https://shop.test/return'));
    $gateway->verifyWebhook((string) json_encode(['event_type' => 'order_authorised', 'order_id' => 'tam_1', 'order_status' => 'authorised']), ['Authorization' => (string) testCredentials()->webhookSecret]);
    $gateway->capture(new CaptureRequest(transactionId: 'tam_1', money: Money::minor(10000, 'SAR'), orderReference: 'ORD-T'));

    $listener = new RecordingPaymentEventListener($write);

    foreach ($events->dispatched() as $event) {
        $listener->handle($event);
    }

    expect($connection->table('hyprpay_webhooks')->value('status'))->toBe('authorized')
        ->and(dbLedger($connection))->toBe(['tam_1 captured 10000'])
        ->and(dbInvoice($connection, 'ORD-T'))->toBe('captured paid 10000');
});

it('records one captured payment for a capture recorded before its authorization', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 10000));
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000']);
});

it('leaves the payment as it was when the same event is recorded again', function (string $operation, PaymentStatus $status, string $transactionId, ?string $reference, ?int $amount, string $ledger, int $attempts): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord($operation, $status, $transactionId, $reference, $amount));
    $write->record(dbLedgerRecord($operation, $status, $transactionId, $reference, $amount));

    expect(dbLedger($connection))->toBe([$ledger])
        ->and($connection->table('hyprpay_payment_attempts')->count())->toBe($attempts);
})->with([
    'a charge' => ['PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000, 'auth_1 authorized 10000', 1],
    'a capture' => ['PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 6000, 'auth_1 captured 6000', 3],
    'a void' => ['PaymentVoided', PaymentStatus::Voided, 'void_1', 'auth_1', null, 'auth_1 voided 10000', 3],
]);

it('adds up partial captures a driver answers with the id of the hold they capture', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'auth_1', 'auth_1', 6000));
    $write->record(dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'auth_1', 'auth_1', 4000));

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000']);
});

it('leaves the payment as it was for a capture, void or reversal whose outcome is unknown', function (string $operation): void {
    [$write, , $connection] = databaseActivityStore();
    $write->record(dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000));
    $write->record(dbLedgerRecord($operation, PaymentStatus::Pending, 'x_1', 'auth_1', 10000, 'ORD-L', false));

    expect(dbLedger($connection))->toBe(['auth_1 authorized 10000'])
        ->and(dbInvoice($connection))->toBe('pending paid 10000');
})->with([
    'a capture' => ['PaymentCaptured'],
    'a void' => ['PaymentVoided'],
    'a reversal' => ['AuthorizationReversed'],
]);

it('marks an order paid from a CyberSource capture alone', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $http = (new FakeHttpClient)->queueJson(['id' => 'cap_1', 'status' => 'PENDING'], 201);
    $events = new RecordingEventDispatcher;
    $gateway = new EventDispatchingGateway(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http), $events);

    $listener = new RecordingPaymentEventListener($write);

    $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(2500, 'USD'), orderReference: 'ORD-C'));

    foreach ($events->dispatched() as $event) {
        $listener->handle($event);
    }

    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-C')->first();

    expect($events->count())->toBe(1)
        ->and($invoice?->paid_status)->toBe('paid')
        ->and($invoice?->status)->toBe('captured')
        ->and($connection->table('hyprpay_payments')->count())->toBe(1);
});

/**
 * Run calls through a CyberSource gateway over the given fake client and record every event they dispatch.
 *
 * @param  Closure(EventDispatchingGateway): void  $calls
 */
function dbRecordCybersourceCalls(RecordActivityToDatabase $write, FakeHttpClient $http, Closure $calls): void
{
    $events = new RecordingEventDispatcher;
    $calls(new EventDispatchingGateway(new CybersourceUnifiedCheckoutGateway(testCredentials(), $http), $events));

    $listener = new RecordingPaymentEventListener($write);

    foreach ($events->dispatched() as $event) {
        $listener->handle($event);
    }
}

it('records one payment for an authorization captured in two parts', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $http = (new FakeHttpClient)
        ->queueJson(['id' => 'auth_1', 'status' => 'AUTHORIZED'], 201)
        ->queueJson(['id' => 'cap_1', 'status' => 'PENDING'], 201)
        ->queueJson(['id' => 'cap_2', 'status' => 'PENDING'], 201);

    dbRecordCybersourceCalls($write, $http, static function (EventDispatchingGateway $gateway): void {
        $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(10000, 'USD'), capture: false, orderReference: 'ORD-A'));
        $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(6000, 'USD'), orderReference: 'ORD-A', idempotencyKey: 'c1'));
        $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(4000, 'USD'), orderReference: 'ORD-A', idempotencyKey: 'c2'));
    });

    $invoice = $connection->table('hyprpay_invoices')->where('invoice_number', 'ORD-A')->first();

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and((int) $connection->table('hyprpay_payments')->sum('amount_minor'))->toBe(10000)
        ->and($invoice?->paid_status)->toBe('paid')
        ->and($invoice?->status)->toBe('captured')
        ->and((int) $invoice?->amount_minor)->toBe(10000)
        ->and((int) $invoice?->attempts_count)->toBe(3)
        ->and($connection->table('hyprpay_payment_attempts')->count())->toBe(3);
});

it('records no second payment for a capture of a recorded authorization sent without an order reference', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $http = (new FakeHttpClient)
        ->queueJson(['id' => 'auth_1', 'status' => 'AUTHORIZED'], 201)
        ->queueJson(['id' => 'cap_1', 'status' => 'PENDING'], 201);

    dbRecordCybersourceCalls($write, $http, static function (EventDispatchingGateway $gateway): void {
        $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(10000, 'USD'), capture: false, orderReference: 'ORD-A'));
        $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(10000, 'USD'), idempotencyKey: 'c1'));
    });

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and($connection->table('hyprpay_payments')->value('invoice_id'))->not->toBeNull();
});

it('records one captured payment for the partial captures of a hold the store never saw authorized', function (): void {
    [$write, , $connection] = databaseActivityStore();
    $http = (new FakeHttpClient)
        ->queueJson(['id' => 'cap_1', 'status' => 'PENDING'], 201)
        ->queueJson(['id' => 'cap_2', 'status' => 'PENDING'], 201);

    dbRecordCybersourceCalls($write, $http, static function (EventDispatchingGateway $gateway): void {
        $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(6000, 'USD'), orderReference: 'ORD-H', idempotencyKey: 'c1'));
        $gateway->capture(new CaptureRequest(transactionId: 'auth_1', money: Money::minor(4000, 'USD'), orderReference: 'ORD-H', idempotencyKey: 'c2'));
    });

    expect(dbLedger($connection))->toBe(['auth_1 captured 10000'])
        ->and(dbInvoice($connection, 'ORD-H'))->toBe('captured paid 6000');
});

it('records a hosted fields charge once, however often a failing listener makes the checkout dispatch it again', function (HttpResponse $answer, string $operation, int $payments): void {
    [$write, , $connection] = databaseActivityStore();
    $checkout = hostedFieldsCheckoutRecordingTo($write, (new FakeHttpClient)->queue($answer));
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    foreach (range(1, 3) as $ignored) {
        $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    }

    $delivered = $checkout->announceOwed($session);
    $attempts = $connection->table('hyprpay_payment_attempts')->get();

    expect($delivered)->toBe(0)
        ->and($attempts)->toHaveCount(1)
        ->and($attempts[0]->operation)->toBe($operation)
        ->and($attempts[0]->reference)->toBe('session-1')
        ->and($connection->table('hyprpay_payments')->count())->toBe($payments)
        ->and((int) $connection->table('hyprpay_invoices')->value('attempts_count'))->toBe(1);
})->with([
    'an authorized charge' => [fn (): HttpResponse => new HttpResponse(201, (string) json_encode(['id' => 'txn-1', 'status' => 'AUTHORIZED'])), 'PaymentCharged', 1],
    'a charge the gateway gave no outcome for, with no transaction id' => [fn (): HttpResponse => new HttpResponse(504, ''), 'PaymentCharged', 0],
    'a charge refused with an error' => [fn (): HttpResponse => new HttpResponse(400, (string) json_encode(['status' => 'INVALID_REQUEST', 'reason' => 'MISSING_FIELD'])), 'HostedFieldsCharged', 0],
]);

it('records a repeated charge outcome once, but every other repeated record', function (PaymentActivityRecord $record, int $attempts, int $payments): void {
    [$write, , $connection] = databaseActivityStore();

    $write->record($record);
    $write->record($record);

    expect($connection->table('hyprpay_payment_attempts')->count())->toBe($attempts)
        ->and($connection->table('hyprpay_payments')->count())->toBe($payments);
})->with([
    'a charge with a transaction id' => [fn (): PaymentActivityRecord => dbRecord('t1', 'ORD-1', PaymentStatus::Captured, 'PaymentCharged'), 1, 1],
    'a charge known only by its merchant transaction id' => [fn (): PaymentActivityRecord => PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, PaymentStatus::Pending, false, 'ORD-1', null, 'session-1', null, '2026-08-24T00:00:00+00:00'), 1, 0],
    'a charge with neither id' => [fn (): PaymentActivityRecord => PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, PaymentStatus::Declined, false, 'ORD-1', null, null, null, '2026-08-24T00:00:00+00:00'), 2, 0],
    'a capture' => [fn (): PaymentActivityRecord => dbRecord('c1', 'ORD-1', PaymentStatus::Captured, 'PaymentCaptured'), 2, 1],
    'a webhook' => [fn (): PaymentActivityRecord => dbRecord('w1', null, PaymentStatus::Captured, 'WebhookReceived'), 2, 0],
]);

it('marks a ledger row released only when a successful release can have freed it', function (array $records, string $ledger): void {
    [$write, , $connection] = databaseActivityStore();

    foreach ($records as $record) {
        $write->record($record);
    }

    expect(dbLedger($connection))->toBe([$ledger]);
})->with([
    'a hold reversed in full' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('AuthorizationReversed', PaymentStatus::Reversed, 'rev_1', 'auth_1', 10000),
    ], 'auth_1 reversed 10000'],
    'a hold voided with no amount given' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'auth_1', null),
    ], 'auth_1 voided 10000'],
    'a hold reversed for less than it holds, as drivers that release the whole hold are asked to' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('AuthorizationReversed', PaymentStatus::Reversed, 'rev_1', 'auth_1', 4000),
    ], 'auth_1 reversed 10000'],
    'the rest of a partly captured hold reversed' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 6000),
        dbLedgerRecord('AuthorizationReversed', PaymentStatus::Reversed, 'rev_1', 'auth_1', 4000),
    ], 'auth_1 captured 6000'],
    'the rest of a partly captured hold voided' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('PaymentCaptured', PaymentStatus::Captured, 'cap_1', 'auth_1', 6000),
        dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'auth_1', null),
    ], 'auth_1 captured 6000'],
    'a sale captured in one step and voided' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Captured, 'sale_1', null, 10000),
        dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'sale_1', null),
    ], 'sale_1 voided 10000'],
    'a sale voided after a capture call on it was refused' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Captured, 'sale_1', null, 10000),
        dbLedgerRecord('PaymentCaptured', PaymentStatus::Failed, 'cap_1', 'sale_1', 10000, success: false),
        dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'sale_1', null),
    ], 'sale_1 voided 10000'],
    'a sale captured in one step and reversed' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Captured, 'sale_1', null, 10000),
        dbLedgerRecord('AuthorizationReversed', PaymentStatus::Reversed, 'rev_1', 'sale_1', null),
    ], 'sale_1 captured 10000'],
    'a hold whose void was answered voided but not successful' => [fn (): array => [
        dbLedgerRecord('PaymentCharged', PaymentStatus::Authorized, 'auth_1', null, 10000),
        dbLedgerRecord('PaymentVoided', PaymentStatus::Voided, 'void_1', 'auth_1', null, success: false),
    ], 'auth_1 authorized 10000'],
]);
