<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\HostedFields;

use DateTimeImmutable;
use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Command\HostedFieldsSessionRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthEnrollRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthSetupRequest;
use Hyprpay\Payments\Domain\Command\ValidatePayerAuthRequest;
use Hyprpay\Payments\Domain\Contract\EventDispatcher;
use Hyprpay\Payments\Domain\Contract\PaymentGatewayInterface;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Event\HostedFieldsCharged;
use Hyprpay\Payments\Domain\Event\PaymentCharged;
use Hyprpay\Payments\Domain\Event\PaymentEvent;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\Exception\PaymentVerificationException;
use Hyprpay\Payments\Domain\Exception\UnsupportedOperationException;
use Hyprpay\Payments\Domain\Result\CheckoutSession;
use Hyprpay\Payments\Domain\Result\IssuedHostedFieldsSession;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Domain\Result\PayerAuthSetupResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\ValueObject\BillingAddress;
use Hyprpay\Payments\Domain\ValueObject\BrowserDeviceData;
use Hyprpay\Payments\Domain\ValueObject\CybersourceEci;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\Payloads\ConsumerAuthentication;
use Hyprpay\Payments\Infrastructure\Support\Value;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs a hosted card fields payment: start the session, then 3-D Secure and the charge.
 *
 * The merchant's server calls {@see start()} to mint a session and its signed client token; the
 * payer's browser then drives {@see context()}, {@see setupPayerAuth()},
 * {@see enrollPayerAuth()}, {@see validatePayerAuth()}, and {@see pay()} through the package's
 * hosted fields routes (or the application calls them directly with a verified session). Every
 * amount, reference, and flag comes from the session, never from what the browser posts.
 *
 * Two rules make it safe to let a browser drive a charge:
 *
 *  - The only 3-D Secure proof a charge carries is the result this server itself received from
 *    CyberSource during enrollment or validation, stored per session and per transient token
 *    (keyed by a SHA-256 hash of the whole token) and sent as {@see ChargeRequest::$payerAuthResult},
 *    whose fingerprint the gateway checks against the charge's token. A result earned with one
 *    card never counts for another, and cryptogram fields posted by the browser are never read.
 *  - {@see pay()} runs at most once per session. It holds a cache lock while charging, uses the
 *    session id as the gateway idempotency key, and stores the outcome so a retry replays it
 *    instead of charging again. An outcome that is lost on the way back is stored and reported
 *    as pending, never as failed, so the payer is not invited to pay twice. Monitoring cannot
 *    change that outcome: the charge runs on a driver that dispatches no events, the outcome is
 *    stored first, and the charge events are dispatched after it, a failing listener being
 *    logged rather than thrown. An event a listener threw on is dispatched again later (see
 *    {@see announceOwed()}), so listeners must be idempotent.
 *
 * State lives in the injected cache, which must be shared between the web servers and support
 * atomic locks. Only CyberSource Unified Checkout supports hosted fields; a session for any other
 * gateway is refused with {@see UnsupportedOperationException}.
 */
final readonly class HostedFieldsCheckout
{
    private const KEY_PREFIX = 'hyprpay:hosted-fields:';

    /**
     * The longest a session may live, in seconds; a longer configured lifetime is cut to this.
     */
    public const MAX_TTL_SECONDS = 86400;

    /**
     * The shortest time a pay outcome is kept, in seconds; it is also kept until its session expires.
     */
    private const OUTCOME_MIN_TTL_SECONDS = 86400;

    /**
     * HTTP statuses that prove the gateway refused a charge without processing it.
     *
     * A 400 proves it too, except when its reason is {@see DUPLICATE_REQUEST}, and so does a 401
     * or 403, which refuses the merchant's own credentials
     * ({@see GatewayRequestException::isMerchantCredentialFailure()}) and is handled on its own.
     * Every other status (409, 408, 429, a 5xx) leaves the outcome unclear.
     */
    private const REFUSED_STATUSES = [404, 422];

    /**
     * The 400 reason CyberSource gives for a request it has already seen, whose outcome is the earlier one's.
     */
    private const DUPLICATE_REQUEST = 'DUPLICATE_REQUEST';

    /**
     * The events announcing a charge, in the order they are dispatched.
     *
     * @var list<class-string<PaymentEvent>>
     */
    private const CHARGE_EVENTS = [PaymentCharged::class, HostedFieldsCharged::class];

    private const PAYER_AUTH_AUTHENTICATED = 'authenticated';

    private const PAYER_AUTH_CHALLENGE = 'challenge';

    private const PAYER_AUTH_FAILED = 'failed';

    /**
     * The CyberSource status of a completed, successful 3-D Secure authentication.
     */
    private const STATUS_AUTHENTICATED = 'AUTHENTICATION_SUCCESSFUL';

    /**
     * The CyberSource status of an enrollment that asks the payer for a challenge.
     */
    private const STATUS_CHALLENGE = 'PENDING_AUTHENTICATION';

    /**
     * @param  PaymentGatewayFactory  $gateways  Builds the drivers the payment runs on.
     * @param  HostedFieldsTokens  $tokens  Signs the session into the client token.
     * @param  CacheRepository  $cache  Shared cache holding 3-D Secure results, pay outcomes, locks, and the origins whose sessions can still be called.
     * @param  EventDispatcher|null  $events  Dispatcher for the charge's {@see PaymentCharged} and {@see HostedFieldsCharged}, or null to dispatch neither.
     * @param  int  $ttlSeconds  How long a session and its client token stay valid, at most {@see MAX_TTL_SECONDS}.
     * @param  int  $payLockSeconds  How long a charge may hold the session's pay lock: longer than the transport can take to answer, retries included.
     * @param  int  $maxEnrollments  How many 3-D Secure enrollments one session may start.
     * @param  LoggerInterface|null  $logger  Logger for what the checkout handles instead of throwing (an error raised by the charge, a charge with no known outcome, a listener that fails on a charge event), or null to log nothing.
     */
    public function __construct(
        private PaymentGatewayFactory $gateways,
        private HostedFieldsTokens $tokens,
        private CacheRepository $cache,
        private ?EventDispatcher $events = null,
        private int $ttlSeconds = 1800,
        private int $payLockSeconds = 120,
        private int $maxEnrollments = 5,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * Start a session: bind it to the page's origin, create its first capture context, and sign it.
     *
     * Called on the merchant's server. The returned client token and capture context go to the
     * page ({@see IssuedHostedFieldsSession::toArray()}); the token is the only credential the
     * browser ever holds, and the merchant's gateway credentials never leave the server. The
     * origin is also remembered so the routes can answer the browser's CORS preflight, which
     * carries no token, for that origin alone: for the session's lifetime and a day after it,
     * and for as long as its pay outcome is kept (see {@see rememberOrigin()}).
     *
     * The session lives for the configured lifetime, cut to {@see MAX_TTL_SECONDS}. Start one
     * only for an order with no pay outcome yet: a new session is a new charge, so an order whose
     * last session ended pending must be settled first.
     *
     * @throws InvalidArgumentException When the reference is blank, the amount is not positive, or the origin is not a bare http(s) origin.
     * @throws UnsupportedOperationException When the gateway is not CyberSource Unified Checkout.
     */
    public function start(HostedFieldsSessionRequest $request): IssuedHostedFieldsSession
    {
        $origin = HostedFieldsSession::normalizeOrigin($request->origin);

        if ($origin === null) {
            throw new InvalidArgumentException("Hosted fields need a bare http(s) origin such as https://shop.example.com, got '{$request->origin}'.");
        }

        if (blank($request->reference) || $request->money->minorAmount <= 0) {
            throw new InvalidArgumentException('Hosted fields need an order reference and a positive amount.');
        }

        $session = new HostedFieldsSession(
            id: bin2hex(random_bytes(16)),
            reference: $request->reference,
            money: $request->money,
            gateway: $request->gateway,
            origin: $origin,
            expiresAt: new DateTimeImmutable('@'.(time() + min($this->ttlSeconds, self::MAX_TTL_SECONDS))),
            capture: $request->capture,
            requirePayerAuth: $request->requirePayerAuth,
            returnUrl: $request->returnUrl,
        );

        $captureContext = $this->context($session);

        $this->rememberOrigin($origin, $session->expiresAt->getTimestamp() + self::OUTCOME_MIN_TTL_SECONDS);

        return new IssuedHostedFieldsSession($session, $this->tokens->issue($session), $captureContext);
    }

    /**
     * Whether a session that can still be called is bound to this origin, so its CORS preflight may be answered.
     *
     * A preflight request carries no client token, so the session cannot be checked; this is
     * the narrowest answer available: an origin some session was started for, while that session
     * is live or its pay outcome may still be replayed (see {@see rememberOrigin()}). The client
     * token and the `Origin` check on the call that follows stay the real gate.
     *
     * @param  string|null  $origin  The preflight request's `Origin` header.
     */
    public function allowsOrigin(?string $origin): bool
    {
        $normalized = HostedFieldsSession::normalizeOrigin($origin);

        return $normalized !== null && $this->cache->has($this->originKey($normalized));
    }

    /**
     * Keep an origin allowed for CORS preflight until the given time, never for less than it already was.
     *
     * A browser sends a preflight before every call to the routes, including a pay call that
     * replays a stored outcome after the session has expired and a step refused with
     * `session_expired`. Without an answer to it, the page sees a network error instead. So the
     * origin is kept for as long as a pay outcome can live: {@see start()} keeps it until the
     * session expires plus {@see OUTCOME_MIN_TTL_SECONDS}, which covers a charge made at the last
     * moment, and {@see storeOutcome()} keeps it until the outcome itself expires. The key holds
     * that time, and a session started later only ever moves it later, so one with a shorter
     * lifetime never cuts short the time an earlier session's outcome is kept.
     *
     * @param  string  $origin  The normalized origin.
     * @param  int  $until  Unix time until which preflight from the origin is answered.
     */
    private function rememberOrigin(string $origin, int $until): void
    {
        $key = $this->originKey($origin);

        if (Value::int($this->cache->get($key)) >= $until) {
            return;
        }

        $this->cache->put($key, $until, $until - time());
    }

    /**
     * Create a fresh Microform capture context bound to the session's origin.
     *
     * A capture context is short-lived, so the page asks for a new one when it renders the fields
     * rather than relying on the one {@see start()} returned.
     *
     * @throws UnsupportedOperationException When the session's gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired or has already been paid.
     */
    public function context(HostedFieldsSession $session): CheckoutSession
    {
        return $this->microform($session)->createMicroformSession(new CheckoutSessionRequest(
            money: $session->money,
            targetOrigins: [$session->origin],
            orderReference: $session->reference,
        ));
    }

    /**
     * Prime 3-D Secure device data collection for the card behind the transient token.
     *
     * @param  string  $transientToken  Transient token Microform minted for the payer's card.
     *
     * @throws UnsupportedOperationException When the session's gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired or has already been paid.
     */
    public function setupPayerAuth(HostedFieldsSession $session, string $transientToken): PayerAuthSetupResult
    {
        return $this->gateway($session)->setupPayerAuth(new PayerAuthSetupRequest(
            transientToken: $transientToken,
            orderReference: $session->reference,
        ));
    }

    /**
     * Enroll the card in 3-D Secure for the session's amount, and keep the server's own result.
     *
     * A frictionless pass is stored as the proof {@see pay()} will use for this transient token; a
     * pending challenge is stored with its authentication transaction id so
     * {@see validatePayerAuth()} can finish it; anything else is stored as failed (see
     * {@see payerAuthState()}). The returned result reports what was stored: one the server
     * stored as failed is not a success, whatever the gateway's own flag said.
     *
     * Each session may start only a limited number of enrollments, counted before the gateway is
     * called, so a page cannot be used to run card after card through 3-D Secure. Each counted
     * enrollment is indexed under its number, so the session's records can all be deleted once
     * it is paid ({@see forgetPayerAuth()}).
     *
     * @param  string  $transientToken  Transient token Microform minted for the payer's card.
     * @param  string|null  $referenceId  Device data collection reference id from {@see setupPayerAuth()}.
     * @param  BrowserDeviceData|null  $device  Browser device data for the issuer's risk assessment.
     * @param  BillingAddress|null  $billTo  Payer-entered billing address; send the same one to {@see pay()}.
     * @param  string|null  $deviceFingerprintId  Device fingerprint session id for fraud screening.
     *
     * @throws UnsupportedOperationException When the session's gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired, has already been paid, or has used up its enrollments.
     */
    public function enrollPayerAuth(
        HostedFieldsSession $session,
        string $transientToken,
        ?string $referenceId = null,
        ?BrowserDeviceData $device = null,
        ?BillingAddress $billTo = null,
        ?string $deviceFingerprintId = null,
    ): PayerAuthResult {
        $gateway = $this->gateway($session);
        $enrollment = $this->countEnrollment($session);

        $this->cache->put($this->payerAuthIndexKey($session, $enrollment), $this->payerAuthKey($session, $transientToken), $session->expiresAt);

        $result = $gateway->enrollPayerAuth(new PayerAuthEnrollRequest(
            transientToken: $transientToken,
            money: $session->money,
            orderReference: $session->reference,
            returnUrl: $session->returnUrl,
            referenceId: $referenceId,
            billTo: $billTo,
            deviceFingerprintId: $deviceFingerprintId,
            device: $device,
        ));

        $state = $this->payerAuthState($result, challengeAllowed: true);
        $stored = $this->asStored($result, $state, null);

        $this->rememberPayerAuth($session, $transientToken, $state, $stored);

        return $stored;
    }

    /**
     * Finish a 3-D Secure challenge and keep the server's own result.
     *
     * Only a card whose stored state is a pending challenge can be validated, so a failed or
     * already authenticated result can never be turned into a new one. The authentication
     * transaction id is the one this server received when it enrolled this transient token;
     * nothing the browser or the issuer's return page posts is read. A validation that does not
     * prove authentication is stored as failed, and the returned result reports what was stored.
     *
     * @param  string  $transientToken  Transient token the challenge was started for.
     *
     * @throws HostedFieldsException When the session has expired or has already been paid, the card's authentication failed, or the card has no challenge in progress in this session.
     * @throws UnsupportedOperationException When the session's gateway does not support hosted fields.
     */
    public function validatePayerAuth(HostedFieldsSession $session, string $transientToken): PayerAuthResult
    {
        $gateway = $this->gateway($session);
        $authenticationTransactionId = $this->pendingChallenge($this->payerAuthRecord($session, $transientToken));

        $result = $gateway->validatePayerAuth(new ValidatePayerAuthRequest(
            authenticationTransactionId: $authenticationTransactionId,
            money: $session->money,
            transientToken: $transientToken,
            orderReference: $session->reference,
        ));

        $state = $this->payerAuthState($result, challengeAllowed: false);
        $stored = $this->asStored($result, $state, $authenticationTransactionId);

        $this->rememberPayerAuth($session, $transientToken, $state, $stored);

        return $stored;
    }

    /**
     * Charge the session's amount to the card behind the transient token, at most once per session.
     *
     * Runs under a per-session lock; a second call while the first is charging is refused with
     * {@see HostedFieldsError::InProgress}. Once a charge has an outcome, every later call
     * replays it without touching the gateway, so a retried request or a double-submitted form
     * cannot charge twice. A declined charge is an outcome too: retrying with another card needs
     * a new session. A stored outcome is replayed even after the session has expired, so a retry
     * that arrives late still gets the first answer; an expired session with no outcome is
     * refused. The outcome is kept until the session expires and for at least a day.
     *
     * The 3-D Secure proof is only the result stored for this transient token (see
     * {@see enrollPayerAuth()} and {@see validatePayerAuth()}), sent as
     * {@see ChargeRequest::$payerAuthResult}: the gateway checks it was obtained for this token
     * and builds the charge's consumer-authentication fields and commerce indicator from it. With
     * {@see HostedFieldsSession::$requirePayerAuth} on, a charge without a successful stored
     * result is refused; with it off, a card that was never enrolled is charged without 3-D Secure
     * and with no proof, but one whose authentication failed or is still mid-challenge is still
     * refused.
     *
     * The charge is sent with the session id as the idempotency key and merchant transaction id.
     * A charge the gateway gave no outcome for (its answer was lost, or CyberSource said it timed
     * out) comes back from the driver as {@see PaymentStatus::Pending} with
     * {@see PaymentResult::$outcomeUnknown} set, and is stored, logged, and replayed as such. A
     * charge that raises an error is failed only when the gateway refused it outright: HTTP 404,
     * 422, a 400 other than a duplicate request, or a 401 or 403 refusing the merchant's own
     * credentials, which is logged as a configuration error. Any other error, including a 409 or
     * a duplicate request, a 429, a 5xx the driver does not read as an unknown outcome, or a
     * connection failure, leaves the answer unknown, and the outcome is pending with the outcome
     * unknown too. Settle a pending outcome before taking another payment, by looking it up with the
     * order reference or by a timeout void or reversal keyed on the session id. Once the outcome
     * is stored, every 3-D Secure record the session holds is deleted, the card that paid and
     * any other card it enrolled ({@see forgetPayerAuth()}), so no cryptogram is kept past the
     * session's one charge.
     *
     * The charge runs on a driver that dispatches no events, so no listener can turn it into an
     * error. Once the outcome is stored, the checkout dispatches {@see PaymentCharged} (when the
     * driver returned a result) and {@see HostedFieldsCharged} itself, each once. A listener that
     * throws is logged and its event stays owed: it is dispatched again on the next call for the
     * session, or by {@see announceOwed()}, until it goes through; the outcome is returned either
     * way.
     *
     * @param  string  $transientToken  Transient token Microform minted for the payer's card.
     * @param  BillingAddress|null  $billTo  Payer-entered billing address; the same one sent to {@see enrollPayerAuth()}.
     * @param  string|null  $deviceFingerprintId  Device fingerprint session id for fraud screening.
     *
     * @throws HostedFieldsException When the session has expired without an outcome, another charge is in flight, or the 3-D Secure proof is missing or failed.
     * @throws UnsupportedOperationException When the session's gateway does not support hosted fields.
     * @throws LogicException When the cache store cannot take locks.
     */
    public function pay(
        HostedFieldsSession $session,
        string $transientToken,
        ?BillingAddress $billTo = null,
        ?string $deviceFingerprintId = null,
    ): PaymentResult {
        $this->guardGateway($session);
        $lock = $this->payLock($session);

        if (! $lock->get()) {
            throw HostedFieldsException::because(HostedFieldsError::InProgress);
        }

        try {
            return $this->replay($session)
                ?? $this->charge($session, $transientToken, $billTo, $deviceFingerprintId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Dispatch again, from the server, the charge events a session's stored outcome still owes; returns how many went through.
     *
     * A charge event that a listener threw on stays owed, and {@see pay()} dispatches it again
     * on the session's next pay call. That call only comes when the payer's page calls pay
     * again, so call this from the merchant's server (a scheduled job, or once a broken listener
     * is fixed) to deliver an owed event without the payer. It reads the stored outcome and
     * dispatches each owed event as {@see pay()} does: a listener that throws is logged and its
     * event stays owed. It never calls the gateway, and works on an expired session for as long
     * as its outcome is kept. Pass the session {@see start()} returned, or the one
     * {@see HostedFieldsTokens::verifyIgnoringExpiry()} reads from its client token.
     *
     * It returns how many owed events went through on this call. That is 0 when the session has
     * no stored outcome, owes nothing, every owed event failed again, or a pay call for the
     * session holds its lock right now (that call dispatches them itself): it takes the
     * session's pay lock, so it never dispatches an event while a pay call does.
     *
     * The record of owed events is kept with the outcome, until the session expires and for at
     * least a day. An event still owed after that is never dispatched; reconciliation is the
     * backstop (look the charge up by the order reference, or read your gateway webhooks).
     *
     * @throws LogicException When the cache store cannot take locks.
     */
    public function announceOwed(HostedFieldsSession $session): int
    {
        $lock = $this->payLock($session);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $outcome = $this->storedOutcome($session);

            return blank($outcome) ? 0 : $this->announce($session, ...$outcome);
        } finally {
            $lock->release();
        }
    }

    /**
     * Send the one charge a session is allowed, then store and announce its outcome.
     *
     * The charge goes through a driver built without the event decorator. A charge the gateway
     * gave no outcome for is not an exception: the driver returns it as pending with the outcome
     * unknown, and it is stored like any other result. Every exception the driver still raises is
     * caught on purpose: once the request may have reached the gateway, a failure leaves the
     * outcome unknown, and an unknown outcome must be reported as pending rather than surfacing
     * as an error the payer would retry. Only a refusal of the merchant's credentials or one from
     * the allowlist in {@see refused()} proves nothing was charged.
     *
     * The one exception is a {@see PaymentVerificationException}: the gateway raises it before
     * any HTTP call when the stored 3-D Secure result is not proof for this transient token
     * (see {@see ChargeRequest::$payerAuthResult}). Nothing was sent, so no outcome is stored and
     * the session stays payable; the charge is refused as needing 3-D Secure again.
     *
     * @throws HostedFieldsException When the session has expired, or the 3-D Secure proof is missing, failed, or refused by the gateway.
     */
    private function charge(
        HostedFieldsSession $session,
        string $transientToken,
        ?BillingAddress $billTo,
        ?string $deviceFingerprintId,
    ): PaymentResult {
        $this->guardLive($session);

        $proof = $this->payerAuthProof($session, $transientToken);
        $gateway = $this->gateways->withoutEvents()->make($session->gateway);
        $request = new ChargeRequest(
            transientToken: $transientToken,
            money: $session->money,
            capture: $session->capture,
            orderReference: $session->reference,
            billTo: $billTo,
            deviceFingerprintId: $deviceFingerprintId,
            idempotencyKey: $session->id,
            merchantTransactionId: $session->id,
            payerAuthResult: $proof,
        );

        $throwable = null;

        try {
            $result = $gateway->charge($request);
        } catch (PaymentVerificationException) {
            throw HostedFieldsException::because(HostedFieldsError::PayerAuthRequired);
        } catch (Throwable $throwable) {
            $result = $this->unansweredCharge($throwable);
        }

        $answered = ! $throwable instanceof Throwable;
        $unannounced = $this->chargeEvents($answered);

        $this->storeOutcome($session, $result, $answered, $unannounced);
        $this->cache->forget($this->payerAuthKey($session, $transientToken));
        $this->forgetPayerAuth($session);
        $this->reportCharge($session, $result, $throwable);
        $this->announce($session, $result, $answered, $unannounced);

        return $result;
    }

    /**
     * Log what a charge leaves for an operator to act on, once its outcome is stored.
     *
     * A refusal of the merchant's own credentials (HTTP 401 or 403) is logged as an error: the
     * gateway configuration must be fixed before any payment can go through. Any other error the
     * charge raised is a warning, and so is a result the driver returned with no known outcome,
     * which must be settled before another payment is taken for the order. A charge the driver
     * answered with an outcome is not logged.
     *
     * @param  Throwable|null  $failure  The error the charge raised, or null when the driver returned a result.
     */
    private function reportCharge(HostedFieldsSession $session, PaymentResult $result, ?Throwable $failure): void
    {
        $context = ['session' => $session->id, 'order' => $session->reference, 'status' => $result->status->value];

        if ($failure instanceof GatewayRequestException && $failure->isMerchantCredentialFailure()) {
            $this->report('error', 'gateway.hosted_fields.merchant_credentials_rejected', [...$context, 'exception' => $failure]);

            return;
        }

        if ($failure instanceof Throwable) {
            $this->report('warning', 'gateway.hosted_fields.charge_error', [...$context, 'exception' => $failure]);

            return;
        }

        if ($result->outcomeUnknown) {
            $this->report('warning', 'gateway.hosted_fields.outcome_unknown', [...$context, 'transaction' => $result->transactionId]);
        }
    }

    /**
     * Log something the checkout handled instead of throwing, without letting the logger throw.
     *
     * It is only called once the charge's outcome is stored, and the payer must get that outcome
     * whatever happens next, so a logger that fails (an unwritable log file) is ignored too.
     *
     * @param  array<string, mixed>  $context
     */
    private function report(string $level, string $message, array $context): void
    {
        try {
            $this->logger?->log($level, $message, $context);
        } catch (Throwable) {
        }
    }

    /**
     * The events a new outcome owes: both for a result the driver returned, only
     * {@see HostedFieldsCharged} for a charge that raised an error, none without a dispatcher.
     *
     * @return list<class-string<PaymentEvent>>
     */
    private function chargeEvents(bool $answered): array
    {
        return match (true) {
            ! $this->events instanceof EventDispatcher => [],
            $answered => self::CHARGE_EVENTS,
            default => [HostedFieldsCharged::class],
        };
    }

    /**
     * Store a session's pay outcome with the charge events it still owes, and keep its origin allowed as long.
     *
     * @param  bool  $answered  Whether the driver returned the result (rather than raising an error).
     * @param  list<class-string<PaymentEvent>>  $unannounced  The charge events not yet dispatched successfully.
     */
    private function storeOutcome(HostedFieldsSession $session, PaymentResult $result, bool $answered, array $unannounced): void
    {
        $ttl = $this->outcomeTtl($session);

        $this->cache->put($this->key($session, 'outcome'), [
            'success' => $result->success,
            'status' => $result->status->value,
            'transactionId' => $result->transactionId,
            'code' => $result->code,
            'message' => $result->message,
            'outcomeUnknown' => $result->outcomeUnknown,
            'answered' => $answered,
            'unannounced' => $unannounced,
        ], $ttl);
        $this->rememberOrigin($session->origin, time() + $ttl);
    }

    /**
     * Dispatch the charge events still owed, store which of them are still owed afterwards, and return how many went through.
     *
     * @param  list<class-string<PaymentEvent>>  $unannounced  The charge events not yet dispatched successfully.
     */
    private function announce(HostedFieldsSession $session, PaymentResult $result, bool $answered, array $unannounced): int
    {
        $remaining = array_values(array_filter(
            $unannounced,
            fn (string $event): bool => ! $this->dispatched($this->chargeEvent($event, $session, $result, $answered), $session),
        ));
        $delivered = count($unannounced) - count($remaining);

        if ($delivered === 0) {
            return 0;
        }

        $this->storeOutcome($session, $result, $answered, $remaining);

        return $delivered;
    }

    /**
     * Build one of the events that announce a charge.
     *
     * @param  class-string<PaymentEvent>  $event
     */
    private function chargeEvent(string $event, HostedFieldsSession $session, PaymentResult $result, bool $answered): ?PaymentEvent
    {
        return match ($event) {
            PaymentCharged::class => new PaymentCharged($session->gateway, $session->reference, $session->money, $result, $session->id),
            HostedFieldsCharged::class => new HostedFieldsCharged($session->gateway, $session->id, $session->reference, $session->money, $result, $answered),
            default => null,
        };
    }

    /**
     * Dispatch an event, reporting whether it went through.
     *
     * A listener's exception is logged and swallowed: the charge it announces already has a
     * stored outcome, which the payer must get whatever a listener does. The caller keeps the
     * event owed so the next pay call for the session, or {@see announceOwed()}, dispatches it
     * again.
     */
    private function dispatched(?PaymentEvent $event, HostedFieldsSession $session): bool
    {
        if (! $event instanceof PaymentEvent || ! $this->events instanceof EventDispatcher) {
            return true;
        }

        try {
            $this->events->dispatch($event);
        } catch (Throwable $throwable) {
            $this->report('error', 'gateway.hosted_fields.listener_failed', [
                'event' => class_basename($event),
                'session' => $session->id,
                'order' => $session->reference,
                'exception' => $throwable,
            ]);

            return false;
        }

        return true;
    }

    /**
     * The outcome a charge that threw stands for: failed when the gateway refused it, pending otherwise.
     *
     * A refusal of the merchant's own credentials (HTTP 401 or 403) is failed with no code, so
     * the payer is told only that the payment did not go through, never why the merchant's
     * account was refused. Another refusal ({@see refused()}) is failed with the gateway's
     * reason as its code. Anything else is pending with
     * {@see PaymentResult::$outcomeUnknown} set, like a charge the driver itself returned with no
     * known outcome.
     *
     * The result carries no message, so nothing the gateway or the transport said can reach the
     * payer through it or through a replay: whoever shows it uses the status's own wording. The
     * detail stays on the server. The gateway's error body, when there is one, is the result's
     * `raw` payload, which the charge events carry and the stored outcome does not; the error
     * itself is logged once the outcome is stored (see {@see reportCharge()}).
     */
    private function unansweredCharge(Throwable $throwable): PaymentResult
    {
        $raw = $throwable instanceof GatewayRequestException ? $throwable->response : [];

        if ($throwable instanceof GatewayRequestException && $throwable->isMerchantCredentialFailure()) {
            return new PaymentResult(success: false, status: PaymentStatus::Failed, raw: $raw);
        }

        if ($throwable instanceof GatewayRequestException && $this->refused($throwable)) {
            return new PaymentResult(
                success: false,
                status: PaymentStatus::Failed,
                code: Value::nullableString($raw['reason'] ?? null),
                raw: $raw,
            );
        }

        return new PaymentResult(
            success: false,
            status: PaymentStatus::Pending,
            code: 'outcome_unknown',
            raw: $raw,
            outcomeUnknown: true,
        );
    }

    /**
     * Whether the gateway's error answer proves it refused the charge without processing it.
     *
     * An allowlist, so an unclear answer is never read as a refusal: HTTP 404 and 422, and a 400
     * unless its reason is a duplicate request. A duplicate request (or a 409) means the gateway
     * already holds a request with this idempotency key, whose outcome is not known here. A 401
     * or 403 is checked before this, as a refusal of the merchant's credentials.
     */
    private function refused(GatewayRequestException $exception): bool
    {
        return in_array($exception->status, self::REFUSED_STATUSES, true)
            || ($exception->status === 400 && ($exception->response['reason'] ?? null) !== self::DUPLICATE_REQUEST);
    }

    /**
     * How long to keep a session's pay outcome: until the session expires, and at least a day.
     *
     * A replay must find the outcome for as long as the session's token can still reach
     * {@see pay()}, or a retry would be charged as a new payment.
     */
    private function outcomeTtl(HostedFieldsSession $session): int
    {
        return max($session->expiresAt->getTimestamp() - time(), self::OUTCOME_MIN_TTL_SECONDS);
    }

    /**
     * Count one more 3-D Secure enrollment for the session, refusing it past the limit, and return its number.
     *
     * The counter is created with the session's expiry and then incremented atomically, so two
     * enrollments sent at once cannot both slip under the limit, and each gets a number of its own.
     *
     * @throws HostedFieldsException When the session has used up its enrollments.
     */
    private function countEnrollment(HostedFieldsSession $session): int
    {
        $key = $this->key($session, 'enrollments');

        $this->cache->add($key, 0, $session->expiresAt);

        $enrollment = Value::int($this->cache->increment($key));

        if ($enrollment > $this->maxEnrollments) {
            throw HostedFieldsException::because(HostedFieldsError::TooManyAttempts);
        }

        return $enrollment;
    }

    /**
     * Delete every 3-D Secure record the session holds, and the index that lists them, once its outcome is stored.
     *
     * A session may enroll several cards before it pays with one of them, and each enrolled
     * card's record carries its cryptogram. {@see enrollPayerAuth()} indexes each record under
     * its enrollment's number, which the atomic counter hands out, so two enrollments sent at
     * once never overwrite each other's entry. Every number up to the counter (at most the
     * enrollment limit) is read, and its record and index entry are deleted.
     */
    private function forgetPayerAuth(HostedFieldsSession $session): void
    {
        $enrollments = min(Value::int($this->cache->get($this->key($session, 'enrollments'))), $this->maxEnrollments);

        for ($enrollment = 1; $enrollment <= $enrollments; $enrollment++) {
            $index = $this->payerAuthIndexKey($session, $enrollment);
            $record = Value::nullableString($this->cache->get($index));

            if (filled($record)) {
                $this->cache->forget($record);
            }

            $this->cache->forget($index);
        }
    }

    /**
     * The stored 3-D Secure result for this transient token, to send as the charge's proof.
     *
     * Only a result stored as authenticated is returned. Without a stored result, a session that
     * does not require 3-D Secure is charged with no proof (null).
     *
     * @throws HostedFieldsException When the proof is required and missing, still mid-challenge, or failed.
     */
    private function payerAuthProof(HostedFieldsSession $session, string $transientToken): ?PayerAuthResult
    {
        $record = $this->payerAuthRecord($session, $transientToken);

        return match ($record['state'] ?? null) {
            self::PAYER_AUTH_AUTHENTICATED => $this->storedPayerAuth($record),
            self::PAYER_AUTH_CHALLENGE => throw HostedFieldsException::because(HostedFieldsError::PayerAuthRequired, 'Finish the 3-D Secure challenge and validate it before paying.'),
            self::PAYER_AUTH_FAILED => throw HostedFieldsException::because(HostedFieldsError::PayerAuthFailed),
            default => $session->requirePayerAuth
                ? throw HostedFieldsException::because(HostedFieldsError::PayerAuthRequired)
                : null,
        };
    }

    /**
     * The state the server keeps for a 3-D Secure result, decided from an allowlist.
     *
     * Authenticated only when the result proves it (see {@see authenticates()}). A challenge only
     * when enrolling, on `PENDING_AUTHENTICATION` with a step-up URL to send the payer to; a
     * validation that asks for another challenge has not authenticated anyone. Every other
     * answer, including a status this code does not know, is failed.
     *
     * @param  bool  $challengeAllowed  Whether a pending challenge is an acceptable answer (enrollment only).
     */
    private function payerAuthState(PayerAuthResult $result, bool $challengeAllowed): string
    {
        $challenge = $challengeAllowed
            && $result->success
            && $result->status === self::STATUS_CHALLENGE
            && $result->requiresChallenge();

        return match (true) {
            $this->authenticates($result) => self::PAYER_AUTH_AUTHENTICATED,
            $challenge => self::PAYER_AUTH_CHALLENGE,
            default => self::PAYER_AUTH_FAILED,
        };
    }

    /**
     * Whether a result proves the cardholder was fully authenticated.
     *
     * The status must be `AUTHENTICATION_SUCCESSFUL`. When the result carries an ECI, only a fully
     * authenticated one (05, or 02 for Mastercard) counts; an attempted (06/01) or
     * not-authenticated ECI never does, whatever else the result carries. Without an ECI, the
     * result must carry the issuer's cryptogram: a CAVV or UCAF authentication data.
     */
    private function authenticates(PayerAuthResult $result): bool
    {
        $information = $result->consumerAuthenticationInformation;
        $eci = CybersourceEci::fromConsumerAuthentication($information);

        if (! $result->success || $result->status !== self::STATUS_AUTHENTICATED) {
            return false;
        }

        return $eci instanceof CybersourceEci
            ? $eci->isFullyAuthenticated()
            : filled($information['cavv'] ?? null) || filled($information['ucafAuthenticationData'] ?? null);
    }

    /**
     * The authentication transaction id of the card's pending challenge.
     *
     * @param  array<string, mixed>  $record  The card's stored 3-D Secure record.
     *
     * @throws HostedFieldsException When the card's authentication failed, or it has no challenge in progress.
     */
    private function pendingChallenge(array $record): string
    {
        $state = $record['state'] ?? null;
        $authenticationTransactionId = Value::nullableString($record['authenticationTransactionId'] ?? null);

        if ($state === self::PAYER_AUTH_FAILED) {
            throw HostedFieldsException::because(HostedFieldsError::PayerAuthFailed);
        }

        if ($state !== self::PAYER_AUTH_CHALLENGE || $authenticationTransactionId === null) {
            throw HostedFieldsException::because(HostedFieldsError::PayerAuthRequired, 'Only a card with a 3-D Secure challenge in progress can be validated.');
        }

        return $authenticationTransactionId;
    }

    /**
     * The result as the server stores it, so the caller is told what {@see pay()} will accept.
     *
     * Returned unchanged when the gateway's own reading agrees with the stored state and the
     * result names its authentication transaction id. Otherwise it is rebuilt to match: a result
     * stored as failed is not a success, the step-up URL and access token are kept only for a
     * challenge the server will validate, and a validation answer that omits the authentication
     * transaction id gets the one from enrollment, in its consumer-authentication block too, so
     * the charge still ties to that authentication. The fingerprint of the transient token the
     * gateway recorded is kept either way, so the result stays proof for that token alone.
     *
     * @param  string|null  $fallbackTransactionId  Authentication transaction id to use when the result carries none.
     */
    private function asStored(PayerAuthResult $result, string $state, ?string $fallbackTransactionId): PayerAuthResult
    {
        $success = $state !== self::PAYER_AUTH_FAILED;
        $challenge = $state === self::PAYER_AUTH_CHALLENGE;
        $authenticationTransactionId = $result->authenticationTransactionId ?? $fallbackTransactionId;

        if ($result->success === $success
            && $result->requiresChallenge() === $challenge
            && $result->authenticationTransactionId === $authenticationTransactionId) {
            return $result;
        }

        return new PayerAuthResult(
            success: $success,
            status: $result->status,
            stepUpUrl: $challenge ? $result->stepUpUrl : null,
            accessToken: $challenge ? $result->accessToken : null,
            authenticationTransactionId: $authenticationTransactionId,
            consumerAuthenticationInformation: [...$result->consumerAuthenticationInformation, 'authenticationTransactionId' => $authenticationTransactionId],
            raw: $result->raw,
            transientTokenFingerprint: $result->transientTokenFingerprint,
        );
    }

    /**
     * Store the server's own 3-D Secure result for this session and transient token, unless the session is already paid.
     *
     * The record holds the state {@see payerAuthState()} decided and only what a later step
     * reads: the success flag and status the gateway's proof check looks at, the fingerprint of
     * the transient token the result was obtained for, the authentication transaction id
     * {@see validatePayerAuth()} finishes a challenge with, and the consumer-authentication
     * fields the charge's fields and commerce indicator are built from
     * ({@see proofFields()}). Nothing else is kept: not the result's `accessToken`, `stepUpUrl`
     * or `raw` properties, nor the challenge fields of its consumer-authentication block
     * (`accessToken`, `stepUpUrl`, `acsUrl`, `pareq`). Only primitives are stored, so any cache
     * serializer can hold the record, and {@see storedPayerAuth()} rebuilds the result from it.
     * The record expires with the session.
     *
     * Once the session has a pay outcome its records are deleted ({@see forgetPayerAuth()}), so
     * an enrollment or validation that finishes after that, its gateway call having started
     * before the charge, does not write its record back.
     *
     * @param  PayerAuthResult  $result  The result as stored ({@see asStored()}).
     */
    private function rememberPayerAuth(HostedFieldsSession $session, string $transientToken, string $state, PayerAuthResult $result): void
    {
        if ($this->cache->has($this->key($session, 'outcome'))) {
            return;
        }

        $this->cache->put($this->payerAuthKey($session, $transientToken), [
            'state' => $state,
            'success' => $result->success,
            'status' => $result->status,
            'authenticationTransactionId' => $result->authenticationTransactionId,
            'consumerAuthenticationInformation' => $this->proofFields($result),
            'transientTokenFingerprint' => $result->transientTokenFingerprint,
        ], $session->expiresAt);
    }

    /**
     * The consumer-authentication fields a charge reads from a 3-D Secure result, and no others.
     *
     * The fields the payment's own consumer-authentication block is built from, as
     * {@see ConsumerAuthentication::fromResult()} returns them (`eci` and `specificationVersion`
     * under their payment names, `eciRaw` and `paSpecificationVersion`, which it reads back
     * unchanged), and the two the commerce indicator is read from, `indicator` and
     * `ecommerceIndicator` ({@see ConsumerAuthentication::commerceIndicator()}).
     *
     * @return array<string, mixed>
     */
    private function proofFields(PayerAuthResult $result): array
    {
        $information = $result->consumerAuthenticationInformation;

        return array_filter([
            ...ConsumerAuthentication::fromResult($result),
            'indicator' => $information['indicator'] ?? null,
            'ecommerceIndicator' => $information['ecommerceIndicator'] ?? null,
        ], filled(...));
    }

    /**
     * Rebuild the 3-D Secure result a record holds, with the fields the charge reads.
     *
     * Every field {@see rememberPayerAuth()} kept is restored, the transient token fingerprint
     * included, so the gateway can check the result was obtained for the charge's own token.
     * Only an authenticated record is rebuilt, and it never carries a step-up URL. A field the
     * record lacks is rebuilt as one that proves nothing (not a success, no fingerprint), which
     * the gateway refuses before any call.
     *
     * @param  array<string, mixed>  $record  The card's stored 3-D Secure record.
     */
    private function storedPayerAuth(array $record): PayerAuthResult
    {
        return new PayerAuthResult(
            success: ($record['success'] ?? false) === true,
            status: Value::string($record['status'] ?? null),
            authenticationTransactionId: Value::nullableString($record['authenticationTransactionId'] ?? null),
            consumerAuthenticationInformation: Value::array($record['consumerAuthenticationInformation'] ?? null),
            transientTokenFingerprint: Value::nullableString($record['transientTokenFingerprint'] ?? null),
        );
    }

    /**
     * The stored 3-D Secure record for this session and transient token, or empty when there is none.
     *
     * @return array<string, mixed>
     */
    private function payerAuthRecord(HostedFieldsSession $session, string $transientToken): array
    {
        return Value::array($this->cache->get($this->payerAuthKey($session, $transientToken)));
    }

    /**
     * The stored outcome of this session's charge, after dispatching any charge event it still owes.
     *
     * Returns null when the session has not been charged.
     */
    private function replay(HostedFieldsSession $session): ?PaymentResult
    {
        $outcome = $this->storedOutcome($session);

        if (blank($outcome)) {
            return null;
        }

        $this->announce($session, ...$outcome);

        return $outcome[0];
    }

    /**
     * The session's stored pay outcome: the result, whether the driver answered it, and the charge events it still owes.
     *
     * Returns null when the session has not been charged.
     *
     * @return array{PaymentResult, bool, list<class-string<PaymentEvent>>}|null
     */
    private function storedOutcome(HostedFieldsSession $session): ?array
    {
        $stored = Value::array($this->cache->get($this->key($session, 'outcome')));
        $status = PaymentStatus::tryFrom(Value::string($stored['status'] ?? null));

        if (! $status instanceof PaymentStatus) {
            return null;
        }

        $owed = Value::array($stored['unannounced'] ?? null);

        return [
            new PaymentResult(
                success: ($stored['success'] ?? false) === true,
                status: $status,
                transactionId: Value::nullableString($stored['transactionId'] ?? null),
                code: Value::nullableString($stored['code'] ?? null),
                message: Value::nullableString($stored['message'] ?? null),
                outcomeUnknown: ($stored['outcomeUnknown'] ?? false) === true,
            ),
            ($stored['answered'] ?? false) === true,
            array_values(array_filter(
                self::CHARGE_EVENTS,
                static fn (string $event): bool => in_array($event, $owed, true),
            )),
        ];
    }

    /**
     * The lock that serialises charges for one session.
     *
     * @throws LogicException When the cache store cannot take locks.
     */
    private function payLock(HostedFieldsSession $session): Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('Hosted fields need a cache store that supports atomic locks.');
        }

        return $store->lock($this->key($session, 'pay'), $this->payLockSeconds);
    }

    /**
     * The decorated driver for the session's gateway, after checking a step may still run.
     *
     * @throws UnsupportedOperationException When the gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired or has already been paid.
     */
    private function gateway(HostedFieldsSession $session): PaymentGatewayInterface
    {
        $this->guardStep($session);

        return $this->gateways->make($session->gateway);
    }

    /**
     * The bare CyberSource driver, for the Microform call the decorators do not proxy.
     *
     * @throws UnsupportedOperationException When the gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired or has already been paid.
     */
    private function microform(HostedFieldsSession $session): CybersourceUnifiedCheckoutGateway
    {
        $this->guardStep($session);

        return $this->gateways->cybersource();
    }

    /**
     * Refuse a step before the charge for a session that cannot run it.
     *
     * Once a pay outcome is stored the session is spent: nothing it could still do (a new capture
     * context, another card through 3-D Secure) can lead to a charge, so it is refused.
     *
     * @throws UnsupportedOperationException When the gateway does not support hosted fields.
     * @throws HostedFieldsException When the session has expired or has already been paid.
     */
    private function guardStep(HostedFieldsSession $session): void
    {
        $this->guardGateway($session);
        $this->guardLive($session);

        if ($this->cache->has($this->key($session, 'outcome'))) {
            throw HostedFieldsException::because(HostedFieldsError::SessionUsed);
        }
    }

    /**
     * Refuse a session whose gateway cannot run hosted fields.
     *
     * @throws UnsupportedOperationException When the gateway does not support hosted fields.
     */
    private function guardGateway(HostedFieldsSession $session): void
    {
        if ($session->gateway !== GatewayName::CybersourceUnifiedCheckout) {
            throw UnsupportedOperationException::forOperation($session->gateway, 'hosted fields');
        }
    }

    /**
     * Refuse a session that has expired.
     *
     * @throws HostedFieldsException When the session has expired.
     */
    private function guardLive(HostedFieldsSession $session): void
    {
        if ($session->isExpired()) {
            throw HostedFieldsException::because(HostedFieldsError::SessionExpired);
        }
    }

    /**
     * The cache key of the 3-D Secure record for a session and the SHA-256 hash of the whole transient token.
     */
    private function payerAuthKey(HostedFieldsSession $session, string $transientToken): string
    {
        return $this->key($session, 'payer-auth:'.hash('sha256', $transientToken));
    }

    /**
     * The cache key indexing the 3-D Secure record of one of the session's enrollments, by its number.
     */
    private function payerAuthIndexKey(HostedFieldsSession $session, int $enrollment): string
    {
        return $this->key($session, 'payer-auth-index:'.$enrollment);
    }

    /**
     * The cache key of one piece of a session's state.
     */
    private function key(HostedFieldsSession $session, string $suffix): string
    {
        return self::KEY_PREFIX.$session->id.':'.$suffix;
    }

    /**
     * The cache key holding until when an origin may be answered for CORS preflight.
     */
    private function originKey(string $origin): string
    {
        return self::KEY_PREFIX.'origin:'.hash('sha256', $origin);
    }
}
