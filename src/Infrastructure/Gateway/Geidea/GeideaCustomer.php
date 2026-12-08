<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\ValueObject\BillingAddress;
use Hyprpay\Payments\Domain\ValueObject\Customer;

/**
 * The payer details a hosted-page session is opened with, so Geidea's page can show and pre-fill them.
 *
 * All optional: Geidea asks for nothing it does not receive here.
 */
final readonly class GeideaCustomer
{
    /**
     * @param  string|null  $email  The payer's email address.
     * @param  string|null  $firstName  The payer's given name.
     * @param  string|null  $lastName  The payer's family name.
     * @param  string|null  $phoneNumber  The payer's phone number.
     */
    public function __construct(
        public ?string $email = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $phoneNumber = null,
    ) {}

    /**
     * Merge the SDK's customer and billing address into one set of payer details, the customer's own
     * values winning where both carry one.
     */
    public static function fromRequest(?Customer $customer, ?BillingAddress $billTo): self
    {
        return new self(
            email: $customer->email ?? $billTo?->email,
            firstName: $customer->firstName ?? $billTo?->firstName,
            lastName: $customer->lastName ?? $billTo?->lastName,
            phoneNumber: $billTo?->phoneNumber,
        );
    }

    /**
     * The details in the shape Geidea's `customer` field takes them, leaving out every blank one.
     *
     * @return array<string, string>
     */
    public function toPayload(): array
    {
        return array_filter([
            'email' => $this->email,
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'phoneNumber' => $this->phoneNumber,
        ], filled(...));
    }
}
