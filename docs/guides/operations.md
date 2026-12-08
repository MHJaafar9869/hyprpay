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

## Hosted card fields (CyberSource Microform)

Hosted card fields let you render the card number and security code as CyberSource Microform
fields on your own checkout page, while the payer's browser runs 3-D Secure and the charge
through a few package routes. The browser authenticates with a short-lived client token that
your server mints; your gateway credentials never reach the page. CyberSource Unified Checkout
is the only gateway that supports it; any other gateway is refused with
`UnsupportedOperationException`.

> **PCI scope.** Your page controls the payment form even though the card number and security
> code stay inside CyberSource iframes. That usually moves you from SAQ A to SAQ A-EP. Confirm
> it with your acquirer before you build.

### 1. Start a session on your server

```php
use Hyprpay\Payments\Domain\Command\HostedFieldsSessionRequest;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;

public function checkout(Order $order, HostedFieldsCheckout $hostedFields): View
{
    $issued = $hostedFields->start(new HostedFieldsSessionRequest(
        reference: $order->number,
        money: Money::minor($order->total_minor, $order->currency),
        origin: 'https://shop.example.com',              // the page that renders the fields
        returnUrl: 'https://shop.example.com/3ds/return', // where the issuer returns a challenged payer
    ));

    return view('checkout', ['fields' => $issued->toArray()]);
}
```

`toArray()` gives the page `client_token`, `capture_context`, `client_library`,
`client_library_integrity` and `expires_at`. Everything the payment depends on (reference,
amount, currency, capture flag, whether 3-D Secure is required, the return URL and the origin)
is signed into the client token. The routes read it from there and never from the request
body, so the page cannot change what is charged.

**Call `start()` only for an order that has no payment outcome yet.** Each session is a new
charge with its own idempotency key, so the package cannot stop a second session from charging
the same order. Before you start one, check your own records: if the order is already paid, or
an earlier session ended `pending`, settle that first (see "Unknown outcomes are pending"
below) instead of starting another.

The session also needs:

- a signing secret: `GATEWAY_HOSTED_FIELDS_SECRET`, or the application key when it is empty;
- a cache store shared by every web server that supports atomic locks
  (`GATEWAY_HOSTED_FIELDS_CACHE_STORE`, default store when empty);
- the routes switched on: `GATEWAY_HOSTED_FIELDS_ROUTES=true`. They are off by default.

`GATEWAY_HOSTED_FIELDS_TTL` sets how long a session and its client token live (30 minutes by
default). The client token is a bearer credential, so keep it short; values above one day are
cut to one day.

### 2. Call the routes from the page

Every call is a `POST` with a JSON body, the header `Authorization: Bearer <client_token>`, and
the browser's own `Origin`, which must equal the session's origin. Fields are read from the
JSON body only; a field sent in the query string or as a form field is ignored. Paths are
relative to `gateway.hosted_fields.routes.prefix` (default `/hyprpay/hosted-fields`).

| Route | Body | Answer `data` |
| --- | --- | --- |
| `/context` | none | a fresh `capture_context`, `client_library`, `client_library_integrity` |
| `/payer-auth/setup` | `transient_token` | `access_token`, `reference_id`, `device_data_collection_url` |
| `/payer-auth/enroll` | `transient_token`, optional `reference_id`, `device`, `bill_to`, `device_fingerprint_id` | `authenticated`, `challenge_required`, and `step_up_url` + `access_token` for a challenge |
| `/payer-auth/validate` | `transient_token` | `authenticated` |
| `/pay` | `transient_token`, optional `bill_to`, `device_fingerprint_id` | `status`, `pending`, `reference`, `transaction_id`, `reason_code`, `message` |

`device` takes `color_depth`, `java_enabled`, `javascript_enabled`, `language`,
`screen_height`, `screen_width`, `time_zone` and `challenge_window_size`; the server adds the
IP address, user agent and `Accept` header itself. `bill_to` takes `first_name`, `last_name`,
`email`, `phone_number`, `address1`, `address2`, `locality`, `administrative_area`,
`postal_code` and a two-letter `country`.

The usual order is: render Microform with the capture context, tokenize the card, set up 3-D
Secure, enroll, show the challenge when `challenge_required` is true, validate after it, then
pay. Send the same `bill_to` to enroll and pay.

### What the server enforces

- **3-D Secure proof.** A charge carries only the 3-D Secure result the server itself received
  from CyberSource for that exact transient token. Cryptogram fields posted by the browser are
  never read. A result counts as authenticated only when its status is
  `AUTHENTICATION_SUCCESSFUL` and it carries a fully authenticated ECI (`05`, or `02` for
  Mastercard) or, without an ECI, a CAVV or UCAF; an attempted ECI (`06`/`01`) never counts. A
  challenge is kept only for `PENDING_AUTHENTICATION` with a step-up URL. Any other answer is
  stored as failed, and the enroll or validate answer says so. Validation runs only for a card
  whose challenge is in progress, with the authentication id the server got at enrollment. With
  `requirePayerAuth` on (the default), paying without a successful result is refused with
  `payer_auth_required` or `payer_auth_failed`. Turn it off only when your CyberSource account
  does not run 3-D Secure; a card that was never enrolled is then charged with no 3-D Secure
  data. The server keeps only the fields the charge reads from a result (never the access token
  or step-up URL), and once the outcome is stored it deletes the result of every card the
  session enrolled, not only the one that paid. An enrollment still in flight when the session
  is paid does not store its result.
- **Verified by the driver too.** The stored result is passed to the charge as
  `ChargeRequest::$payerAuthResult`, the verified path described under
  [3-D Secure (manual payer authentication)](#3-d-secure-manual-payer-authentication). The
  CyberSource driver checks that the result was obtained for the charge's own transient token and
  proves the payer was authenticated, and builds the charge's `consumerAuthenticationInformation`
  and commerce indicator from it alone. A result it refuses is refused before anything is sent:
  `/pay` answers `payer_auth_required`, no outcome is stored, and the session can still pay after
  a new enrollment.
- **One charge per session.** `pay` holds a lock, sends the session id as the idempotency key
  and merchant transaction id, and stores the outcome. A second call while the first is running
  gets `in_progress`; any later call replays the first answer, even after the session has
  expired. The outcome is kept until the session expires and for at least a day. Once a session
  has an outcome, every other step is refused with `session_used`. A declined card needs a new
  session to try again.
- **Limited attempts.** A session may start at most `GATEWAY_HOSTED_FIELDS_MAX_ENROLLMENTS`
  3-D Secure enrollments (5 by default); the next one is refused with `too_many_attempts`.
- **Unknown outcomes are pending.** When CyberSource gives no outcome for the charge (the
  answer was lost, a `504`, a `500` or `502` with no CyberSource status, or a timeout reason in
  the answer), the driver returns a `Pending` result with `outcomeUnknown` set instead of
  throwing. A charge that throws is failed only when CyberSource refused it outright: HTTP 404,
  422, a 400 that is not a duplicate request, or a 401 or 403 (see the next point). Any other
  error (a 409 or duplicate request, a 429, another 5xx, a connection failure) leaves the outcome
  unknown too. Either way the outcome is stored as `Pending` with `outcomeUnknown` set, logged
  as a warning (`gateway.hosted_fields.outcome_unknown` for a returned result,
  `gateway.hosted_fields.charge_error` for an error), and answered as `202` with
  `payment_pending`, never as declined or failed. Do not offer another payment. Reconcile it by
  the order reference with `findSuccessfulTransactionByReference`, or cancel it blind with
  `timeoutVoid` / `timeoutReversal` using the session id, which the charge carried as its
  merchant transaction id.
- **A refused merchant login fails the charge.** A 401 or 403 means CyberSource refused your
  own API credentials or permissions, not the payer's card. The outcome is stored as `Failed`
  with no reason code, the page reads only that the payment did not go through, and the error
  is logged at error level as `gateway.hosted_fields.merchant_credentials_rejected`. Fix the
  credentials configured for the gateway; the payer needs a new session to try again.
- **No error text on the page.** A failed step answers with a stable code and its default
  message. Exception text, URLs and gateway response bodies stay on the server: they are
  written to the package log channel, and for a charge the gateway's error body is the `raw`
  payload of the result the charge events carry.

### Answers and error codes

A refusal is `{"success": false, "code": "...", "message": "..."}`:

| `code` | HTTP | Meaning |
| --- | --- | --- |
| `session_invalid` | 401 | No token, or a forged or altered one. Start a new session. |
| `session_expired` | 401 | The session's time ran out (`GATEWAY_HOSTED_FIELDS_TTL`, 30 minutes by default). Start a new session, unless the order already has an outcome. |
| `origin_not_allowed` | 403 | The page's origin is not the session's origin. |
| `session_used` | 409 | The session already has a pay outcome, so the order has one. Call `/pay`, which replays it, to read it, and never start a new session in reply: a new session is a new charge. Only an outcome that did not go through (declined or failed) lets a new session try another card; settle a pending one first. |
| `too_many_attempts` | 429 | The session has used up its 3-D Secure enrollments. |
| `invalid_request` | 422 | A body field is missing or malformed; the message names it. |
| `payer_auth_required` | 409 | Pay came before a successful enrollment for this card, or with a stored result the driver refused as proof, or validate came for a card with no challenge in progress. |
| `payer_auth_failed` | 422 | 3-D Secure did not succeed for this card. |
| `in_progress` | 409 | A charge for this session is already running. |
| `gateway_error` | 502 | CyberSource could not complete the step, or could not be reached. |
| `gateway_unsupported` | 422 | The session's gateway does not support hosted fields. |

`/pay` answers `200` when the charge is authorized or captured, `402` with `payment_declined` or
`payment_failed` when it is not, and `202` with `payment_pending` when the outcome is unknown.
A `/pay` call with an expired client token still gets the stored answer of a charge made while
the session was live; with no stored answer it is refused with `session_expired`.

### CORS and middleware

The routes answer CORS themselves, for one origin at a time: a successful call lets the
session's origin read the answer, and a preflight (which carries no token) is answered only for
an origin a session was started for. That lasts for the session's lifetime and a day after it,
and for as long as a stored pay outcome is kept, so a browser can still reach the replay of an
expired session's outcome, or read `session_expired`. The client token and the `Origin` check
on the call itself stay the real gate. A `session_expired` refusal is readable by the
session's own origin, so the page can tell it from a network error. Keep the prefix out of your application's own
`config/cors.php` paths so the two do not overlap. The host middleware defaults to
`throttle:60,1`; never add the `web` group, whose session and CSRF checks would refuse these
calls.

### Recording the payment

Listen for `HostedFieldsCharged`. It carries the session id, the order reference, the amount,
the `PaymentResult` (a `Pending` one with `outcomeUnknown` set when the outcome is unknown) and
`answered`. `PaymentCharged` also fires for the same charge when the driver returned a result
(`answered` is `true`), a pending one with no known outcome included; when the charge raised an
error, `HostedFieldsCharged` is the only event. Treat your gateway webhooks, not the browser, as
the record of truth.

Both events fire only while `gateway.events.enabled` is on (`GATEWAY_EVENTS`, on by default). With
events off, nothing tells you about a hosted fields charge: read the outcome from the `/pay`
answer, your webhooks, or reconciliation.

The checkout stores the outcome before it dispatches either event, so a listener can never
change what the payer is told. A listener that throws is logged to the package log channel
(`gateway.hosted_fields.listener_failed`), and its event stays owed. An owed event is
dispatched again on the next `/pay` call for the session, and whenever your server calls
`HostedFieldsCheckout::announceOwed($session)`, until it goes through. `announceOwed()` never
calls the gateway, works after the session has expired, and returns how many owed events went
through. Call it from a scheduled job, or once a broken listener is fixed, so delivery does not
wait for the payer's browser to call `/pay` again.

Owed events are kept with the outcome: until the session expires and for at least a day. An
event still owed after that is never dispatched, so reconciliation (look the charge up by the
order reference) and your gateway webhooks are the backstop.

Delivery is therefore at least once, and every listener sees a re-sent event again, including
those that handled it the first time: make your listener safe to run twice for the same
session id. The package's own dashboard recorder is: its database and cache stores record a
charge outcome they already hold only once (the cache store while the first is still in its
buffer), so it keeps one row per charge. It marks the order paid only for an authorized or
captured result, never a pending one.

You can also call `HostedFieldsCheckout` from your own controllers instead of the package routes:
verify the token with `HostedFieldsTokens::verify($token, $request->header('Origin'))` and pass
the returned session to `context`, `setupPayerAuth`, `enrollPayerAuth`, `validatePayerAuth`
and `pay`. `announceOwed` takes the same session; for an expired token, read it with
`HostedFieldsTokens::verifyIgnoringExpiry()`.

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

