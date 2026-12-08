<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaCallStatus;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * A payment session Geidea opened, or the reason it did not.
 */
final readonly class GeideaSession
{
    /**
     * @param  GeideaCallStatus  $status  Accepted when the session opened.
     * @param  string|null  $id  The session id, when it opened.
     * @param  GeideaResponseCodes|null  $codes  Geidea's verdict.
     * @param  array<string, mixed>  $payload  The answer's body without sensitive keys.
     */
    public function __construct(
        public GeideaCallStatus $status,
        public ?string $id = null,
        public ?GeideaResponseCodes $codes = null,
        public array $payload = [],
    ) {}

    /**
     * Read a create-session answer: opened only when the verdict is a success and a session id came
     * with it.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromBody(array $body): self
    {
        $codes = GeideaResponseCodes::fromBody($body);
        $id = Value::nullableString(data_get($body, 'session.id'));
        $opened = $codes->succeeded() && $id !== null;

        return new self(
            status: $opened ? GeideaCallStatus::Accepted : GeideaCallStatus::Refused,
            id: $opened ? $id : null,
            codes: $codes,
            payload: GeideaOrder::withoutSensitive($body),
        );
    }

    /**
     * No answer at all.
     */
    public static function noAnswer(): self
    {
        return new self(GeideaCallStatus::Unreachable);
    }

    /**
     * Whether the session opened.
     */
    public function opened(): bool
    {
        return $this->status === GeideaCallStatus::Accepted;
    }

    /**
     * Geidea's wording for why the session did or did not open.
     */
    public function message(): string
    {
        return $this->codes?->description() ?? 'Geidea could not be reached.';
    }
}
