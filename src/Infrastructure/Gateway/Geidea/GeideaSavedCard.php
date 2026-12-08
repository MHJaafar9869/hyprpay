<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaAgreementType;

/**
 * A saved Geidea card as one string: the token Geidea issued and the agreement it was saved under.
 *
 * Geidea requires every merchant-initiated charge to reuse the agreement id used when the card was
 * tokenised, but the SDK's stored-credential request carries a single instrument id. This value packs
 * both into that id as `token|agreement`, with the agreement type as an optional third part
 * (`token|agreement|RECURRING`), so a caller stores one string per saved card and the driver splits it
 * again at charge time. A card saved under a recurring agreement must be charged under a recurring one,
 * so the type travels with the reference; with no third part the agreement is unscheduled. A reference
 * that does not hold both halves, or whose type is not one Geidea has, is refused before any request is
 * sent, because a charge under an invented agreement has no payer consent behind it.
 */
final readonly class GeideaSavedCard
{
    private const SEPARATOR = '|';

    /**
     * @param  string  $tokenId  The token Geidea returned when the card was saved.
     * @param  string  $agreementId  The agreement id sent on the checkout that saved the card.
     * @param  GeideaAgreementType  $type  The type of the agreement the card was saved under.
     */
    public function __construct(
        public string $tokenId,
        public string $agreementId,
        public GeideaAgreementType $type = GeideaAgreementType::Unscheduled,
    ) {}

    /**
     * Read a saved card back from its packed reference, or null when the token or agreement is missing,
     * there are more than three parts, or the type is not a Geidea agreement type (any letter case).
     */
    public static function fromReference(string $reference): ?self
    {
        $parts = explode(self::SEPARATOR, $reference);
        $type = count($parts) === 3 ? GeideaAgreementType::tryFrom(strtoupper(trim($parts[2]))) : GeideaAgreementType::Unscheduled;

        return match (true) {
            count($parts) < 2, count($parts) > 3, blank($parts[0]), blank($parts[1]), ! $type instanceof GeideaAgreementType => null,
            default => new self($parts[0], $parts[1], $type),
        };
    }

    /**
     * The packed reference a caller stores as the instrument id. The type is written only when it is not
     * the unscheduled default, so a reference stays `token|agreement` for the common case.
     */
    public function reference(): string
    {
        return $this->type === GeideaAgreementType::Unscheduled
            ? $this->tokenId.self::SEPARATOR.$this->agreementId
            : $this->tokenId.self::SEPARATOR.$this->agreementId.self::SEPARATOR.$this->type->value;
    }

    /**
     * The agreement the card is charged under.
     */
    public function agreement(): GeideaAgreement
    {
        return new GeideaAgreement($this->agreementId, $this->type);
    }
}
