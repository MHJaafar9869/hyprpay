# Payment operations

[← Back to the README](../../README.md)

## Dynamic Currency Conversion (DCC)

Let a foreign cardholder pay in their own currency at a rate you quote up front. Ask
CyberSource for a rate with `requestDccRate`, then thread the returned `DccQuote` into
the charge — `charge`, `capture`, `refund`, and `reverseAuthorization` all accept it, so
the *same* quoted rate is echoed across the whole lifecycle. Set `money` to the quote's
`convertedAmount` (the cardholder's billing currency); the original merchant amount and
exchange rate ride along on the quote.

```php
use Hyprpay\Payments\Domain\Command\DccRateRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Domain\Enum\GatewayName;

$cybersource = $factory->make(GatewayName::CybersourceUnifiedCheckout);

// 1. Quote a rate for 480.00 EGP against the cardholder's card.
$quote = $cybersource->requestDccRate(new DccRateRequest(
    money: Money::minor(48000, 'EGP'),
    cardNumber: '4111111111111111',
));

// 2. If DCC is offered, present $quote->convertedAmount to the cardholder, then charge it.
if ($quote->offered) {
    $result = $cybersource->charge(new ChargeRequest(
        transientToken: $tokenFromWidget,
        money: $quote->convertedAmount, // the cardholder's billing amount, at the quoted rate
        dcc: $quote,                    // same rate id echoed on capture/refund too
        orderReference: 'ORDER-123',
    ));
}
```

`money` supplies the billing amount and currency; the quote supplies the original merchant
amount, the exchange rate, and the `currencyConversion.id` that pins the transaction to the
rate CyberSource returned — all echoed unchanged on capture, refund, and reversal.

## Device fingerprinting (Decision Manager)

CyberSource Decision Manager profiles the shopper's device so a transaction can be
fraud-screened. Integration has **two halves**: a profiling tag you embed on the checkout
page (collects the device data), and a session id you send on the API request (tells
Decision Manager which profiled device the transaction belongs to). The SDK owns the
second half — the browser tag is yours to embed, because this package never renders HTML.

### 1. Embed the profiling tag on your checkout page

Add the `tags.js` script and its `<noscript>` fallback immediately above the closing
`</body>` tag of your checkout page. Give the profiling code 3–5 seconds to run before the
shopper submits the order. `session_id` is your **merchant id concatenated with a unique
session id** (`<merchant id><session id>`, no separator):

```html
<script type="text/javascript"
  src="https://h.online-metrix.net/fp/tags.js?org_id=<org id>&session_id=<merchant id><session id>"></script>
<noscript>
  <iframe style="width: 100px; height: 100px; border: 0; position: absolute; top: -5000px;"
    src="https://h.online-metrix.net/fp/tags?org_id=<org id>&session_id=<merchant id><session id>"></iframe>
</noscript>
```

- `org_id` — CyberSource's standard Decision Manager profiling org id (a shared value, not a
  per-merchant secret): **`1snn5n9w`** in test, **`k8vif92e`** in production. Confirm yours
  with your CyberSource representative. Because the SDK is backend-only and never renders the
  tag, the org id lives in your checkout page, not in this package's config.
- `<session id>` — a per-page-load unique string, max **88 characters**, using only
  letters, digits, hyphens, and underscores (`[A-Za-z0-9_-]`). A fresh `crypto.randomUUID()`
  per page load is ideal; reuse across page loads breaks profiling.
- `tags.js` supersedes the legacy `check.js`. For production, serve the tag from a local
  URL that your web server redirects to `h.online-metrix.net`, so the fingerprint host is
  not visible in the address bar.

In practice you pick the org id by test mode, build `session_id` as `merchant id + a fresh
UUID`, inject the tag, and keep the UUID to send to your server:

```html
<script>
  const orgId      = isTestMode ? '1snn5n9w' : 'k8vif92e';
  const merchantId = '<your CyberSource merchant id>';
  const sessionId  = crypto.randomUUID();               // the <session id>; send THIS to the API
  const tag        = document.createElement('script');
  tag.src = 'https://h.online-metrix.net/fp/tags.js?org_id=' + orgId +
            '&session_id=' + encodeURIComponent(merchantId + sessionId);
  document.head.appendChild(tag);
</script>
```

### 2. Send the session id on the API request

On the request, send **only the `<session id>` part** — *not* the merchant-prefixed value
from the tag. Pass it as `deviceFingerprintId`; it maps to
`deviceInformation.fingerprintSessionId`. It is accepted on `charge`,
`chargeStoredCredential`, `chargeWallet`, and `enrollPayerAuth`:

```php
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\ValueObject\Money;

$result = $cybersource->charge(new ChargeRequest(
    transientToken: $tokenFromWidget,
    money: Money::minor(10000, 'EGP'),
    orderReference: 'ORDER-123',
    deviceFingerprintId: $sessionId, // the UUID from the tag (the <session id> part), NOT merchantId + UUID
));
```

Set `useRawFingerprintSessionId: true` only if you sent the session id to the tag **without**
the merchant-id prefix — it tells CyberSource to look the device up by the raw session id
instead of re-prefixing it with your merchant id. For the standard tag above
(`session_id=<merchant id><session id>`), leave it at its default `false`.

### Orchestrated flow (completeMandate)

The steps above apply to the **manual transient-token flow**, where you call `charge` /
`chargeStoredCredential` / `enrollPayerAuth` server-side. The **orchestrated flow**
(`CheckoutSessionRequest` with a `completeMandate`) has no server-side payments call — the
Unified Checkout widget runs Decision Manager, 3DS, authorization, and TMS itself and
collects the device data on its own. There is no `fingerprintSessionId` to pass there;
instead Decision Manager (device fingerprinting included) is toggled by
`completeMandate.decisionManager`, which the SDK emits from `CheckoutSessionRequest`:

```php
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Enum\MandateCompletionType;
use Hyprpay\Payments\Domain\ValueObject\Money;

$session = $cybersource->createCheckoutSession(new CheckoutSessionRequest(
    money: Money::minor(10000, 'EGP'),
    targetOrigins: ['https://shop.test'],
    completeMandate: MandateCompletionType::Capture, // orchestrate the whole payment
    // decisionManager defaults to true — pass false to skip Decision Manager
    // enable3ds defaults to true  — pass false to skip 3-D Secure
));
```

`decisionManager` defaults to `true`, so orchestrated sales are fraud-screened out of the
box; set it to `false` to opt out. `enable3ds` (default `true`) is emitted as
`completeMandate.consumerAuthentication`, so the orchestrated widget runs 3-D Secure; set it to
`false` to skip it. Both are ignored unless `completeMandate` is set — the manual flow runs 3DS
through `enrollPayerAuth`/`validatePayerAuth`.

The fields the widget collects — `billingType` (`FULL`/`PARTIAL`/`NONE`), `requestEmail`,
`requestPhone`, `requestShipping`, `showAcceptedNetworkIcons` — come from a
`CybersourceCheckoutOptions` passed on `CheckoutSessionRequest::options`; its defaults reproduce
the SDK's previous fixed capture mandate (full billing + email). `allowedCardNetworks` takes
`CybersourceCardNetwork` enum cases (e.g. `CybersourceCardNetwork::Visa`).

## 3-D Secure (manual payer authentication)

When you run the transient-token flow server-side (rather than letting the widget
orchestrate everything), CyberSource 3-D Secure is a three-step handshake:

1. **`setupPayerAuth`** — primes device data collection (DDC). Returns a
   `PayerAuthSetupResult` with a `deviceDataCollectionUrl` and `accessToken` to load in a
   hidden iframe, plus a `referenceId` that ties the collected data to enrollment.
2. **`enrollPayerAuth`** — runs the enrollment check. Pass the `referenceId` from setup and
   the browser device data collected on the page (`BrowserDeviceData`). The result either
   comes back frictionless or `requiresChallenge()`, exposing a `stepUpUrl` + `accessToken`
   to redirect the payer to.
3. **`validatePayerAuth`** — after the challenge, fetches the final CAVV/ECI to thread into
   the subsequent `charge`.

```php
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthEnrollRequest;
use Hyprpay\Payments\Domain\Command\PayerAuthSetupRequest;
use Hyprpay\Payments\Domain\Command\ValidatePayerAuthRequest;
use Hyprpay\Payments\Domain\ValueObject\BrowserDeviceData;
use Hyprpay\Payments\Domain\ValueObject\Money;

$setup = $cybersource->setupPayerAuth(new PayerAuthSetupRequest(
    transientToken: $tokenFromWidget,
    orderReference: 'ORDER-123',
));
// Load $setup->deviceDataCollectionUrl in a hidden iframe, POSTing $setup->accessToken.

$enroll = $cybersource->enrollPayerAuth(new PayerAuthEnrollRequest(
    transientToken: $tokenFromWidget,
    money: Money::minor(10000, 'EGP'),
    orderReference: 'ORDER-123',
    returnUrl: 'https://shop.test/3ds/return',
    referenceId: $setup->referenceId, // correlate DDC with enrollment
    device: new BrowserDeviceData(
        ipAddress: $request->ip(),
        userAgent: $request->userAgent(),
        acceptHeaders: $request->header('Accept'),
        // colorDepth / screen size / language / timezone collected client-side
    ),
));

if ($enroll->requiresChallenge()) {
    // Redirect the payer to $enroll->stepUpUrl, POSTing $enroll->accessToken, then:
    $validated = $cybersource->validatePayerAuth(new ValidatePayerAuthRequest(
        authenticationTransactionId: $enroll->authenticationTransactionId,
        money: Money::minor(10000, 'EGP'),
        transientToken: $tokenFromWidget, // card is referenced by the token's jti
        orderReference: 'ORDER-123',
    ));
    // $validated->consumerAuthenticationInformation carries the CAVV/ECI for the charge.
}

// The proof is the enrolment result only when it was frictionless. After a challenge it is the
// validation result: an enrolment that asked for a challenge proves nothing yet.
$proof = $enroll->requiresChallenge() ? $validated : $enroll;

$result = $cybersource->charge(new ChargeRequest(
    transientToken: $tokenFromWidget,
    money: Money::minor(10000, 'EGP'),
    orderReference: 'ORDER-123',
    payerAuthResult: $proof, // the result this server got back, never browser input
));
```

**Pass the result itself as the proof.** `ChargeRequest::$payerAuthResult` takes the
`PayerAuthResult` your server got back from `enrollPayerAuth` or `validatePayerAuth`. The result
records a SHA-256 fingerprint of the transient token it was obtained for, and `charge` throws a
`PaymentVerificationException`, before any call to CyberSource, when the charge's token is a
different one. A pass earned by one card can then never be spent on another, nor on a copy of the
token with edited claims. `charge` also throws, before any call, when the result does not prove the
payer was authenticated: its `success` is `false` (the authentication failed, or its ECI was only
attempted or not authenticated, see **ECI enforcement** below), it `requiresChallenge()` (an
enrolment that asked for a challenge, which only the following `validatePayerAuth` can prove), or
its `status` is not `AUTHENTICATION_SUCCESSFUL` (for example a `PENDING_AUTHENTICATION` that carries
no `stepUpUrl`). The
`consumerAuthenticationInformation` sent with the charge is built from that result alone, and when
the charge sets no `commerceIndicator` the one the result calls for (its `indicator`, else its
`ecommerceIndicator`, such as `vbv` or `spa`) is sent, so the payment is processed as authenticated. Keep the result server-side between the steps (in the session, for
example), and send `transientToken` on `validatePayerAuth` too: a result validated without it
records no token and is refused as proof. The raw `ChargeRequest::$consumerAuthentication` array
still works and is forwarded as given, so it is the unverified path: never fill it from anything
the browser posted.

Passing `device` marks the enrollment's `deviceChannel` as `Browser` so the issuer
risk-assesses the browser; richer device data earns a frictionless (no-challenge)
authentication more often. Every `BrowserDeviceData` field is optional — only those set are
sent. `enrollPayerAuth` also accepts a `deviceFingerprintId` for Decision Manager (see
above); its fingerprint and browser device blocks are merged into one `deviceInformation`.

**ECI enforcement.** A *completed* authentication — a frictionless `enrollPayerAuth`, or
`validatePayerAuth` after a challenge — is only treated as successful when its resolved ECI is
fully authenticated: `02` (Mastercard) or `05` (Visa, American Express, JCB, Diners Club,
Discover). The SDK reads the network-normalised `eciRaw` (falling back to `eci`), so a
Mastercard `02` is honoured where the `eci` field alone would not carry it. When the ECI is
merely *attempted* (`01`/`06`) or *not authenticated* (`00`/`07`), the `PayerAuthResult.success`
flag is set to `false` and a `PayerAuthenticationEciRejected` event is dispatched (see
[Events & operation logging](observability.md)) — so an attempted or unauthenticated result
never carries a spurious liability shift into the charge. A pending step-up challenge (no final
ECI yet) and a response with no ECI at all are left untouched.

## Installments

Split a charge into issuer-funded installments (common across MENA, LATAM, and Turkey) by
attaching an `Installment` to the `ChargeRequest` — the issuer funds and splits the plan, so
you authorize once rather than charging the card N times yourself.

```php
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\ValueObject\Installment;
use Hyprpay\Payments\Domain\ValueObject\Money;

$result = $cybersource->charge(new ChargeRequest(
    transientToken: $tokenFromWidget,
    money: Money::minor(48000, 'EGP'),
    installment: new Installment(totalCount: 6),        // six issuer installments
));
```

Only `totalCount` is required; `sequence`, `planType`, and `gracePeriodDuration` are optional
and sent only when supplied. It maps to `processingInformation.installment`. For
*merchant-managed* installments — where you split the amount and collect each part yourself —
vault the card and use `chargeStoredCredential` (merchant-initiated) for the later parts
instead.

## Declines & customer messages

`DeclineClassifier` already tells you whether a decline is worth retrying; `DeclineOutcome`
also turns it into a safe, specific message for the cardholder — without leaking a raw
processor code.

```php
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\DeclineClassifier;

if ($result->outcomeUnknown) {
    // Not a decline: the charge may have gone through. Hold the order as pending and
    // reconcile it before you show an error or let the shopper pay again.
}

if (! $result->success && ! $result->outcomeUnknown) {
    $outcome = DeclineClassifier::fromResult($result);

    // What to show, and what to do
    $showToShopper = $outcome->customerMessage(); // "Your card was declined for insufficient funds…"
    $retryLater    = $outcome->isRetryable();     // false for expired/blocked/invalid cards
    $reasonCode    = $outcome->reason;            // stable code to localise your own copy
    $rawStatus     = $outcome->status;            // raw transaction status, e.g. DECLINED

    // What the bank actually said — log this, never show it
    $result->code;      // errorInformation.reason, else the processor response code
    $result->message;   // the gateway's own message for that code

    // Straight from the issuer, for support and for retry policy
    data_get($result->raw, 'processorInformation.responseCode');
    data_get($result->raw, 'processorInformation.merchantAdvice.code'); // network retry guidance
    data_get($result->raw, 'processorInformation.approvalCode');
}
```

The two layers answer different questions. `customerMessage()` is deliberately vague — issuers do
not want the real reason relayed to a cardholder, and a raw code in the checkout UI helps a
fraudster more than a customer. The bank response is the opposite: keep
`processorInformation.responseCode` and `merchantAdvice.code` in your logs, because they are what
support quotes back, and `merchantAdvice.code` is what `DeclineClassifier` itself reads to decide
whether a retry is worth attempting at all.

`fromResult()` takes a `SubscriptionResult` as readily as a `PaymentResult`, so a CyberSource
Recurring Billing subscription the gateway refuses at create time is triaged by the same rules —
stop and re-collect the card on a permanent refusal, retry a transient one. And `classify()`
reads a raw response array directly, which is how you triage the failed rebill that turns a
live subscription `DELINQUENT`:

```php
$event   = $gateway->verifyWebhook($rawBody, $headers);
$outcome = DeclineClassifier::classify($event->payload);
```

## Capture-context endpoint

The Unified Checkout session is created at `/up/v1/capture-contexts` by default. If your
merchant account is provisioned for the Sessions API instead, set the `capture_context_endpoint`
credential (under `extra`) to `sessions` and the SDK posts to `/uc/v1/sessions` — the
capture-context body is identical, only the URL changes.

```php
// config/gateway.php → gateways.cybersource_uc.extra
'extra' => ['capture_context_endpoint' => 'sessions'],
```

## Idempotency

A retry is safe when the gateway can tell it is a repeat. Two things make that possible:

1. **Deterministic request bodies** — the SDK never injects `uniqid()`, `time()`, or
   `rand()`, so the same inputs always produce a byte-for-byte identical request.
2. **An idempotency key where the gateway takes one**: `charge`, `capture`, `refund`, `void`,
   `reverseAuthorization`, `chargeStoredCredential`, and `chargeWallet` carry an
   `idempotencyKey`, sent to the gateway's native deduplication mechanism listed below.
   A gateway that is not listed has no such mechanism. Tamara's capture and refund, for
   example, carry no key, so a retry of them is not deduplicated. CyberSource money calls
   that end up with no key at all are sent once and never retried (see the retry section
   of the gateways guide).

| Gateway | Mechanism |
| --- | --- |
| CyberSource UC | `v-c-idempotency-id` header |
| Fawry | `merchantRefNum` (= your order reference) |
| Paymob | `merchant_order_id` (= your order reference) |
| PayLink | `Idempotency-Key` header |
| PayTabs | `cart_id` (= your order reference) |
| PayPal | `PayPal-Request-Id` header |
| Mastercard MPGS | order id + transaction id in the request URL (re-PUT is idempotent) |
| Authorize.Net | `refId` (= your order reference) + the account's duplicate window |

For `charge` and `chargeStoredCredential` the key defaults to `orderReference`, so a
retried charge for the same order is deduplicated automatically. For `capture`,
`refund`, `void`, and `reverseAuthorization`, pass an explicit key that is unique to
the logical operation (partial captures/refunds each need their own key):

```php
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Domain\Command\RefundRequest;

// Retrying this with the same key is a no-op at the gateway — never a double refund.
$gateway->refund(new RefundRequest(
    transactionId: '7040000000000000001',
    money: Money::minor(2500, 'EGP'),
    idempotencyKey: 'refund:invoice-123:attempt-1',
));
```

Webhooks are the one place the SDK cannot dedupe for you — a gateway may deliver the
same event more than once, and the signatures carry no timestamp. Verify the
signature, then apply your own idempotency on the transaction/invoice id.

## Webhooks

Verify inbound callbacks with the same driver:

```php
$event = $gateway->verifyWebhook($request->getContent(), $request->headers->all());

if ($event->verified) {
    // $event->eventType, $event->transactionId, $event->status, $event->payload
}
```

Webhook signatures are unauthenticated until verified and carry no timestamp — always
pair verification with your own idempotency on the transaction/invoice id.

## Reconciliation

Each gateway ships an Artisan command that fetches the **authoritative** current status
of one or more transactions straight from the gateway (via `getTransaction`) — handy for
scheduled reconciliation or spot-checking a payment against your own records:

```bash
php artisan gateway:reconcile:cybersource_uc 7040000000000000001
php artisan gateway:reconcile:fawry ORDER-124 ORDER-125   # accepts multiple ids
php artisan gateway:reconcile:paymob 123456789
php artisan gateway:reconcile:paylink INV-0001
php artisan gateway:reconcile:paypal 7NK74838L4813105R   # a PayPal order id
php artisan gateway:reconcile:mpgs ORDER-128             # an MPGS order id
php artisan gateway:reconcile:authorize_net 40000000001  # an Authorize.Net transId
```

Each command prints a table of the transaction id, normalized `PaymentStatus`, amount, and
order reference. A failed lookup for one id is reported inline without aborting the rest,
and the command **exits non-zero when any id could not be reconciled**, so it drops
straight into a scheduler or CI health check. The reconciliation logic itself lives in the
framework-agnostic `Application\TransactionReconciler`, so you can call it directly instead
of shelling out.

The commands are registered only while running in the console and can be turned off in
config (e.g. when the host app ships its own tooling):

```php
// config/gateway.php
'commands' => [
    'reconcile' => (bool) env('GATEWAY_RECONCILE_COMMANDS', true),
],
```

