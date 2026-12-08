<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads;

use Hyprpay\Payments\Domain\ValueObject\DecryptedWalletToken;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAmount;

/**
 * The body of an Apple Pay direct charge: the session, the decrypted-token method, the token as a JSON
 * string, and the DirectAPI source Geidea's Apple Pay reference says to use.
 *
 * This is the only body that carries a wallet's card data. It is built in memory, sent and dropped;
 * `walletData` is masked by the recording client should an exchange be stored.
 *
 * Geidea takes the token as a JSON string in `walletData` and shows it with an alphabetic currency
 * code and a decimal amount, where Apple's decrypted token carries a numeric currency code and minor
 * units. The amount is therefore the session's own {@see GeideaAmount}, written as its exact two-place
 * decimal and never through a float. The expiry is written as `YYMM`. Fields the SDK's decrypted token
 * does not carry (the device manufacturer identifier) are left out rather than guessed; the payment
 * data type is Apple's `3DSecure`.
 */
final class ApplePayPayload
{
    private const AMOUNT_PLACEHOLDER = '__GEIDEA_EXACT_AMOUNT__';

    private const CARDHOLDER_PLACEHOLDER = '/';

    private const PAYMENT_DATA_TYPE = '3DSecure';

    /**
     * Build the Apple Pay direct body for a session that already fixed the amount.
     *
     * @return array<string, mixed>
     */
    public static function build(string $sessionId, DecryptedWalletToken $token, GeideaAmount $amount): array
    {
        return [
            'sessionId' => $sessionId,
            'method' => 'decrypted',
            'walletData' => self::walletData($token, $amount),
            'source' => 'DirectAPI',
            'initiatedBy' => 'Internet',
        ];
    }

    /**
     * The `walletData` string, in the field order of Geidea's sample, with the amount spliced in as the
     * exact decimal text so it never takes a float's spelling.
     */
    private static function walletData(DecryptedWalletToken $token, GeideaAmount $amount): string
    {
        $fields = array_filter([
            'applicationPrimaryAccountNumber' => $token->number,
            'applicationExpirationDate' => substr($token->expiryYear, -2).str_pad($token->expiryMonth, 2, '0', STR_PAD_LEFT),
            'currencyCode' => $amount->currencyCode(),
            'transactionAmount' => self::AMOUNT_PLACEHOLDER,
            'cardholderName' => self::CARDHOLDER_PLACEHOLDER,
            'paymentDataType' => self::PAYMENT_DATA_TYPE,
            'paymentData' => array_filter([
                'onlinePaymentCryptogram' => $token->cryptogram,
                'eciIndicator' => $token->eci,
            ], filled(...)),
            'network' => $token->cardType,
        ], filled(...));

        return str_replace(
            '"'.self::AMOUNT_PLACEHOLDER.'"',
            $amount->decimal(),
            (string) json_encode($fields, JSON_UNESCAPED_SLASHES),
        );
    }
}
