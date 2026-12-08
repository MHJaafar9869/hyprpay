<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Dashboard\Actions;

use Hyprpay\Payments\Domain\Contract\RecordsPaymentActivity;
use Hyprpay\Payments\Domain\Result\PaymentActivityRecord;
use Hyprpay\Payments\Infrastructure\Dashboard\Queries\RecentActivityFromCache;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;

/**
 * Record action backed by a bounded ring buffer in the cache.
 *
 * Keeps only the most recent `limit` records under a single cache key — no database and no
 * migration. New records are prepended and the tail beyond `limit` is dropped, so the
 * paired {@see RecentActivityFromCache}
 * read already returns newest-first. Only PII-safe fields are stored, serialised to primitives.
 *
 * A record that repeats a charge outcome still in the buffer
 * ({@see PaymentActivityRecord::repeats()}) is not recorded again, so a charge event dispatched
 * twice for the same charge shows once. Only the records still in the buffer are compared: a
 * repeat of one already pushed out past the limit is recorded again.
 */
final readonly class RecordActivityToCache implements RecordsPaymentActivity
{
    /**
     * @param  CacheFactory  $cache  Resolves the cache store the buffer lives in.
     * @param  string|null  $store  Cache store name to use, or null for the default store.
     * @param  string  $key  Cache key the ring buffer is stored under.
     * @param  int  $limit  Maximum number of records retained in the buffer.
     */
    public function __construct(
        private CacheFactory $cache,
        private ?string $store,
        private string $key,
        private int $limit,
    ) {}

    public function record(PaymentActivityRecord $record): void
    {
        $stored = $this->store()->get($this->key, []);
        $rows = is_array($stored) ? array_values(array_filter($stored, is_array(...))) : [];

        if ($this->holds($rows, $record)) {
            return;
        }

        array_unshift($rows, $record->toArray());

        $this->store()->forever($this->key, array_slice($rows, 0, max(1, $this->limit)));
    }

    /**
     * Whether the buffer already holds the charge outcome this record announces ({@see PaymentActivityRecord::repeats()}).
     *
     * @param  list<array<array-key, mixed>>  $rows  The buffered records, as stored.
     */
    private function holds(array $rows, PaymentActivityRecord $record): bool
    {
        if (! $record->identifiesCharge()) {
            return false;
        }

        foreach ($rows as $row) {
            $stored = PaymentActivityRecord::fromArray($row);

            if ($stored instanceof PaymentActivityRecord && $record->repeats($stored)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the configured cache store (or the default when none is set).
     */
    private function store(): Repository
    {
        return $this->cache->store($this->store);
    }
}
