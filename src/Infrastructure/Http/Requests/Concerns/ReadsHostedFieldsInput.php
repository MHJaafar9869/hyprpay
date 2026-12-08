<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Requests\Concerns;

use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\ValueObject\BillingAddress;
use Hyprpay\Payments\Domain\ValueObject\BrowserDeviceData;
use Illuminate\Http\Request;

/**
 * Field readers shared by the hosted card fields input classes.
 *
 * Each reader takes one field from the JSON body (dotted for nested objects), checks its type
 * and size, and refuses anything else with {@see HostedFieldsError::InvalidRequest} naming the
 * field. Fields the routes do not declare are never read, which is how an amount, a reference,
 * or 3-D Secure cryptogram fields posted by the browser are ignored. Only the JSON body is read,
 * never the query string or a form body, so a transient token never travels in a URL that
 * request logs keep.
 *
 * @internal
 */
trait ReadsHostedFieldsInput
{
    /**
     * The transient token Microform minted for the payer's card (required).
     */
    private static function transientToken(Request $request): string
    {
        $token = self::optionalString($request, 'transient_token', 8192);

        if ($token === null) {
            throw self::invalid('The transient_token field is required.');
        }

        return $token;
    }

    /**
     * The optional payer-entered billing address, from the `bill_to` object.
     */
    private static function billTo(Request $request): ?BillingAddress
    {
        self::assertObject($request, 'bill_to');

        $address = new BillingAddress(
            firstName: self::optionalString($request, 'bill_to.first_name'),
            lastName: self::optionalString($request, 'bill_to.last_name'),
            email: self::optionalString($request, 'bill_to.email'),
            phoneNumber: self::optionalString($request, 'bill_to.phone_number'),
            address1: self::optionalString($request, 'bill_to.address1'),
            address2: self::optionalString($request, 'bill_to.address2'),
            locality: self::optionalString($request, 'bill_to.locality'),
            administrativeArea: self::optionalString($request, 'bill_to.administrative_area'),
            postalCode: self::optionalString($request, 'bill_to.postal_code'),
            country: self::optionalString($request, 'bill_to.country', 2),
        );

        return $address->isEmpty() ? null : $address;
    }

    /**
     * The browser's 3-D Secure device data: the screen and locale fields from the `device`
     * object, plus the IP address, user agent, and Accept header the server observed itself.
     */
    private static function device(Request $request): BrowserDeviceData
    {
        self::assertObject($request, 'device');

        return new BrowserDeviceData(
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            acceptHeaders: $request->headers->get('Accept'),
            colorDepth: self::optionalInt($request, 'device.color_depth'),
            javaEnabled: self::optionalBool($request, 'device.java_enabled'),
            javaScriptEnabled: self::optionalBool($request, 'device.javascript_enabled'),
            language: self::optionalString($request, 'device.language', 35),
            screenHeight: self::optionalInt($request, 'device.screen_height'),
            screenWidth: self::optionalInt($request, 'device.screen_width'),
            timeZone: self::optionalInt($request, 'device.time_zone'),
            challengeWindowSize: self::optionalString($request, 'device.challenge_window_size', 32),
        );
    }

    /**
     * An optional string field of at most the given length; null when absent or blank.
     */
    private static function optionalString(Request $request, string $field, int $maxLength = 255): ?string
    {
        $value = $request->json($field);

        if (blank($value)) {
            return null;
        }

        if (! is_string($value) || mb_strlen($value) > $maxLength) {
            throw self::invalid("The {$field} field must be a string of at most {$maxLength} characters.");
        }

        return $value;
    }

    /**
     * An optional integer field; null when absent.
     */
    private static function optionalInt(Request $request, string $field): ?int
    {
        $value = $request->json($field);

        if ($value === null) {
            return null;
        }

        if (! is_int($value)) {
            throw self::invalid("The {$field} field must be an integer.");
        }

        return $value;
    }

    /**
     * An optional boolean field; null when absent.
     */
    private static function optionalBool(Request $request, string $field): ?bool
    {
        $value = $request->json($field);

        if ($value === null) {
            return null;
        }

        if (! is_bool($value)) {
            throw self::invalid("The {$field} field must be true or false.");
        }

        return $value;
    }

    /**
     * Refuse a field that is present but not a JSON object.
     */
    private static function assertObject(Request $request, string $field): void
    {
        $value = $request->json($field);

        if ($value !== null && ! is_array($value)) {
            throw self::invalid("The {$field} field must be an object.");
        }
    }

    /**
     * The refusal for an invalid field.
     */
    private static function invalid(string $message): HostedFieldsException
    {
        return HostedFieldsException::because(HostedFieldsError::InvalidRequest, $message);
    }
}
