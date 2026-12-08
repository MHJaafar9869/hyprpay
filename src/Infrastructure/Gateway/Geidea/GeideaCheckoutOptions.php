<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use BackedEnum;
use Hyprpay\Payments\Domain\Command\CheckoutOptions;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaAgreementType;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaPaymentOperation;
use Hyprpay\Payments\Infrastructure\Support\Value;
use InvalidArgumentException;

/**
 * Typed checkout options for a Geidea hosted-page session.
 *
 * Carries the Geidea-specific fields the generic checkout request has no place for: the callback URL
 * Geidea posts its signed notification to, whether to take the money or hold it for a later capture,
 * who initiates the payment, a saved card and its card-on-file agreement, and how the hosted page looks.
 * Pre-authorisation is available on the Saudi platform only, and Geidea enables it merchant by merchant.
 */
final readonly class GeideaCheckoutOptions implements CheckoutOptions
{
    /**
     * @param  string|null  $callbackUrl  Where Geidea posts its signed callback; falls back to the credentials' `extra.callback_url`.
     * @param  GeideaPaymentOperation|null  $operation  Pay (the default) or PreAuthorize.
     * @param  GeideaInitiatedBy|null  $initiatedBy  Internet (the default), Merchant or Moto.
     * @param  string|null  $tokenId  A saved card to offer back to the payer.
     * @param  GeideaAgreement|null  $agreement  The card-on-file agreement a saved card is charged under.
     * @param  string|null  $merchantName  Merchant name shown on the page; left off a `dropin` page, which shows none.
     * @param  list<string>  $hiddenWallets  Geidea's own wallet names to hide: `apple-pay`, `google-pay`, `samsung-pay`.
     * @param  string|null  $uiMode  `modal`, `dropin` or `redirection`; Geidea defaults to `modal`.
     */
    public function __construct(
        public ?string $callbackUrl = null,
        public ?GeideaPaymentOperation $operation = null,
        public ?GeideaInitiatedBy $initiatedBy = null,
        public ?string $tokenId = null,
        public ?GeideaAgreement $agreement = null,
        public ?string $merchantName = null,
        public array $hiddenWallets = [],
        public ?string $uiMode = null,
    ) {}

    /**
     * Resolve a request's options to GeideaCheckoutOptions (typed object or raw array).
     */
    public static function fromRequest(CheckoutSessionRequest $request): self
    {
        return $request->options instanceof self ? $request->options : self::fromArray($request->optionsArray());
    }

    /**
     * Build the options from a raw option-key array.
     *
     * @param  array<string, mixed>  $options
     */
    public static function fromArray(array $options): self
    {
        $agreementId = Value::nullableString($options['agreement_id'] ?? null);
        $agreementType = self::enumOption(GeideaAgreementType::class, 'agreement type', $options['agreement_type'] ?? null);

        return new self(
            callbackUrl: Value::nullableString($options['callback_url'] ?? null),
            operation: self::enumOption(GeideaPaymentOperation::class, 'operation', $options['operation'] ?? null),
            initiatedBy: self::enumOption(GeideaInitiatedBy::class, 'initiator', $options['initiated_by'] ?? null),
            tokenId: Value::nullableString($options['token_id'] ?? null),
            agreement: blank($agreementId) ? null : new GeideaAgreement(
                $agreementId,
                $agreementType ?? GeideaAgreementType::Unscheduled,
            ),
            merchantName: Value::nullableString($options['merchant_name'] ?? null),
            hiddenWallets: array_values(array_map(Value::string(...), is_array($options['hidden_wallets'] ?? null) ? $options['hidden_wallets'] : [])),
            uiMode: Value::nullableString($options['ui_mode'] ?? null),
        );
    }

    /**
     * The enum case an option names, or null when the option is absent.
     *
     * An instance of the enum is taken as it is. A string is matched to a case ignoring letter case. Absent,
     * null and an empty string name nothing. Any other value is refused rather than read as absent, so a
     * wrong type or a misspelt name can never silently become a default.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     *
     * @throws InvalidArgumentException When the option is present and is not a case of the enum.
     */
    private static function enumOption(string $enum, string $label, mixed $value): ?BackedEnum
    {
        return match (true) {
            $value instanceof $enum => $value,
            $value === null, $value === '' => null,
            default => self::matchCase($enum, $label, $value),
        };
    }

    /**
     * The case whose value equals a string ignoring letter case.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     *
     * @throws InvalidArgumentException When the value is not a string naming a case.
     */
    private static function matchCase(string $enum, string $label, mixed $value): BackedEnum
    {
        $matches = array_filter(
            $enum::cases(),
            static fn (BackedEnum $case): bool => is_string($value) && strcasecmp((string) $case->value, $value) === 0,
        );

        return array_shift($matches) ?? throw new InvalidArgumentException(sprintf(
            "Unknown Geidea %s '%s'; use %s.",
            $label,
            is_string($value) ? $value : get_debug_type($value),
            implode(' or ', array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases())),
        ));
    }

    /**
     * Render the options as a raw option-key array, dropping unset fields.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'callback_url' => $this->callbackUrl,
            'operation' => $this->operation?->value,
            'initiated_by' => $this->initiatedBy?->value,
            'token_id' => $this->tokenId,
            'agreement_id' => $this->agreement?->id,
            'agreement_type' => $this->agreement?->type->value,
            'merchant_name' => $this->merchantName,
            'hidden_wallets' => $this->hiddenWallets,
            'ui_mode' => $this->uiMode,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }
}
