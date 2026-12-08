<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;

/**
 * Charge through a gateway whose next answer is the given body and status, and return what it threw.
 *
 * @param  array<string, mixed>  $body
 */
function credentialFailureFor(array $body, int $status): GatewayRequestException
{
    $http = (new FakeHttpClient)->queueJson($body, $status);
    $gateway = new CybersourceUnifiedCheckoutGateway(testCredentials(), $http);

    try {
        $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(2500, 'USD')));
    } catch (GatewayRequestException $gatewayRequestException) {
        return $gatewayRequestException;
    }

    throw new RuntimeException('The charge did not throw.');
}

it('reports a CyberSource 401 or 403 as the merchant credential problem it is', function (int $status): void {
    $exception = credentialFailureFor(['response' => ['rmsg' => 'Authentication Failed']], $status);

    expect($exception->isMerchantCredentialFailure())->toBeTrue()
        ->and($exception->status)->toBe($status)
        ->and($exception->getMessage())->toBe("charge: the gateway refused the merchant's API credentials or permissions (HTTP {$status}). Check the credentials configured for this gateway; this is not an error in the request.")
        ->and($exception->getMessage())->not->toContain('Authentication Failed');
})->with([401, 403]);

it('keeps a rejected request apart from a credential failure and out of the message body', function (): void {
    $exception = credentialFailureFor([
        'status' => 'INVALID_REQUEST',
        'reason' => 'INVALID_DATA',
        'details' => [['field' => 'paymentInformation.card.number', 'value' => '4111111111111111']],
    ], 400);

    expect($exception->isMerchantCredentialFailure())->toBeFalse()
        ->and($exception->getMessage())->toBe('charge: CyberSource returned HTTP 400 (INVALID_DATA).')
        ->and($exception->getMessage())->not->toContain('4111');
});
