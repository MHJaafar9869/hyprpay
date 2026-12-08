<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http;

use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * Reads an answer that says the request duplicates one the server has already seen.
 *
 * Such an answer is about the request, not about what became of it. It proves that an earlier
 * request under the same idempotency key arrived, but not whether that request was processed, so
 * it is never a refusal of the money call it answers. The earlier request may be an attempt the
 * retrying transport made, or an earlier call the merchant made whose answer was lost.
 *
 * Covers a 409, which a server that deduplicates by idempotency key answers when the key is in
 * use or its first request is still being handled (RFC 9110, section 15.5.10), and CyberSource's
 * 400 whose top-level `reason` is `DUPLICATE_REQUEST`.
 *
 * Pure and side-effect free.
 */
final class DuplicateAnswer
{
    /**
     * HTTP status of a conflict, which a server that deduplicates by idempotency key answers when
     * the key is already in use.
     */
    private const CONFLICT = 409;

    /**
     * HTTP status of a bad request, which CyberSource answers with {@see DUPLICATE_REQUEST_REASON}
     * for a request it has already seen.
     */
    private const BAD_REQUEST = 400;

    /**
     * The reason CyberSource gives, in the top-level `reason` of a 400 body, for a duplicate request.
     */
    private const DUPLICATE_REQUEST_REASON = 'DUPLICATE_REQUEST';

    /**
     * Whether an answer with this status and body says the request duplicates one already seen.
     *
     * @param  int  $status  HTTP status of the answer.
     * @param  array<string, mixed>  $body  Decoded body of the answer, empty when it was not JSON.
     */
    public static function is(int $status, array $body): bool
    {
        return $status === self::CONFLICT
            || ($status === self::BAD_REQUEST
                && Value::string(data_get($body, 'reason')) === self::DUPLICATE_REQUEST_REASON);
    }

    /**
     * Whether a response says the request duplicates one already seen, decoding its body only when
     * the body can decide it.
     *
     * The rule is {@see is()}'s. Only a 400 is read from its body, so the body of any other answer,
     * a 2xx included, is never decoded here: with no body, {@see is()} holds for a 409 alone.
     *
     * @param  HttpResponse  $response  The answer to read.
     */
    public static function isResponse(HttpResponse $response): bool
    {
        return self::is($response->status, $response->status === self::BAD_REQUEST ? $response->json() : []);
    }
}
