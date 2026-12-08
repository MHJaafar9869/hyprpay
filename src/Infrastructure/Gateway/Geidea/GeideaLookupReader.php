<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * Turns Geidea's answer to an order lookup into what the driver may conclude from it.
 *
 * This is the part that decides when an order is "not found" versus "could not be read", the distinction
 * that stops a payment being written off on a half answer. It does no I/O, so every rule can be read in
 * one place.
 */
final class GeideaLookupReader
{
    /**
     * Only a 404, or a 2xx answer that carries no order and no failure code, says the order does not
     * exist. Any other refusal (credentials rejected, a request Geidea could not read) is no answer
     * about the order at all, and must not be taken as proof that nobody paid.
     */
    public static function read(?GeideaReply $reply, ?string $merchantReferenceId = null): GeideaLookup
    {
        return match (true) {
            ! $reply instanceof GeideaReply => GeideaLookup::unreachable(),
            $reply->status === 404 => GeideaLookup::notFound(),
            ! $reply->successful() => GeideaLookup::unreachable(),
            default => self::ordersIn($reply->body, $merchantReferenceId),
        };
    }

    /**
     * What a lookup's body says about the order. Geidea's guide shows a lookup by merchant reference
     * answering with a list under `orders`, its API reference with a single `order`; both are read.
     * A list in which any entry cannot be read is no answer at all, because the entry that cannot be
     * read may be the one that took money. Nor is a body with no order but a failure code: that is
     * Geidea failing, never proof that no order exists. Only an empty body, or an empty list under
     * `000`, says so.
     *
     * A lookup by merchant reference trusts only the orders that carry that very reference, compared
     * without regard to case. An order under another reference is somebody else's money and is dropped.
     * An order that carries no reference at all cannot be checked, so the whole answer is no answer: it
     * may be the one that took money. When none of the orders is ours the order is not found, provided
     * the answer is otherwise clean.
     *
     * @param  array<string, mixed>  $body
     */
    private static function ordersIn(array $body, ?string $merchantReferenceId): GeideaLookup
    {
        $listed = $body['orders'] ?? null;
        $entries = is_array($listed) ? array_values($listed) : [];
        $read = array_map(static fn (mixed $each): ?GeideaOrder => is_array($each) ? GeideaOrder::fromBody(['order' => $each]) : null, $entries);
        $readable = array_values(array_filter($read));
        $single = GeideaOrder::fromBody($body);
        $checked = array_values(array_filter([...$readable, $single]));
        $ours = static fn (GeideaOrder $each): bool => blank($merchantReferenceId) || strcasecmp((string) $each->merchantReferenceId, $merchantReferenceId) === 0;
        $unchecked = array_filter($checked, static fn (GeideaOrder $each): bool => filled($merchantReferenceId) && blank($each->merchantReferenceId));
        $orders = self::distinct(array_values(array_filter($checked, $ours)));
        $foreign = array_filter($checked, static fn (GeideaOrder $each): bool => ! $ours($each));
        $responseCode = GeideaResponseCodes::fromBody($body)->responseCode;
        $unreadable = in_array(null, $read, true);
        $clean = ! $unreadable && (blank($responseCode) || $responseCode === '000');

        return match (true) {
            $unreadable, $unchecked !== [] => GeideaLookup::unreachable(),
            $orders !== [] => GeideaLookup::found($orders),
            $foreign !== [] && $clean => GeideaLookup::notFound(),
            filled($listed) || filled($body['order'] ?? null) => GeideaLookup::unreachable(),
            filled($responseCode) && $responseCode !== '000' => GeideaLookup::unreachable(),
            default => GeideaLookup::notFound(),
        };
    }

    /**
     * The orders without repeats of the same Geidea order id, newest first.
     *
     * @param  list<GeideaOrder>  $orders
     * @return list<GeideaOrder>
     */
    private static function distinct(array $orders): array
    {
        $byId = [];

        foreach ($orders as $order) {
            $byId[$order->orderId] ??= $order;
        }

        $distinct = array_values($byId);
        usort($distinct, static fn (GeideaOrder $left, GeideaOrder $right): int => $right->recordedAt() <=> $left->recordedAt());

        return $distinct;
    }
}
