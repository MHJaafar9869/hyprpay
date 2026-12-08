<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaReasonCode;

/**
 * The verdict Geidea puts on every response: a response code, a detailed one, and the wording for each.
 *
 * Geidea lists every code under response code "000" in its Success group (000.001, 000.002, 000.003,
 * 000.007 and others), so an operation succeeded when the response code is "000" and a detailed code
 * came with it, whatever that detailed code is. A "000" with no detailed code is half a verdict and is
 * not a success.
 */
final readonly class GeideaResponseCodes
{
    private const SUCCESS = '000';

    private const AUTHENTICATED = ['000', '002'];

    private const PROCEEDS_WITHOUT_AUTHENTICATION = ['001', '007'];

    private const NOT_SUBMITTED = '006';

    /**
     * @param  string|null  $responseCode  The three-digit response code.
     * @param  string|null  $detailedResponseCode  The three-digit detailed code, or the joined "RRR.DDD" form.
     * @param  string|null  $message  Geidea's wording for the response code.
     * @param  string|null  $detailedMessage  Geidea's wording for the detailed code.
     */
    public function __construct(
        public ?string $responseCode,
        public ?string $detailedResponseCode,
        public ?string $message,
        public ?string $detailedMessage,
    ) {}

    /**
     * Read the codes out of a response body.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromBody(array $body): self
    {
        return new self(
            responseCode: self::text($body['responseCode'] ?? null),
            detailedResponseCode: self::text($body['detailedResponseCode'] ?? null),
            message: self::text($body['responseMessage'] ?? null),
            detailedMessage: self::text($body['detailedResponseMessage'] ?? $body['title'] ?? null),
        );
    }

    /**
     * Whether the response code is "000" and a detailed code came with it.
     */
    public function succeeded(): bool
    {
        return $this->responseCode === self::SUCCESS && filled($this->detailedResponseCode);
    }

    /**
     * Whether the payer step ended in a successful 3-D Secure result: 000.000, and 000.002 ("proceed
     * with a 3DS verification code"). 000.001 ("proceed without 3DS verification code") carries no
     * authentication value, so outside MOTO it is refused ({@see self::proceedsWithoutAuthentication()}).
     * 000.007 and 000.008 say the payer was not authenticated, so they are not this.
     */
    public function authenticated(): bool
    {
        return $this->responseCode === self::SUCCESS && in_array($this->detailedResponseCode, self::AUTHENTICATED, true);
    }

    /**
     * Whether the payer step lets the payment go ahead with no 3-D Secure result: 000.001 and 000.007.
     * Only a mail or telephone order may be paid on this answer, since MOTO follows its own processing
     * flow rather than the standard 3-D Secure one; an e-commerce charge still needs
     * {@see self::authenticated()}.
     */
    public function proceedsWithoutAuthentication(): bool
    {
        return $this->responseCode === self::SUCCESS && in_array($this->detailedResponseCode, self::PROCEEDS_WITHOUT_AUTHENTICATION, true);
    }

    /**
     * Whether Geidea processed the request without submitting it to the acquirer (000.006): no money
     * moved at the bank, so it is not a confirmation of a refund, capture or void.
     */
    public function notSubmitted(): bool
    {
        return $this->responseCode === self::SUCCESS && $this->detailedResponseCode === self::NOT_SUBMITTED;
    }

    /**
     * The code an answer is filed under: Geidea's own "RRR.DDD", e.g. "110.003", or null when Geidea
     * sent no detailed code to join to the response code.
     */
    public function reasonCode(): ?string
    {
        return GeideaReasonCode::compose($this->responseCode, $this->detailedResponseCode);
    }

    /**
     * Geidea's wording for the verdict, detailed first.
     */
    public function description(): string
    {
        return $this->detailedMessage ?? $this->message ?? 'Geidea gave no reason.';
    }

    /**
     * A scalar as non-empty text, or null.
     */
    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
