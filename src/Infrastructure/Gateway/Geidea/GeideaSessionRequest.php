<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaPaymentOperation;

/**
 * Open a Geidea payment session: the hosted page renders it for a payer, and the direct, saved-card and
 * Apple Pay APIs need one before they will charge anything.
 *
 * `merchantReferenceId` is the merchant's, unique per session, and is what a lost response is looked up
 * by. `cardOnFile` asks Geidea to save the card and return a token; `tokenId` offers a saved card back
 * to the payer instead; `agreement` ties a saved card to the consent later charges are made under.
 * `uiMode` picks how the hosted page looks (`modal`, `dropin` or `redirection`); left null, Geidea uses
 * its own default.
 */
final readonly class GeideaSessionRequest
{
    /**
     * @param  GeideaAmount  $amount  The amount the session fixes.
     * @param  string  $merchantReferenceId  The merchant's reference for the order.
     * @param  string|null  $callbackUrl  Where Geidea posts its signed callback.
     * @param  string|null  $returnUrl  Where the payer returns after the hosted page.
     * @param  GeideaPaymentOperation  $operation  Whether to take the money or hold it.
     * @param  GeideaInitiatedBy  $initiatedBy  Who started the payment.
     * @param  string  $language  Two-letter language of the hosted page.
     * @param  bool  $cardOnFile  Whether Geidea should save the card.
     * @param  string|null  $tokenId  A saved card to offer or charge.
     * @param  GeideaAgreement|null  $agreement  The card-on-file agreement.
     * @param  GeideaCustomer|null  $customer  Payer details to pre-fill.
     * @param  string|null  $merchantName  The merchant name shown on the page.
     * @param  list<string>  $hiddenWallets  Geidea's own wallet names to hide: `apple-pay`, `google-pay`, `samsung-pay`.
     * @param  string|null  $uiMode  The hosted page's look.
     */
    public function __construct(
        public GeideaAmount $amount,
        public string $merchantReferenceId,
        public ?string $callbackUrl = null,
        public ?string $returnUrl = null,
        public GeideaPaymentOperation $operation = GeideaPaymentOperation::Pay,
        public GeideaInitiatedBy $initiatedBy = GeideaInitiatedBy::Internet,
        public string $language = 'en',
        public bool $cardOnFile = false,
        public ?string $tokenId = null,
        public ?GeideaAgreement $agreement = null,
        public ?GeideaCustomer $customer = null,
        public ?string $merchantName = null,
        public array $hiddenWallets = [],
        public ?string $uiMode = null,
    ) {}
}
