<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Requests;

use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\BillingAddress;
use Hyprpay\Payments\Domain\ValueObject\BrowserDeviceData;
use Hyprpay\Payments\Infrastructure\Http\Requests\Concerns\ReadsHostedFieldsInput;
use Illuminate\Http\Request;

/**
 * Validated input for the hosted fields 3-D Secure enrollment call.
 *
 * Body: `transient_token` (required), and optionally `reference_id` (from setup), `device`
 * (`color_depth`, `java_enabled`, `javascript_enabled`, `language`, `screen_height`,
 * `screen_width`, `time_zone`, `challenge_window_size`), `bill_to` (`first_name`, `last_name`,
 * `email`, `phone_number`, `address1`, `address2`, `locality`, `administrative_area`,
 * `postal_code`, `country`), and `device_fingerprint_id`. The amount, reference, and return URL
 * come from the session.
 *
 * @internal
 */
final readonly class EnrollPayerAuthInput
{
    use ReadsHostedFieldsInput;

    /**
     * @param  string  $transientToken  Transient token Microform minted for the payer's card
     * @param  string|null  $referenceId  Device data collection reference id from setup
     * @param  BrowserDeviceData  $device  Browser device data, with the IP and headers the server observed
     * @param  BillingAddress|null  $billTo  Payer-entered billing address
     * @param  string|null  $deviceFingerprintId  Device fingerprint session id for fraud screening
     */
    public function __construct(
        public string $transientToken,
        public ?string $referenceId,
        public BrowserDeviceData $device,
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
            referenceId: self::optionalString($request, 'reference_id'),
            device: self::device($request),
            billTo: self::billTo($request),
            deviceFingerprintId: self::optionalString($request, 'device_fingerprint_id'),
        );
    }
}
