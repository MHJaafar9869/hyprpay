<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Exception;

use Hyprpay\Payments\Domain\Enum\HostedFieldsError;

/**
 * Thrown when a hosted card fields session or call is refused.
 *
 * Carries a {@see HostedFieldsError} so the refusal maps to one stable code and HTTP status,
 * whether it was raised while verifying the client token, validating the browser's input, or
 * running the payment.
 */
final class HostedFieldsException extends GatewayException
{
    /**
     * @param  HostedFieldsError  $error  Stable reason for the refusal.
     * @param  string  $message  Optional detail; the reason's default message is used when empty.
     */
    public function __construct(public readonly HostedFieldsError $error, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $error->message());
    }

    /**
     * Build the exception for a refusal reason, with an optional detail message.
     *
     * @param  HostedFieldsError  $error  Stable reason for the refusal.
     * @param  string  $message  Optional detail; the reason's default message is used when empty.
     */
    public static function because(HostedFieldsError $error, string $message = ''): self
    {
        return new self($error, $message);
    }
}
