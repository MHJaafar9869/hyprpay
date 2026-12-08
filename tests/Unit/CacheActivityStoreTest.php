<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Result\PaymentActivityRecord;
use Hyprpay\Payments\Infrastructure\Dashboard\Actions\RecordActivityToCache;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentActivityFromCache;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Build a cache factory over a single shared in-memory array store.
 */
function cacheFactory(): Factory
{
    $store = new Repository(new ArrayStore);

    return new class($store) implements Factory
    {
        public function __construct(private readonly CacheRepository $store) {}

        public function store($name = null): CacheRepository
        {
            return $this->store;
        }
    };
}

/**
 * Build a minimal activity record identified by its transaction id.
 */
function activityRecord(string $id): PaymentActivityRecord
{
    return PaymentActivityRecord::make('PaymentCharged', GatewayName::Fawry, null, true, 'ORD', $id, null, null, '2026-08-24T00:00:00+00:00');
}

/**
 * @param  list<PaymentActivityRecord>  $records
 * @return list<string|null>
 */
function transactionIds(array $records): array
{
    return array_map(static fn (PaymentActivityRecord $r): ?string => $r->transactionId, $records);
}

it('reads recorded activity newest first', function (): void {
    $factory = cacheFactory();
    $write = new RecordActivityToCache($factory, null, 'hyprpay:test', 10);
    $read = new RecentActivityFromCache($factory, null, 'hyprpay:test');

    $write->record(activityRecord('a'));
    $write->record(activityRecord('b'));

    expect(transactionIds($read->recent(10)))->toBe(['b', 'a']);
});

it('caps the buffer at the configured limit, dropping the oldest', function (): void {
    $factory = cacheFactory();
    $write = new RecordActivityToCache($factory, null, 'hyprpay:test', 2);
    $read = new RecentActivityFromCache($factory, null, 'hyprpay:test');

    $write->record(activityRecord('a'));
    $write->record(activityRecord('b'));
    $write->record(activityRecord('c'));

    expect(transactionIds($read->recent(10)))->toBe(['c', 'b']);
});

it('honours the read limit independently of the buffer size', function (): void {
    $factory = cacheFactory();
    $write = new RecordActivityToCache($factory, null, 'hyprpay:test', 10);
    $read = new RecentActivityFromCache($factory, null, 'hyprpay:test');

    $write->record(activityRecord('a'));
    $write->record(activityRecord('b'));
    $write->record(activityRecord('c'));

    expect($read->recent(2))->toHaveCount(2);
});

it('records a hosted fields charge once, however often a failing listener makes the checkout dispatch it again', function (): void {
    $factory = cacheFactory();
    $write = new RecordActivityToCache($factory, null, 'hyprpay:test', 10);
    $checkout = hostedFieldsCheckoutRecordingTo($write, (new FakeHttpClient)->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']));
    $session = hostedFieldsSession(['requirePayerAuth' => false]);

    foreach (range(1, 3) as $ignored) {
        $checkout->pay($session, fakeJwt(['jti' => 'card-1']));
    }

    $recent = (new RecentActivityFromCache($factory, null, 'hyprpay:test'))->recent(10);

    expect($recent)->toHaveCount(1)
        ->and($recent[0]->operation)->toBe('PaymentCharged')
        ->and($recent[0]->transactionId)->toBe('txn-1')
        ->and($recent[0]->isPaid())->toBeTrue();
});

it('records a repeated charge outcome once, but a repeated record of another operation each time', function (string $operation, int $expected): void {
    $factory = cacheFactory();
    $write = new RecordActivityToCache($factory, null, 'hyprpay:test', 10);
    $record = PaymentActivityRecord::make($operation, GatewayName::Fawry, PaymentStatus::Captured, true, 'ORD', 'a', null, null, '2026-08-24T00:00:00+00:00');

    $write->record($record);
    $write->record($record);

    expect((new RecentActivityFromCache($factory, null, 'hyprpay:test'))->recent(10))->toHaveCount($expected);
})->with([
    'a charge' => ['PaymentCharged', 1],
    'a capture' => ['PaymentCaptured', 2],
]);
