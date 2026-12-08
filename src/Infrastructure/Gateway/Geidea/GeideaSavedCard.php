<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * A saved Geidea card as one string: the token Geidea issued and the agreement it was saved under.
 *
 * Geidea requires every merchant-initiated charge to reuse the agreement id used when the card was
 * tokenised, but the SDK's stored-credential request carries a single instrument id. This value packs
 * both into that id as `token|agreement`, so a caller stores one string per saved card and the driver
 * splits it again at charge time. A reference that does not hold both halves is refused before any
 * request is sent, because a charge under an invented agreement id has no payer consent behind it.
 */
final readonly class GeideaSavedCard
{
    private const SEPARATOR = '|';

    /**
     * @param  string  $tokenId  The token Geidea returned when the card was saved.
     * @param  string  $agreementId  The agreement id sent on the checkout that saved the card.
     */
    public function __construct(
        public string $tokenId,
        public string $agreementId,
    ) {}

    /**
     * Read a saved card back from its packed reference, or null when either half is missing.
     */
    public static function fromReference(string $reference): ?self
    {
        $parts = explode(self::SEPARATOR, $reference);

        return match (true) {
            count($parts) !== 2, blank($parts[0]), blank($parts[1]) => null,
            default => new self($parts[0], $parts[1]),
        };
    }

    /**
     * The packed reference a caller stores as the instrument id.
     */
    public function reference(): string
    {
        return $this->tokenId.self::SEPARATOR.$this->agreementId;
    }

    /**
     * The agreement the card is charged under.
     */
    public function agreement(): GeideaAgreement
    {
        return new GeideaAgreement($this->agreementId);
    }
}
