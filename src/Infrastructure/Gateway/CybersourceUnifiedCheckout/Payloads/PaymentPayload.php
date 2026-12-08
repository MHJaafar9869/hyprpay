<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\Payloads;

use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Domain\ValueObject\Installment;

/**
 * Builds the CyberSource payments (authorization/charge) request body for a Unified Checkout charge.
 *
 * Used to authorize or auth-and-capture a payment from the transient token produced by the
 * Unified Checkout widget, optionally attaching 3DS results and device fingerprint data.
 */
final class PaymentPayload
{
    /**
     * Build the POST /pts/v2/payments request body for a transient-token charge.
     *
     * Carries processing information (capture flag, optional commerce indicator), the
     * transient-token card reference, the order amount and optional billing address, and
     * optional client reference code, consumer authentication (3DS) data, and device
     * fingerprint session id.
     *
     * The 3DS data comes from the request's {@see PayerAuthResult} when one is given (see
     * {@see ConsumerAuthentication::fromResult()}), and the raw `consumerAuthentication` array is
     * then ignored. Without a result, the raw array is sent as given.
     *
     * The commerce indicator is the request's own when it sets one. Otherwise, and only when a
     * {@see PayerAuthResult} is given, it is the one that result calls for
     * ({@see ConsumerAuthentication::commerceIndicator()}). A charge with the raw array and no
     * indicator of its own sends none, as before.
     *
     * @param  ChargeRequest  $request  Charge inputs (transient token, amount, capture flag, optional commerce indicator, billTo, order reference, consumer authentication, device fingerprint id).
     * @return array<string, mixed>
     */
    public static function build(ChargeRequest $request): array
    {
        $processingInformation = ['capture' => $request->capture];

        $commerceIndicator = self::commerceIndicator($request);

        if (filled($commerceIndicator)) {
            $processingInformation['commerceIndicator'] = $commerceIndicator;
        }

        if ($request->installment instanceof Installment) {
            $processingInformation['installment'] = $request->installment->toArray();
        }

        $orderInformation = [
            'amountDetails' => [
                'totalAmount' => $request->money->toDecimalString(),
                'currency' => $request->money->currency,
                ...DccAmountDetails::fields($request->dcc),
            ],
        ];

        $billTo = $request->billTo?->toArray() ?? [];

        if (filled($billTo)) {
            $orderInformation['billTo'] = $billTo;
        }

        $payload = [
            'processingInformation' => $processingInformation,
            'tokenInformation' => ['transientTokenJwt' => $request->transientToken],
            'orderInformation' => $orderInformation,
        ];

        if (filled($request->orderReference)) {
            $payload['clientReferenceInformation'] = ClientReference::block($request->orderReference, $request->merchantTransactionId);
        }

        $consumerAuthentication = $request->payerAuthResult instanceof PayerAuthResult
            ? ConsumerAuthentication::fromResult($request->payerAuthResult)
            : $request->consumerAuthentication;

        if (filled($consumerAuthentication)) {
            $payload['consumerAuthenticationInformation'] = $consumerAuthentication;
        }

        $deviceInformation = DeviceInformation::fields($request->deviceFingerprintId, $request->useRawFingerprintSessionId);

        if (filled($deviceInformation)) {
            $payload['deviceInformation'] = $deviceInformation;
        }

        return $payload;
    }

    /**
     * The commerce indicator to send: the request's own, else the one its 3-D Secure result calls for.
     *
     * @param  ChargeRequest  $request  Charge inputs carrying the optional commerce indicator and 3-D Secure result.
     */
    private static function commerceIndicator(ChargeRequest $request): ?string
    {
        return match (true) {
            filled($request->commerceIndicator) => $request->commerceIndicator,
            $request->payerAuthResult instanceof PayerAuthResult => ConsumerAuthentication::commerceIndicator($request->payerAuthResult),
            default => null,
        };
    }
}
