<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Domain\Result;

use DateTimeInterface;
use Hyprpay\Payments\Domain\ValueObject\HostedFieldsSession;

/**
 * Result DTO handed back when a hosted card fields session starts.
 *
 * Carries what the merchant's page needs to render the card fields and drive the payment: the
 * signed client token the browser presents on every hosted fields call, and the first
 * origin-bound Microform capture context with its client library. The session itself is kept
 * alongside for the server's own records (its id, reference, amount, and expiry).
 */
final readonly class IssuedHostedFieldsSession
{
    /**
     * @param  HostedFieldsSession  $session  The session the client token stands for
     * @param  string  $clientToken  Signed, short-lived token the browser sends as `Authorization: Bearer`
     * @param  CheckoutSession  $captureContext  Microform capture context bound to the session's origin
     */
    public function __construct(
        public HostedFieldsSession $session,
        public string $clientToken,
        public CheckoutSession $captureContext,
    ) {}

    /**
     * The values to hand to the merchant's page, keyed as the page reads them.
     *
     * Holds nothing secret: the client token is built to live in the browser, and the capture
     * context is what Microform loads. The expiry is ISO 8601.
     *
     * @return array{client_token: string, capture_context: string|null, client_library: string|null, client_library_integrity: string|null, expires_at: string}
     */
    public function toArray(): array
    {
        return [
            'client_token' => $this->clientToken,
            'capture_context' => $this->captureContext->jwt,
            'client_library' => $this->captureContext->clientLibrary,
            'client_library_integrity' => $this->captureContext->clientLibraryIntegrity,
            'expires_at' => $this->session->expiresAt->format(DateTimeInterface::ATOM),
        ];
    }
}
