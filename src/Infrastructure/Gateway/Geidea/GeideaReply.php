<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * An answer Geidea gave: the HTTP status and the decoded JSON body.
 *
 * The status matters because capture and void answer a success with an empty object and nothing else,
 * so for those a 2xx is the whole verdict.
 */
final readonly class GeideaReply
{
    /**
     * @param  int  $status  The HTTP status.
     * @param  array<string, mixed>  $body  The decoded JSON body.
     */
    public function __construct(
        public int $status,
        public array $body,
    ) {}

    /**
     * Whether the status is 2xx.
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Whether the body carries Geidea's `responseCode` verdict at all.
     */
    public function carriesResponseCode(): bool
    {
        return array_key_exists('responseCode', $this->body);
    }
}
