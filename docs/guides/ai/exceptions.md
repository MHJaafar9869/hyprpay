# Exceptions (AI reference)

Every exception the SDK raises, its place in the hierarchy, when it is thrown, and its static factory methods. All live in `Hyprpay\Payments\Domain\Exception`.

## Hierarchy

```
RuntimeException
└── GatewayException                      (base; catch the whole family)
    ├── GatewayNotSupportedException      (final)
    ├── GatewayRequestException           (final)
    ├── MissingCredentialsException       (final)
    ├── PaymentVerificationException      (final)
    ├── UnsupportedOperationException     (final)
    └── WebhookVerificationException      (final)
```

Catch `GatewayException` to handle all SDK gateway errors in one place.

## `GatewayException`

- `class GatewayException extends RuntimeException` — base for all gateway errors. No factories; no extra fields.

## `GatewayNotSupportedException`

- `final class GatewayNotSupportedException extends GatewayException`
- Thrown when a gateway is requested by name but no driver is registered for it (unknown/misspelled identifier string).
- Factory:
  - `static forName(string $name): self` — `$name` = the unknown gateway name. Message: `"No payment gateway driver is registered for '{name}'."`

## `GatewayRequestException`

- `final class GatewayRequestException extends GatewayException`
- Thrown when an HTTP call to the gateway API returns an error (non-2xx) response. Carries the status, raw body, and decoded payload so callers can inspect or retry.
- Constructor:
  - `__construct(public readonly int $status, public readonly string $responseBody, public readonly array $response = [], string $message = '')` — `$response` is `array<string, mixed>` (decoded JSON). When `$message` is empty, defaults to `"Gateway request failed with HTTP {status}."`
- Public readonly fields: `int $status`, `string $responseBody`, `array $response`.
- Factory:
  - `static fromResponse(HttpResponse $response, string $context = ''): self` — builds from a failed gateway HTTP response. Decodes the JSON body, extracts a reason via `reason` → `message` → `status` keys, prefixes with `$context` (operation label). Message form: `"{context}: CyberSource returned HTTP {status} ({reason})."`
  - `static merchantCredentialsRejected(HttpResponse $response, string $context = ''): self`: builds from a 401/403. Message form: `"{context}: the gateway refused the merchant's API credentials or permissions (HTTP {status}). Check the credentials configured for this gateway; this is not an error in the request."` No part of the body enters the message. The CyberSource driver raises a 401/403 through this factory.
- Methods:
  - `isRetryable(): bool`: true only for `408, 429, 503` (`RETRYABLE_STATUSES`), which say the gateway did not handle the request. False for `500, 502, 504`, after which a money call may have been processed (reconcile it before sending it again), and for every other status. Behaviour change: it used to return true for `502` and `504` as well.
  - `isMerchantCredentialFailure(): bool`: true for `401, 403`: the merchant's own API credentials or permissions were refused. Do not pass it through to your own client as that client's authorization error.
- Private helper: `static extractReason(array $decoded): ?string` — returns first string among `reason`/`message`/`status`, else `null`.

## `MissingCredentialsException`

- `final class MissingCredentialsException extends GatewayException`
- Thrown when a gateway's required credentials are absent or incomplete (raised by the credential resolver when config is missing or lacks required fields).
- Factory:
  - `static forGateway(GatewayName $gateway): self` — Message: `"Missing or incomplete credentials for the {gateway->label()} gateway."`

## `PaymentVerificationException`

- `final class PaymentVerificationException extends GatewayException`
- Thrown when a client-supplied orchestrated-payment result JWT cannot be trusted (Unified Checkout v1 autoProcessing / completeMandate). The signed result JWT must verify against the public key from the capture context and match the order it was minted for. Any failure surfaces here so the result is rejected rather than trusted. Also thrown by a CyberSource `charge`, before any HTTP call, when `ChargeRequest::$payerAuthResult` was not obtained for the charge's transient token, or does not prove the payer was authenticated.
- `static payerAuthTokenMismatch(): self`: the 3-D Secure result was obtained for another token, or records none. Message: `"The 3-D Secure result was not obtained for the transient token being charged."`
- `static payerAuthNotAuthenticated(): self`: the 3-D Secure result was obtained for the right token but proves no authentication: `success` is `false` (failed, or an attempted / not-authenticated ECI), `requiresChallenge()` is true, or `status` is not `AUTHENTICATION_SUCCESSFUL` (e.g. a `PENDING_AUTHENTICATION` with no step-up URL). Message: `"The 3-D Secure result does not prove the payer was authenticated: the authentication failed, was not fully authenticated, or still waits on a challenge."`
- Factories (each takes reason/expected/actual strings and returns `self`):
  - `static missingVerificationKey(string $reason): self` — capture context carries no usable verification key. Message: `"Result JWT verification key could not be sourced from the capture context: {reason}."`
  - `static invalidSignature(string $reason): self` — signature invalid/untrusted. Message: `"Result JWT signature verification failed: {reason}."`
  - `static expired(string $reason): self` — token expired or not yet valid. Message: `"Result JWT has expired or is not yet valid: {reason}."`
  - `static issuerMismatch(string $expected, string $actual): self` — issued by an unexpected issuer. Message: `"Result JWT issuer mismatch: expected '{expected}', got '{actual}'."`
  - `static orderReferenceMismatch(string $expected, string $actual): self` — order reference does not match the request. Message: `"Result JWT order reference mismatch: expected '{expected}', got '{actual}'."`
  - `static currencyMismatch(string $expected, string $actual): self` — currency does not match. Message: `"Result JWT currency mismatch: expected '{expected}', got '{actual}'."`
  - `static amountMismatch(string $expected, string $actual): self` — amount does not match. Message: `"Result JWT amount mismatch: expected '{expected}', got '{actual}'."`

## `UnsupportedOperationException`

- `final class UnsupportedOperationException extends GatewayException`
- Thrown when a gateway driver does not implement a requested operation — raised by `AbstractPaymentGateway`'s default method stubs when a concrete driver has not overridden it (e.g. `refund`, `void`). See `payment-gateway-interface.md`.
- Factory:
  - `static forOperation(GatewayName $gateway, string $operation): self` — `$operation` = the method name invoked. Message: `"The {gateway->label()} gateway does not support the '{operation}' operation."`

## `WebhookVerificationException`

- `final class WebhookVerificationException extends GatewayException`
- Thrown when an inbound webhook fails signature/authenticity verification — the payload must be rejected, not processed.
- Factory:
  - `static invalidSignature(string $reason = 'signature mismatch'): self` — Message: `"Webhook signature verification failed: {reason}."`
