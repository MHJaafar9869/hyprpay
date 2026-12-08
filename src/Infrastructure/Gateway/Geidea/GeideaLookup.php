<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * The answer to "what became of this order": the orders, Geidea saying it has none, or no answer.
 *
 * Not found and unreachable are kept apart for the reason {@see Enums\GeideaCallStatus} gives: a lookup
 * that failed is not evidence that no payment exists.
 */
final readonly class GeideaLookup
{
    /**
     * @param  bool  $reached  Whether Geidea answered about the order at all.
     * @param  list<GeideaOrder>  $orders  Every order the answer held that is the merchant's, newest first.
     */
    private function __construct(
        public bool $reached,
        public array $orders = [],
    ) {}

    /**
     * Geidea named these orders.
     *
     * @param  list<GeideaOrder>  $orders
     */
    public static function found(array $orders): self
    {
        return new self(true, $orders);
    }

    /**
     * Geidea says it has no such order.
     */
    public static function notFound(): self
    {
        return new self(true);
    }

    /**
     * No usable answer, which proves nothing about whether the order exists.
     */
    public static function unreachable(): self
    {
        return new self(false);
    }

    /**
     * The order to act on when there are several: one that took money wins, then one still open.
     */
    public function order(): ?GeideaOrder
    {
        return GeideaOrder::mostRelevant($this->orders);
    }
}
