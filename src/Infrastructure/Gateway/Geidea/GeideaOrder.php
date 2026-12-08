<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaCurrency;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaOrderState;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaReasonCode;
use Hyprpay\Payments\Infrastructure\Support\Value;

/**
 * An order as Geidea reported it, from a lookup, a callback, or the response to a charge.
 *
 * `paymentMethodType` names the wallet when Geidea sends one (`paymentMethod.wallet`, null on a card)
 * and the method's `type` otherwise. Amounts are read into hundredths and left null where Geidea sent
 * nothing the driver can read exactly. {@see self::state()} is the only place an order's statuses are
 * interpreted. {@see self::withoutSensitive()} is the only form of the body that may leave this class.
 */
final readonly class GeideaOrder
{
    private const PAID = ['paid'];

    private const CAPTURED = ['captured'];

    private const PARTLY_CAPTURED = ['partiallycaptured'];

    private const CANCELLED = ['cancelled', 'canceled'];

    private const AUTHORIZED = ['authorized', 'authorised', 'preauthorized', 'preauthorised'];

    private const PENDING = ['inprogress', 'initiated', 'pending', 'authenticated'];

    private const FAILED = ['failed', 'declined', 'cancelled', 'canceled', 'expired', 'rejected'];

    private const VOIDED = ['voided', 'reversed'];

    private const REFUNDED = ['refunded'];

    private const PARTLY_REFUNDED = ['partiallyrefunded'];

    /**
     * Keys that never leave memory: a payer's 3-D Secure cryptograms, an Apple Pay wallet's decrypted
     * token, the encrypted card number each live transaction carries, and the payer's name, contact
     * details and addresses, should Geidea echo any of them back.
     */
    private const NEVER_KEPT = [
        'authenticationDetails', 'walletData', 'applicationPrimaryAccountNumber', 'applicationExpirationDate',
        'onlinePaymentCryptogram', 'paymentData', 'encryptedCardNumber', 'cardNumber', 'cvv', 'expiryDate',
        'cardholderName', 'customer', 'customerEmail', 'email', 'phoneNumber', 'firstName', 'lastName',
        'billingAddress', 'shippingAddress',
    ];

    /**
     * @param  string  $orderId  Geidea's order id.
     * @param  string|null  $merchantReferenceId  The merchant's reference the order was opened under.
     * @param  string|null  $status  Geidea's `status`.
     * @param  string|null  $detailedStatus  Geidea's `detailedStatus`.
     * @param  int|null  $amount  The order amount in hundredths.
     * @param  string|null  $currency  The order currency.
     * @param  int|null  $totalCaptured  The captured total in hundredths.
     * @param  int|null  $totalRefunded  The refunded total in hundredths.
     * @param  string|null  $tokenId  The saved-card token, when the card was saved.
     * @param  string|null  $agreementId  The card-on-file agreement the order was opened under.
     * @param  array<string, mixed>  $payload  The order body without sensitive keys.
     */
    public function __construct(
        public string $orderId,
        public ?string $merchantReferenceId,
        public ?string $status,
        public ?string $detailedStatus,
        public ?int $amount,
        public ?string $currency,
        public ?int $totalCaptured,
        public ?int $totalRefunded,
        public ?string $tokenId,
        public ?string $agreementId,
        public array $payload,
    ) {}

    /**
     * The order inside a response body, or null when the body carries none.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromBody(array $body): ?self
    {
        $order = $body['order'] ?? null;

        if (! is_array($order) || blank($order['orderId'] ?? null)) {
            return null;
        }

        return new self(
            orderId: self::text($order['orderId']) ?? '',
            merchantReferenceId: self::text($order['merchantReferenceId'] ?? null),
            status: self::text($order['status'] ?? null),
            detailedStatus: self::text($order['detailedStatus'] ?? null),
            amount: GeideaAmount::minorFromReported($order['amount'] ?? $order['totalAmount'] ?? null),
            currency: self::text($order['currency'] ?? null),
            totalCaptured: GeideaAmount::minorFromReported($order['totalCapturedAmount'] ?? null),
            totalRefunded: GeideaAmount::minorFromReported($order['totalRefundedAmount'] ?? null),
            tokenId: self::text($order['tokenId'] ?? null),
            agreementId: self::text($order['agreementId'] ?? null),
            payload: self::withoutSensitive($order),
        );
    }

    /**
     * The order to act on among those a lookup by merchant reference returned. One reference can carry
     * several orders when a payer retried on the same page. An order that took money wins; then one
     * still open, which may yet take money and so must not be written off for a failed retry; then the
     * rest. Among equals the most recently updated or created wins, and where Geidea sent no dates the
     * last one listed.
     *
     * @param  list<self>  $orders
     */
    public static function mostRelevant(array $orders): ?self
    {
        $chosen = null;

        foreach ($orders as $candidate) {
            $chosen = blank($chosen) || $candidate->outranks($chosen) ? $candidate : $chosen;
        }

        return $chosen;
    }

    /**
     * Any array from Geidea with every {@see self::NEVER_KEPT} entry removed, at any depth.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<string, mixed>
     */
    public static function withoutSensitive(array $body): array
    {
        return Value::array(array_map(
            static fn (mixed $value): mixed => is_array($value) ? self::withoutSensitive($value) : $value,
            array_diff_key($body, array_flip(self::NEVER_KEPT)),
        ));
    }

    /**
     * What the order means, read from its statuses and the amount captured.
     */
    public function state(): GeideaOrderState
    {
        $detailed = $this->normalise($this->detailedStatus);
        $status = $this->normalise($this->status);

        return match (true) {
            in_array($detailed, self::VOIDED, true) => GeideaOrderState::Voided,
            in_array($detailed, self::REFUNDED, true) => GeideaOrderState::Refunded,
            in_array($detailed, self::PARTLY_REFUNDED, true) => GeideaOrderState::PartlyRefunded,
            in_array($detailed, self::PAID, true) && $this->capturedInFull() => GeideaOrderState::Captured,
            in_array($detailed, self::CAPTURED, true) => GeideaOrderState::Captured,
            in_array($detailed, self::PARTLY_CAPTURED, true) && ($this->totalCaptured ?? 0) > 0 => GeideaOrderState::Captured,
            in_array($detailed, self::AUTHORIZED, true) => GeideaOrderState::Authorized,
            in_array($detailed, self::FAILED, true), in_array($status, self::FAILED, true) => GeideaOrderState::Failed,
            in_array($detailed, self::PENDING, true), in_array($status, self::PENDING, true) => GeideaOrderState::Pending,
            default => GeideaOrderState::Unknown,
        };
    }

    /**
     * What a signed callback proves about the order. Only `status` is covered by the callback's
     * signature; `detailedStatus` and the captured total are not, so they cannot be trusted to say that
     * money moved. A callback whose signed status is not "Success" is read as pending, which sends the
     * caller to look the order up, and never as captured or authorised.
     */
    public function callbackState(): GeideaOrderState
    {
        return $this->normalise($this->status) === 'success' ? $this->state() : GeideaOrderState::Pending;
    }

    /**
     * Whether Geidea reports the order as cancelled, a state the driver files under failed.
     */
    public function cancelled(): bool
    {
        return in_array($this->normalise($this->detailedStatus), self::CANCELLED, true)
            || in_array($this->normalise($this->status), self::CANCELLED, true);
    }

    /**
     * The order amount as SDK money, or null when Geidea sent no amount the driver can read exactly or
     * a currency it does not carry.
     */
    public function money(): ?Money
    {
        $currency = GeideaCurrency::tryFromCode($this->currency);

        return blank($this->amount) || ! $currency instanceof GeideaCurrency ? null : Money::minor($this->amount, $currency->value);
    }

    /**
     * Geidea's code for how the order ended, "RRR.DDD": the last transaction's response and detailed
     * response codes joined, since the order itself carries none. Null when the transaction did not
     * carry both.
     */
    public function declineCode(): ?string
    {
        $codes = data_get($this->lastTransaction(), 'codes');

        return GeideaReasonCode::compose(
            responseCode: self::text(data_get($codes, 'responseCode')),
            detailedResponseCode: self::text(data_get($codes, 'detailedResponseCode')),
        );
    }

    /**
     * A sale reported paid still has to show the whole amount captured. When Geidea leaves the captured
     * total out, or reports it as 0 as its list samples do for a paid order, the paid status is all
     * there is to go on; when it reports something between 0 and the order's amount, the merchant did
     * not receive the payment in full. This rule is for a sale alone: an authorised hold reported as
     * captured or partially captured is money taken whatever part of the hold was captured.
     */
    private function capturedInFull(): bool
    {
        return ($this->totalCaptured ?? 0) === 0 || (filled($this->amount) && $this->totalCaptured >= $this->amount);
    }

    /**
     * Whether this order is a better one to act on than another.
     */
    private function outranks(self $other): bool
    {
        return match (true) {
            $this->rank() !== $other->rank() => $this->rank() > $other->rank(),
            default => $this->recordedAt() >= $other->recordedAt(),
        };
    }

    /**
     * 2 for an order that took money, 1 for one that may still do so, 0 for the rest.
     */
    private function rank(): int
    {
        $state = $this->state();

        return match (true) {
            $state->tookMoney() => 2,
            $state->isOpen() => 1,
            default => 0,
        };
    }

    /**
     * The time the order was last updated, or created, as a Unix time; 0 when Geidea sent none.
     */
    public function recordedAt(): int
    {
        $date = $this->payload['updatedDate'] ?? $this->payload['createdDate'] ?? null;

        return is_string($date) ? (int) strtotime($date) : 0;
    }

    /**
     * The order's last transaction, which names why the order ended as it did.
     *
     * @return array<string, mixed>|null
     */
    private function lastTransaction(): ?array
    {
        $transactions = $this->payload['transactions'] ?? null;

        return is_array($transactions) && $transactions !== [] ? Value::array($transactions[array_key_last($transactions)]) : null;
    }

    /**
     * A status string folded to lower case with spaces, dashes and underscores removed.
     */
    private function normalise(?string $value): string
    {
        return strtolower(str_replace([' ', '_', '-'], '', (string) $value));
    }

    /**
     * A scalar as non-empty text, or null.
     */
    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
