<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Payloads;

use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaPaymentOperation;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaCardChargeRequest;

/**
 * The bodies of the three direct-API steps a keyed-in card goes through: initiate authentication,
 * authenticate the payer, and pay.
 *
 * These are the only bodies that carry card data. They are built in memory, sent, and dropped; the
 * recording client masks the card number, expiry and security code should an exchange be stored.
 */
final class DirectCardPayload
{
    /**
     * The initiate-authentication body: the card number and where a challenge would return.
     *
     * @return array<string, mixed>
     */
    public static function initiate(GeideaCardChargeRequest $request, string $sessionId, ?string $callbackUrl): array
    {
        return array_filter([
            'sessionId' => $sessionId,
            'cardNumber' => $request->card->toPayload()['cardNumber'],
            'ReturnUrl' => $request->returnUrl,
            'callbackUrl' => $callbackUrl,
            'paymentOperation' => GeideaPaymentOperation::forCapture($request->capture)->value,
            'source' => 'DirectAPI',
        ], filled(...));
    }

    /**
     * The authenticate-payer body: the full card and the device the payer is on.
     *
     * @return array<string, mixed>
     */
    public static function authenticate(GeideaCardChargeRequest $request, string $sessionId, string $orderId): array
    {
        return [
            'sessionId' => $sessionId,
            'orderId' => $orderId,
            'source' => 'DirectAPI',
            'paymentMethod' => $request->card->toPayload(),
            'deviceIdentification' => [
                'providerDeviceId' => $request->deviceId,
                'language' => $request->language,
                'userAgent' => $request->userAgent,
            ],
        ];
    }

    /**
     * The pay body: the full card and the 3-D Secure id the payer step returned.
     *
     * @return array<string, mixed>
     */
    public static function pay(GeideaCardChargeRequest $request, string $sessionId, string $orderId, string $threeDSecureId): array
    {
        return [
            'sessionId' => $sessionId,
            'orderId' => $orderId,
            'threeDSecureId' => $threeDSecureId,
            'paymentMethod' => $request->card->toPayload(),
            'paymentOperation' => GeideaPaymentOperation::forCapture($request->capture)->value,
            'source' => 'DirectAPI',
            'ReturnUrl' => $request->returnUrl,
        ];
    }
}
