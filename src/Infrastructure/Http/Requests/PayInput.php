<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Requests;

use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\BillingAddress;
use Hyprpay\Payments\Infrastructure\Http\Requests\Concerns\ReadsHostedFieldsInput;
use Illuminate\Http\Request;

/**
 * Validated input for the hosted fields pay call.
 *
 * Body: `transient_token` (required), and optionally `bill_to` (the same object enrollment
 * takes, and it should be the same address) and `device_fingerprint_id`. Nothing else is read:
 * the amount, currency, reference, and capture flag come from the session, and the 3-D Secure
 * proof is the result the server stored for this transient token.
 *
 * @internal
 */
final readonly class PayInput
{
    use ReadsHostedFieldsInput;

    /**
     * @param  string  $transientToken  Transient token Microform minted for the payer's card
     * @param  BillingAddress|null  $billTo  Payer-entered billing address
     * @param  string|null  $deviceFingerprintId  Device fingerprint session id for fraud screening
     */
    public function __construct(
        public string $transientToken,
        public ?BillingAddress $billTo,
        public ?string $deviceFingerprintId,
    ) {}

    /**
     * Read and validate the request body.
     *
     * @throws HostedFieldsException When a field is missing or malformed.
     */
    public static function fromRequest(Request $request): self
    {
        return new self(
            transientToken: self::transientToken($request),
            billTo: self::billTo($request),
            deviceFingerprintId: self::optionalString($request, 'device_fingerprint_id'),
        );
    }
}
