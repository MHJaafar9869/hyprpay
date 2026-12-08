<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

use Closure;
use DateTimeImmutable;
use Hyprpay\Payments\Domain\AbstractPaymentGateway;
use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Command\RefundRequest;
use Hyprpay\Payments\Domain\Command\StoredCredentialChargeRequest;
use Hyprpay\Payments\Domain\Command\VoidRequest;
use Hyprpay\Payments\Domain\Command\WalletChargeRequest;
use Hyprpay\Payments\Domain\Contract\HttpClient;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Enum\WalletType;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Result\CheckoutSession;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\Result\RefundResult;
use Hyprpay\Payments\Domain\Result\TransactionSnapshot;
use Hyprpay\Payments\Domain\Result\WebhookEvent;
use Hyprpay\Payments\Domain\ValueObject\DecryptedWalletToken;
use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Concerns\MapsGeideaResults;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaEndpoint;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaOrderState;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaPaymentOperation;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads\ApplePayPayload;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads\DirectCardPayload;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads\OrderOperationPayload;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads\SessionPayload;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads\TokenPaymentPayload;
use Hyprpay\Payments\Infrastructure\Support\Value;
use InvalidArgumentException;

/**
 * Geidea payment gateway adapter.
 *
 * Implements the operations Geidea's direct API provides: a hosted-page payment session
 * ({@see createCheckoutSession()}), a keyed-in card charge ({@see chargeCard()}), saved-card charges
 * under a card-on-file agreement, customer or merchant initiated ({@see chargeStoredCredential()}),
 * Apple Pay with a decrypted token ({@see chargeWallet()}), capture, void and refund of an order,
 * order lookup by Geidea order id or by merchant reference, and verification of Geidea's signed callback.
 * The generic `charge()` (a tokenised-card request Geidea has no equivalent of), payer authentication,
 * reversal, DCC and vaulting outside a checkout are not part of Geidea's API and inherit
 * {@see AbstractPaymentGateway}'s unsupported behaviour. A card is saved by asking the hosted checkout for
 * one (`createToken`), and the token and agreement it returns are charged later.
 *
 * Money crosses the boundary only in {@see GeideaAmount}, which writes minor units as the exact
 * two-decimal major amount Geidea takes and refuses any amount it cannot write without rounding. Every
 * call that moves money is sent once, and an answer that never came reads as pending, never as success.
 *
 * Every charge opens a session first, which fixes the amount; the session is signed with a UTC timestamp
 * taken from the clock given at construction (the system clock by default), so a test can pin it.
 */
final class GeideaGateway extends AbstractPaymentGateway
{
    use MapsGeideaResults;

    private readonly GeideaClient $client;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * Construct the gateway, wiring a GeideaClient from the credentials and HTTP port.
     *
     * @param  GatewayCredentials  $credentials  The merchant's public key (`merchantId`), API password (`sharedSecret`) and `extra.region`.
     * @param  HttpClient  $http  The outbound HTTP port.
     * @param  (Closure(): DateTimeImmutable)|null  $clock  Returns the current moment as a DateTimeImmutable; the system clock when null.
     */
    public function __construct(GatewayCredentials $credentials, HttpClient $http, ?Closure $clock = null)
    {
        parent::__construct($credentials);

        $this->client = new GeideaClient($http, $credentials);
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Identify this driver as the Geidea gateway.
     */
    public function name(): GatewayName
    {
        return GatewayName::Geidea;
    }

    /**
     * Open a Geidea payment session for the hosted page.
     *
     * The session id is returned as `reference` and the region's hosted-page script as `clientLibrary`;
     * the browser starts the payment with both. `orderReference` is required and is sent as Geidea's
     * merchant reference, which Geidea asks to be unique per session, and is what the order is looked
     * up by if the payer never returns. Geidea-specific inputs travel in {@see GeideaCheckoutOptions}.
     *
     * @throws GatewayRequestException When Geidea refuses or never answers, or no order reference is given.
     */
    public function createCheckoutSession(CheckoutSessionRequest $request): CheckoutSession
    {
        $options = GeideaCheckoutOptions::fromRequest($request);
        $reference = $this->requireReference($request->orderReference);
        $session = $this->session(new GeideaSessionRequest(
            amount: GeideaAmount::fromMoney($request->money),
            merchantReferenceId: $reference,
            callbackUrl: $this->callbackUrl($options->callbackUrl),
            returnUrl: $request->returnUrl,
            operation: $options->operation ?? GeideaPaymentOperation::Pay,
            initiatedBy: $options->initiatedBy ?? GeideaInitiatedBy::Internet,
            language: $this->language($request->locale),
            cardOnFile: $request->createToken,
            tokenId: $options->tokenId,
            agreement: $options->agreement,
            customer: GeideaCustomer::fromRequest($request->customer, $request->billTo),
            merchantName: $options->merchantName,
            hiddenWallets: $options->hiddenWallets,
            uiMode: $options->uiMode,
        ));

        return match ($session->opened()) {
            true => new CheckoutSession(
                clientLibrary: $this->client->region()->checkoutScriptUrl(),
                reference: $session->id,
                merchantReference: $reference,
                raw: $session->payload,
            ),
            false => throw new GatewayRequestException(
                status: 0,
                responseBody: '',
                response: $session->payload,
                message: 'create session: '.$session->message(),
            ),
        };
    }

    /**
     * Charge a card keyed in by the merchant: open a session, initiate authentication, authenticate the
     * payer, then pay.
     *
     * The charge goes ahead only when the payer step is cleared ({@see GeideaPayerStep::cleared()}): a
     * successful 3-D Secure result, or for a MOTO session Geidea's "proceed without 3DS" answer. A payer
     * step with no `threeDSecureId` cannot be paid, so its order is cancelled. A challenged or
     * unauthenticated card is not charged, because there is no cardholder to answer the challenge and the
     * card details cannot be kept until someone does; the Geidea order is cancelled so it does not stay in
     * progress, and the result is a decline coded `three_ds_challenge_required`.
     */
    public function chargeCard(GeideaCardChargeRequest $request): PaymentResult
    {
        $callbackUrl = $this->callbackUrl($request->callbackUrl);
        $session = $this->session(new GeideaSessionRequest(
            amount: GeideaAmount::fromMoney($request->money),
            merchantReferenceId: $this->requireReference($request->orderReference),
            callbackUrl: $callbackUrl,
            operation: GeideaPaymentOperation::forCapture($request->capture),
            initiatedBy: $request->moto ? GeideaInitiatedBy::Moto : GeideaInitiatedBy::Internet,
            language: $request->language,
        ));

        return blank($session->id)
            ? $this->sessionFailure($session)
            : $this->payWithCard($request, $session->id, $callbackUrl);
    }

    /**
     * Capture funds held by a pre-authorised Geidea order; a smaller amount captures part of the hold.
     *
     * Pre-authorisation with a later capture exists on the Saudi platform alone, and Geidea enables it
     * merchant by merchant. Capture answers a success with an empty object, so an empty 2xx is a success
     * here, as is an answer whose order reads captured; any other answer is pending (or failed when
     * Geidea refuses it), never success.
     */
    public function capture(CaptureRequest $request): PaymentResult
    {
        $outcome = $this->outcome($this->client->send(
            GeideaEndpoint::Capture,
            OrderOperationPayload::capture($request->transactionId, GeideaAmount::fromMoney($request->money), $this->callbackUrl(null)),
        ), emptyAnswerIsSuccess: true);

        return $this->followUpResult(
            $outcome,
            PaymentStatus::Captured,
            $request->transactionId,
            static fn (GeideaOrder $order): bool => $order->state() === GeideaOrderState::Captured,
        );
    }

    /**
     * Refund all or part of a captured Geidea order.
     *
     * A refund is signed over the timestamp, public key, amount and order id. An empty answer is no
     * answer for a refund, so money is never returned on one; the result is pending until the order is
     * checked.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        $outcome = $this->outcome($this->client->send(
            GeideaEndpoint::Refund,
            OrderOperationPayload::refund(
                $request->transactionId,
                GeideaAmount::fromMoney($request->money),
                $this->callbackUrl(null),
                $this->gatewayCredentials,
                $this->timestamp(),
            ),
        ));
        $status = $this->followUpStatus($outcome, PaymentStatus::Refunded);

        return new RefundResult(
            success: $status === PaymentStatus::Refunded,
            status: $status,
            refundId: $outcome->order->orderId ?? $request->transactionId,
            code: $outcome->reasonCode(),
            message: $this->followUpMessage($outcome, $status),
            raw: $outcome->payload,
        );
    }

    /**
     * Void a Geidea order, releasing a pre-authorisation or cancelling a payment before it settles.
     * Void answers a success with an empty object, so an empty 2xx is a success here, as is an answer
     * whose order reads voided or cancelled; any other answer is pending (or failed when Geidea refuses
     * it), never success.
     */
    public function void(VoidRequest $request): PaymentResult
    {
        $outcome = $this->outcome($this->client->send(
            GeideaEndpoint::Void,
            OrderOperationPayload::void($request->transactionId, $this->callbackUrl(null)),
        ), emptyAnswerIsSuccess: true);

        return $this->followUpResult(
            $outcome,
            PaymentStatus::Voided,
            $request->transactionId,
            static fn (GeideaOrder $order): bool => $order->state() === GeideaOrderState::Voided || $order->cancelled(),
        );
    }

    /**
     * Charge a saved card, customer or merchant initiated, in a session that fixes the amount.
     *
     * `paymentInstrumentId` is a {@see GeideaSavedCard} reference (`token|agreement`, or
     * `token|agreement|RECURRING` for a card saved under a recurring agreement), because Geidea requires
     * every merchant-initiated charge to reuse the agreement the card was saved under. A reference
     * missing either half, or naming an unknown agreement type, is refused before any request. A merchant-initiated charge
     * (`CredentialInitiator::Merchant`) is sent as `Merchant`; a customer-initiated one as `Internet`.
     * `orderReference` is required and is the session's merchant reference, unique per attempt.
     */
    public function chargeStoredCredential(StoredCredentialChargeRequest $request): PaymentResult
    {
        $saved = GeideaSavedCard::fromReference($request->paymentInstrumentId) ?? throw new GatewayRequestException(
            status: 0,
            responseBody: '',
            message: "A Geidea saved card is referenced as 'token|agreement' or 'token|agreement|TYPE', with TYPE one of UNSCHEDULED or RECURRING.",
        );
        $reference = $this->requireReference($request->orderReference);
        $callbackUrl = $this->callbackUrl(null);
        $initiatedBy = $request->initiator->isMerchantInitiated() ? GeideaInitiatedBy::Merchant : GeideaInitiatedBy::Internet;
        $session = $this->session(new GeideaSessionRequest(
            amount: GeideaAmount::fromMoney($request->money),
            merchantReferenceId: $reference,
            callbackUrl: $callbackUrl,
            initiatedBy: $initiatedBy,
            language: $this->language(null),
            tokenId: $saved->tokenId,
            agreement: $saved->agreement(),
        ));

        return blank($session->id)
            ? $this->sessionFailure($session)
            : $this->chargeResult($this->outcome($this->client->send(
                GeideaEndpoint::PayWithToken,
                TokenPaymentPayload::build($session->id, $saved->tokenId, $saved->agreement(), $initiatedBy, $reference, $callbackUrl, $this->gatewayCredentials, $this->timestamp()),
            )), $reference);
    }

    /**
     * Charge an Apple Pay token the merchant already decrypted, in a session that fixes the amount.
     *
     * Geidea's Apple Pay direct API takes only a decrypted token, so an encrypted one, or a wallet other
     * than Apple Pay, is refused before any request. Sent once, like every call that moves money: an
     * answer that never came is not a refusal, and the order is found afterwards by its merchant
     * reference. `orderReference` is required and is the session's merchant reference.
     *
     * @throws InvalidArgumentException When the wallet is not Apple Pay or the token is not decrypted.
     */
    public function chargeWallet(WalletChargeRequest $request): PaymentResult
    {
        $token = $request->token;

        if ($request->wallet !== WalletType::ApplePay || ! $token instanceof DecryptedWalletToken) {
            throw new InvalidArgumentException('Geidea supports only merchant-decrypted Apple Pay tokens (DecryptedWalletToken).');
        }

        $amount = GeideaAmount::fromMoney($request->money);
        $reference = $this->requireReference($request->orderReference);
        $session = $this->session(new GeideaSessionRequest(
            amount: $amount,
            merchantReferenceId: $reference,
            callbackUrl: $this->callbackUrl(null),
            operation: GeideaPaymentOperation::forCapture($request->capture),
            language: $this->language(null),
        ));

        return blank($session->id)
            ? $this->sessionFailure($session)
            : $this->chargeResult($this->outcome($this->client->send(
                GeideaEndpoint::ApplePay,
                ApplePayPayload::build($session->id, $token, $amount),
            )), $reference);
    }

    /**
     * Look up an order by its Geidea order id.
     *
     * @param  string  $transactionId  The Geidea order id.
     *
     * @throws GatewayRequestException When Geidea has no such order or cannot be read: an unreadable answer is never proof that no order exists.
     */
    public function getTransaction(string $transactionId): TransactionSnapshot
    {
        $lookup = GeideaLookupReader::read($this->client->read(GeideaEndpoint::Order, '/'.rawurlencode($transactionId)));
        $order = $lookup->order();

        return $order instanceof GeideaOrder
            ? $this->snapshot($order)
            : throw $this->lookupFailure($lookup, 'get transaction');
    }

    /**
     * Find an order by the merchant reference it was opened under.
     *
     * When one reference carries several orders (a payer retried on the same page) the one that took
     * money wins, then one still open, then the most recent. Null only when Geidea says it has none.
     *
     * @param  string  $query  The merchant reference the order was opened under.
     *
     * @throws GatewayRequestException When Geidea cannot be read: an unreadable answer is never proof that no order exists.
     */
    public function searchTransaction(string $query): ?TransactionSnapshot
    {
        $order = $this->lookupByReference($query)->order();

        return $order instanceof GeideaOrder ? $this->snapshot($order) : null;
    }

    /**
     * Find the order under a merchant reference that took or holds money, to adopt a charge whose
     * response was lost instead of repeating it.
     *
     * Null means nothing under the reference settled, and a caller reads that as leave to charge again.
     * So when the best order under the reference is still open or cannot be read, which may yet take
     * money, this throws instead: it is not yet known whether the payer paid.
     *
     * @throws GatewayRequestException When Geidea cannot be read, or the best order under the reference is still open.
     */
    public function findSuccessfulTransactionByReference(string $reference): ?TransactionSnapshot
    {
        $snapshot = $this->searchTransaction($reference);

        return match (true) {
            ! $snapshot instanceof TransactionSnapshot => null,
            in_array($snapshot->status, [PaymentStatus::Authorized, PaymentStatus::Captured], true) => $snapshot,
            $snapshot->status === PaymentStatus::Pending => throw new GatewayRequestException(
                status: 0,
                responseBody: '',
                message: 'find transaction: the order under this reference is still open, so it is not yet known whether it was paid.',
            ),
            default => null,
        };
    }

    /**
     * List every order opened under a merchant reference, newest first.
     *
     * @return list<TransactionSnapshot>
     *
     * @throws GatewayRequestException When Geidea cannot be read.
     */
    public function listTransactionsByReference(string $reference): array
    {
        return array_map($this->snapshot(...), $this->lookupByReference($reference)->orders);
    }

    /**
     * Verify Geidea's signed callback and parse it into an event.
     *
     * Geidea signs a callback with HMAC-SHA256 over the public key, the order amount (two decimals), the
     * currency, Geidea's order id, the order status, the merchant reference and the callback timestamp,
     * keyed with the API password (or the configured callback secret), and sends the signature in the
     * body. Headers are not used. A callback missing any signed field, or whose amount cannot be read
     * exactly, is unverified. The event's status is the callback's claim: confirm it with
     * {@see getTransaction()} before releasing goods. Only the order's `status` is signed, so a callback
     * whose status is not "Success" is read as pending whatever its unsigned detail says, and the caller
     * looks the order up.
     *
     * @param  array<string, string|array<int, string>>  $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): WebhookEvent
    {
        $payload = Value::array(json_decode($rawBody, true));
        $order = GeideaOrder::fromBody($payload);

        return new WebhookEvent(
            verified: $this->callbackIsSigned($payload, $order),
            eventType: Value::nullableString($payload['callbackType'] ?? null) ?? 'order',
            transactionId: $order?->orderId,
            status: $order?->callbackState()->toPaymentStatus(),
            payload: GeideaOrder::withoutSensitive($payload),
        );
    }

    /**
     * Pay a keyed-in card in an open session: initiate authentication, authenticate the payer, then pay,
     * stopping before the charge unless the payer step is cleared.
     */
    private function payWithCard(GeideaCardChargeRequest $request, string $sessionId, ?string $callbackUrl): PaymentResult
    {
        $initiated = $this->outcome($this->client->send(GeideaEndpoint::InitiateAuthentication, DirectCardPayload::initiate($request, $sessionId, $callbackUrl)));
        $orderId = Value::string($initiated->payload['orderId'] ?? null);

        if (! $initiated->accepted() || $orderId === '') {
            return $this->chargeResult($initiated, $request->orderReference);
        }

        $authenticated = $this->outcome($this->client->send(GeideaEndpoint::AuthenticatePayer, DirectCardPayload::authenticate($request, $sessionId, $orderId)));
        $threeDSecureId = Value::string($authenticated->payload['threeDSecureId'] ?? null);

        if (! $authenticated->accepted()) {
            return $this->chargeResult($authenticated, $request->orderReference);
        }

        if ($threeDSecureId === '') {
            return $this->abandoned($orderId, 'three_ds_missing', 'Geidea gave no 3-D Secure id, so the card was not charged and the order was cancelled.');
        }

        return match (GeideaPayerStep::cleared($request->moto, $authenticated) && ! GeideaPayerStep::challenges($authenticated)) {
            true => $this->chargeResult($this->outcome($this->client->send(
                GeideaEndpoint::Pay,
                DirectCardPayload::pay($request, $sessionId, $orderId, $threeDSecureId),
            )), $request->orderReference),
            false => $this->abandoned($orderId, 'three_ds_challenge_required', 'The card needs a 3-D Secure challenge, so it was not charged and the order was cancelled.'),
        };
    }

    /**
     * Cancel an order whose payment was initiated but never paid, so it does not stay in progress, and
     * report the charge as declined. A failed cancel changes nothing: the payment was already refused.
     */
    private function abandoned(string $orderId, string $code, string $message): PaymentResult
    {
        $this->outcome($this->client->send(GeideaEndpoint::Cancel, OrderOperationPayload::cancel($orderId)), emptyAnswerIsSuccess: true);

        return new PaymentResult(
            success: false,
            status: PaymentStatus::Declined,
            transactionId: $orderId,
            code: $code,
            message: $message,
        );
    }

    /**
     * Open a session and read the answer; a transport failure or non-JSON answer is no answer.
     */
    private function session(GeideaSessionRequest $request): GeideaSession
    {
        $reply = $this->client->send(
            GeideaEndpoint::CreateSession,
            SessionPayload::build($request, $this->gatewayCredentials, $this->timestamp()),
        );

        return $reply instanceof GeideaReply ? GeideaSession::fromBody($reply->body) : GeideaSession::noAnswer();
    }

    /**
     * The lookup of the orders under a merchant reference; reached only when Geidea answered about them.
     *
     * @throws GatewayRequestException When Geidea cannot be read.
     */
    private function lookupByReference(string $reference): GeideaLookup
    {
        $lookup = GeideaLookupReader::read(
            $this->client->read(GeideaEndpoint::Order, '', ['MerchantReferenceId' => $reference]),
            $reference,
        );

        return $lookup->reached ? $lookup : throw $this->lookupFailure($lookup, 'search transaction');
    }

    /**
     * The exception for a lookup that found no order: not found when Geidea answered, unreadable when
     * it did not.
     */
    private function lookupFailure(GeideaLookup $lookup, string $context): GatewayRequestException
    {
        return new GatewayRequestException(
            status: $lookup->reached ? 404 : 0,
            responseBody: '',
            message: $context.($lookup->reached ? ': Geidea has no such order.' : ': Geidea could not be read, so it is not known whether the order exists.'),
        );
    }

    /**
     * Whether a callback carries Geidea's signature over the fields it names.
     *
     * @param  array<string, mixed>  $payload
     */
    private function callbackIsSigned(array $payload, ?GeideaOrder $order): bool
    {
        $amount = GeideaAmount::minorFromReported(data_get($payload, 'order.amount') ?? data_get($payload, 'order.totalAmount'));
        $timestamp = Value::nullableString($payload['timeStamp'] ?? $payload['timestamp'] ?? data_get($payload, 'order.timeStamp'));
        $signature = Value::nullableString($payload['signature'] ?? null);

        if (! $order instanceof GeideaOrder || blank($amount) || blank($timestamp)) {
            return false;
        }

        return GeideaSignature::matches(
            GeideaSignature::forCallback(
                $this->gatewayCredentials,
                $this->callbackSecret(),
                GeideaAmount::formatMinor($amount),
                Value::string($order->currency),
                $order->orderId,
                Value::string($order->status),
                Value::string($order->merchantReferenceId),
                $timestamp,
            ),
            $signature,
        );
    }

    /**
     * The secret callbacks are signed with: the configured callback secret, else the API password.
     */
    private function callbackSecret(): string
    {
        return $this->gatewayCredentials->hasWebhookSecret()
            ? Value::string($this->gatewayCredentials->webhookSecret)
            : $this->gatewayCredentials->sharedSecret;
    }

    /**
     * The callback URL a call carries: the given one, else `extra.callback_url`, else none.
     */
    private function callbackUrl(?string $given): ?string
    {
        return filled($given) ? $given : Value::nullableString($this->gatewayCredentials->extra('callback_url'));
    }

    /**
     * The two-letter language for Geidea's pages: Arabic for an `ar` locale, English otherwise.
     */
    private function language(?string $locale): string
    {
        return str_starts_with(strtolower($locale ?? $this->gatewayCredentials->locale), 'ar') ? 'ar' : 'en';
    }

    /**
     * The merchant reference a session is opened under, which Geidea needs to be unique per session and
     * which a lost response is looked up by, so a blank one is refused before any request.
     *
     * @throws GatewayRequestException When no order reference was given.
     */
    private function requireReference(?string $reference): string
    {
        return filled($reference) ? $reference : throw new GatewayRequestException(
            status: 0,
            responseBody: '',
            message: 'A Geidea payment needs an order reference: it is the merchant reference the order is looked up by.',
        );
    }

    /**
     * The UTC timestamp Geidea signs and expects, from the injected clock.
     */
    private function timestamp(): string
    {
        return GeideaSignature::timestamp(($this->clock)());
    }
}
