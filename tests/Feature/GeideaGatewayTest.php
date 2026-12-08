<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Command\CaptureRequest;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Command\CheckoutSessionRequest;
use Hyprpay\Payments\Domain\Command\RefundRequest;
use Hyprpay\Payments\Domain\Command\StoredCredentialChargeRequest;
use Hyprpay\Payments\Domain\Command\VoidRequest;
use Hyprpay\Payments\Domain\Command\WalletChargeRequest;
use Hyprpay\Payments\Domain\Enum\CredentialInitiator;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Enum\WalletType;
use Hyprpay\Payments\Domain\Exception\GatewayRequestException;
use Hyprpay\Payments\Domain\Exception\UnsupportedOperationException;
use Hyprpay\Payments\Domain\Http\HttpRequest;
use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Domain\Result\CheckoutSession;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Domain\Result\TransactionSnapshot;
use Hyprpay\Payments\Domain\ValueObject\Customer;
use Hyprpay\Payments\Domain\ValueObject\DecryptedWalletToken;
use Hyprpay\Payments\Domain\ValueObject\EncryptedWalletToken;
use Hyprpay\Payments\Domain\ValueObject\GatewayCredentials;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaAgreementType;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaEndpoint;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaInitiatedBy;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums\GeideaPaymentOperation;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaAgreement;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaCard;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaCardChargeRequest;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaCheckoutOptions;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaClient;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaGateway;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSavedCard;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\GeideaSignature;
use Hyprpay\Payments\Infrastructure\Gateway\Geidea\UnsupportedGeideaAmount;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Infrastructure\Http\RetryingHttpClient;

/**
 * Obviously fake credentials for the Egyptian platform: public key as merchant id, API password as secret.
 *
 * @param  array<string, mixed>  $extra
 */
function geideaCredentials(array $extra = [], ?string $callbackSecret = null): GatewayCredentials
{
    return new GatewayCredentials(
        host: '',
        merchantId: 'test_public_key',
        apiKeyId: '',
        sharedSecret: 'test_api_password',
        testMode: true,
        webhookSecret: $callbackSecret,
        extra: $extra + ['region' => 'egypt', 'callback_url' => 'https://shop.example.test/geidea/callback'],
    );
}

/**
 * A gateway whose clock is pinned, so signatures are reproducible.
 */
function geideaGateway(FakeHttpClient $http, ?GatewayCredentials $credentials = null): GeideaGateway
{
    return new GeideaGateway(
        $credentials ?? geideaCredentials(),
        $http,
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC')),
    );
}

/**
 * The JSON body of the nth recorded request.
 *
 * @return array<string, mixed>
 */
function geideaBody(FakeHttpClient $http, int $index): array
{
    return json_decode((string) $http->recorded()[$index]->body, true) ?? [];
}

/**
 * A Geidea success verdict with the session it opened.
 *
 * @return array<string, mixed>
 */
function geideaSessionAnswer(string $id = 'sess-1'): array
{
    return ['responseCode' => '000', 'detailedResponseCode' => '000', 'responseMessage' => 'Success', 'session' => ['id' => $id]];
}

/**
 * A Geidea answer carrying an order.
 *
 * @param  array<string, mixed>  $order
 * @return array<string, mixed>
 */
function geideaOrderAnswer(array $order = [], string $response = '000', string $detailed = '000'): array
{
    return [
        'responseCode' => $response,
        'detailedResponseCode' => $detailed,
        'order' => $order + [
            'orderId' => 'ord-123',
            'merchantReferenceId' => 'ORDER-1',
            'status' => 'Success',
            'detailedStatus' => 'Paid',
            'amount' => 123.45,
            'currency' => 'EGP',
        ],
    ];
}

it('opens a hosted session with an exact two-decimal amount and a signed body', function (): void {
    $http = (new FakeHttpClient)->queueJson(geideaSessionAnswer());

    $session = geideaGateway($http)->createCheckoutSession(new CheckoutSessionRequest(
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
        returnUrl: 'https://shop.example.test/return',
        customer: new Customer(email: 'payer@example.test', firstName: 'Test', lastName: 'Payer'),
        options: new GeideaCheckoutOptions(operation: GeideaPaymentOperation::PreAuthorize, merchantName: 'Test Shop', hiddenWallets: ['google-pay']),
        createToken: true,
    ));

    $body = geideaBody($http, 0);

    expect($session->reference)->toBe('sess-1')
        ->and($session->merchantReference)->toBe('ORDER-1')
        ->and($session->clientLibrary)->toBe('https://www.merchant.geidea.net/hpp/geideaCheckout.min.js')
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/payment-intent/api/v2/direct/session')
        ->and($http->lastRequest()?->header('Authorization'))->toBe('Basic '.base64_encode('test_public_key:test_api_password'))
        ->and($body['amount'])->toBe(123.45)
        ->and($body['currency'])->toBe('EGP')
        ->and($body['merchantReferenceId'])->toBe('ORDER-1')
        ->and($body['timestamp'])->toBe('2026/01/02 03:04:05')
        ->and($body['signature'])->toBe('lw+PG5E5mFZoQFHdF0C9TCviR/nE+rAXy4CpclkI3jY=')
        ->and($body['paymentOperation'])->toBe('PreAuthorize')
        ->and($body['initiatedBy'])->toBe('Internet')
        ->and($body['cardOnFile'])->toBeTrue()
        ->and($body['callbackUrl'])->toBe('https://shop.example.test/geidea/callback')
        ->and($body['returnUrl'])->toBe('https://shop.example.test/return')
        ->and($body['customer'])->toBe(['email' => 'payer@example.test', 'firstName' => 'Test', 'lastName' => 'Payer'])
        ->and($body['appearance'])->toBe(['merchant' => ['name' => 'Test Shop']])
        ->and($body['hideWallets'])->toBe(['google-pay']);
});

it('keeps payer text that looks like the amount placeholder a string and the body valid JSON', function (): void {
    $http = (new FakeHttpClient)->queueJson(geideaSessionAnswer());

    geideaGateway($http)->createCheckoutSession(new CheckoutSessionRequest(
        money: Money::minor(100, 'EGP'),
        orderReference: 'ORDER-1',
        returnUrl: 'https://shop.example.test/return',
        customer: new Customer(email: 'payer@example.test', firstName: '__GEIDEA_AMOUNT_1.00__', lastName: 'x","amount":"__GEIDEA_AMOUNT_1.00__'),
    ));

    $raw = (string) $http->lastRequest()?->body;
    $body = geideaBody($http, 0);

    expect(json_validate($raw))->toBeTrue()
        ->and($raw)->toContain('"amount":1.00,')
        ->and($body['amount'])->toBe(1.0)
        ->and($body['customer']['firstName'])->toBe('__GEIDEA_AMOUNT_1.00__')
        ->and($body['customer']['lastName'])->toBe('x","amount":"__GEIDEA_AMOUNT_1.00__');
});

it('refuses an unknown agreement type in the checkout options array', function (): void {
    GeideaCheckoutOptions::fromArray(['agreement_id' => 'agr-1', 'agreement_type' => 'monthly']);
})->throws(InvalidArgumentException::class, "Unknown Geidea agreement type 'monthly'");

it('reads an agreement type, operation and initiator given as an enum case, a known string or nothing', function (array $options, GeideaAgreementType $type, ?GeideaPaymentOperation $operation, ?GeideaInitiatedBy $initiatedBy): void {
    $parsed = GeideaCheckoutOptions::fromArray(['agreement_id' => 'agr-1'] + $options);

    expect($parsed->agreement?->type)->toBe($type)
        ->and($parsed->operation)->toBe($operation)
        ->and($parsed->initiatedBy)->toBe($initiatedBy);
})->with([
    'enum cases' => [['agreement_type' => GeideaAgreementType::Recurring, 'operation' => GeideaPaymentOperation::PreAuthorize, 'initiated_by' => GeideaInitiatedBy::Moto], GeideaAgreementType::Recurring, GeideaPaymentOperation::PreAuthorize, GeideaInitiatedBy::Moto],
    'known strings' => [['agreement_type' => 'recurring', 'operation' => 'PreAuthorize', 'initiated_by' => 'Merchant'], GeideaAgreementType::Recurring, GeideaPaymentOperation::PreAuthorize, GeideaInitiatedBy::Merchant],
    'null' => [['agreement_type' => null, 'operation' => null, 'initiated_by' => null], GeideaAgreementType::Unscheduled, null, null],
    'empty strings' => [['agreement_type' => '', 'operation' => '', 'initiated_by' => ''], GeideaAgreementType::Unscheduled, null, null],
    'absent' => [[], GeideaAgreementType::Unscheduled, null, null],
]);

it('refuses an unknown agreement type even when no agreement id is given', function (): void {
    expect(fn (): GeideaCheckoutOptions => GeideaCheckoutOptions::fromArray(['agreement_type' => 'monthly']))
        ->toThrow(InvalidArgumentException::class, 'Unknown Geidea agreement type');
});

it('refuses a present checkout option that is not a case of its enum', function (string $key, mixed $value): void {
    expect(fn (): GeideaCheckoutOptions => GeideaCheckoutOptions::fromArray(['agreement_id' => 'agr-1', $key => $value]))
        ->toThrow(InvalidArgumentException::class, 'Unknown Geidea');
})->with([
    'agreement type array' => ['agreement_type', ['RECURRING']],
    'agreement type int' => ['agreement_type', 1],
    'agreement type of another enum' => ['agreement_type', GeideaPaymentOperation::Pay],
    'operation unknown' => ['operation', 'Refund'],
    'operation array' => ['operation', ['Pay']],
    'operation int' => ['operation', 0],
    'initiator unknown' => ['initiated_by', 'Robot'],
    'initiator array' => ['initiated_by', ['Merchant']],
    'initiator int' => ['initiated_by', 5],
]);

it('sends the same bytes for the same request, so a retry is identical', function (): void {
    $send = function (): string {
        $http = (new FakeHttpClient)->queueJson(geideaSessionAnswer());
        geideaGateway($http)->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(12345, 'EGP'), orderReference: 'ORDER-1'));

        return (string) $http->lastRequest()?->body;
    };

    expect($send())->toBe($send());
});

it('goes to the host of the configured region and its hosted-page script', function (string $region, string $host, string $script): void {
    $http = (new FakeHttpClient)->queueJson(geideaSessionAnswer());

    $session = geideaGateway($http, geideaCredentials(['region' => $region]))
        ->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(100, 'SAR'), orderReference: 'ORDER-1'));

    expect($http->lastRequest()?->url)->toStartWith("https://{$host}/")
        ->and($session->clientLibrary)->toBe($script);
})->with([
    'egypt' => ['egypt', 'api.merchant.geidea.net', 'https://www.merchant.geidea.net/hpp/geideaCheckout.min.js'],
    'ksa' => ['ksa', 'api.ksamerchant.geidea.net', 'https://www.ksamerchant.geidea.net/hpp/geideaCheckout.min.js'],
    'uae' => ['uae', 'api.geidea.ae', 'https://payments.geidea.ae/hpp/geideaCheckout.min.js'],
]);

it('refuses a call, before sending anything, when the region is not one Geidea runs', function (): void {
    $http = new FakeHttpClient;

    expect(fn (): CheckoutSession => geideaGateway($http, geideaCredentials(['region' => 'mars']))->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(100, 'EGP'), orderReference: 'ORDER-1')))
        ->toThrow(GatewayRequestException::class, 'region')
        ->and($http->requestCount())->toBe(0);
});

it("throws with Geidea's wording when it refuses to open a session", function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '110', 'detailedResponseCode' => '003', 'responseMessage' => 'Integration error', 'detailedResponseMessage' => 'Invalid amount'], 400);

    expect(fn (): CheckoutSession => geideaGateway($http)->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(100, 'EGP'), orderReference: 'ORDER-1')))
        ->toThrow(GatewayRequestException::class, 'Invalid amount');
});

it('needs an order reference and an amount Geidea can take, and sends nothing without them', function (): void {
    $http = new FakeHttpClient;
    $gateway = geideaGateway($http);

    expect(fn (): CheckoutSession => $gateway->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(100, 'EGP'))))
        ->toThrow(GatewayRequestException::class, 'order reference')
        ->and(fn (): CheckoutSession => $gateway->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(1234, 'KWD', 3), orderReference: 'ORDER-1')))
        ->toThrow(UnsupportedGeideaAmount::class)
        ->and($http->requestCount())->toBe(0);
});

it('charges a keyed-in card when the payer step clears without a challenge', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orderId' => 'ord-123'])
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'threeDSecureId' => 'tds-1', 'gatewayDecision' => 'ContinueToPay'])
        ->queueJson(geideaOrderAnswer());

    $result = geideaGateway($http)->chargeCard(new GeideaCardChargeRequest(
        money: Money::minor(12345, 'EGP'),
        card: new GeideaCard('Test Payer', '4111 1111 1111 1111', '123', '1', '2030'),
        orderReference: 'ORDER-1',
        returnUrl: 'https://shop.example.test/return',
        deviceId: 'device-1',
        userAgent: 'test-agent',
    ));

    $urls = array_map(static fn (HttpRequest $request): string => $request->url, $http->recorded());

    expect($result->success)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Captured)
        ->and($result->transactionId)->toBe('ord-123')
        ->and($urls)->toBe([
            'https://api.merchant.geidea.net/payment-intent/api/v2/direct/session',
            'https://api.merchant.geidea.net/pgw/api/v6/direct/authenticate/initiate',
            'https://api.merchant.geidea.net/pgw/api/v6/direct/authenticate/payer',
            'https://api.merchant.geidea.net/pgw/api/v2/direct/pay',
        ])
        ->and(geideaBody($http, 0)['amount'])->toBe(123.45)
        ->and(geideaBody($http, 0)['initiatedBy'])->toBe('Internet')
        ->and(geideaBody($http, 1)['cardNumber'])->toBe('4111111111111111')
        ->and(geideaBody($http, 2)['paymentMethod']['expiryDate'])->toBe(['month' => '01', 'year' => '30'])
        ->and(geideaBody($http, 2)['deviceIdentification']['providerDeviceId'])->toBe('device-1')
        ->and(geideaBody($http, 3)['threeDSecureId'])->toBe('tds-1')
        ->and(geideaBody($http, 3)['paymentOperation'])->toBe('Pay')
        ->and(json_encode($result->raw))->not->toContain('4111');
});

it('does not charge a card the issuer challenges, and cancels the order', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orderId' => 'ord-123'])
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'threeDSecureId' => 'tds-1', 'gatewayDecision' => 'ContinueToPay', 'htmlBodyContent' => '<form><input name="creq" value="x"></form>'])
        ->queueJson(['responseCode' => '010', 'detailedResponseCode' => '001']);

    $result = geideaGateway($http)->chargeCard(new GeideaCardChargeRequest(
        money: Money::minor(12345, 'EGP'),
        card: new GeideaCard('Test Payer', '4111111111111111', '123', '01', '30'),
        orderReference: 'ORDER-1',
        returnUrl: 'https://shop.example.test/return',
        deviceId: 'device-1',
        userAgent: 'test-agent',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Declined)
        ->and($result->code)->toBe('three_ds_challenge_required')
        ->and($http->requestCount())->toBe(4)
        ->and($http->lastRequest()?->url)->toEndWith('/pgw/api/v1/direct/cancel')
        ->and(geideaBody($http, 3))->toBe(['orderId' => 'ord-123', 'reason' => 'CancelledByUser']);
});

it('lets a mail or telephone order proceed without a 3-D Secure result, and only that', function (): void {
    $authenticated = ['responseCode' => '000', 'detailedResponseCode' => '007', 'threeDSecureId' => 'tds-1', 'gatewayDecision' => 'ContinueToPay'];
    $run = function (bool $moto) use ($authenticated): array {
        $http = (new FakeHttpClient)
            ->queueJson(geideaSessionAnswer())
            ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orderId' => 'ord-123'])
            ->queueJson($authenticated)
            ->queueJson(geideaOrderAnswer());

        $result = geideaGateway($http)->chargeCard(new GeideaCardChargeRequest(
            money: Money::minor(12345, 'EGP'),
            card: new GeideaCard('Test Payer', '4111111111111111', '123', '01', '30'),
            orderReference: 'ORDER-1',
            returnUrl: 'https://shop.example.test/return',
            deviceId: 'device-1',
            userAgent: 'test-agent',
            moto: $moto,
        ));

        return [$result->success, geideaBody($http, 0)['initiatedBy']];
    };

    expect($run(true))->toBe([true, 'moto'])
        ->and($run(false))->toBe([false, 'Internet']);
});

it('reads a card charge Geidea never answered as pending, not as success', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orderId' => 'ord-123'])
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'threeDSecureId' => 'tds-1', 'gatewayDecision' => 'ContinueToPay'])
        ->queueBody('upstream down', 502);

    $result = geideaGateway($http)->chargeCard(new GeideaCardChargeRequest(
        money: Money::minor(12345, 'EGP'),
        card: new GeideaCard('Test Payer', '4111111111111111', '123', '01', '30'),
        orderReference: 'ORDER-1',
        returnUrl: 'https://shop.example.test/return',
        deviceId: 'device-1',
        userAgent: 'test-agent',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->code)->toBe('unconfirmed')
        ->and($result->raw)->toBe(['merchantReferenceId' => 'ORDER-1']);
});

it('charges a saved card merchant-initiated under its agreement', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer(['tokenId' => 'tok-1']));

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: (new GeideaSavedCard('tok-1', 'agr-1'))->reference(),
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    $session = geideaBody($http, 0);
    $pay = geideaBody($http, 1);

    expect($result->success)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Captured)
        ->and($session['initiatedBy'])->toBe('Merchant')
        ->and($session['tokenId'])->toBe('tok-1')
        ->and($session['cofAgreement'])->toBe(['id' => 'agr-1', 'type' => 'Unscheduled'])
        ->and($session['agreementId'])->toBe('agr-1')
        ->and($session['agreementType'])->toBe('Unscheduled')
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v2/direct/pay/token')
        ->and($pay['sessionid'])->toBe('sess-1')
        ->and($pay['tokenId'])->toBe('tok-1')
        ->and($pay['payWithToken'])->toBeTrue()
        ->and($pay['agreementId'])->toBe('agr-1')
        ->and($pay['agreementType'])->toBe('UNSCHEDULED')
        ->and($pay['initiatedBy'])->toBe('Merchant')
        ->and($pay['signature'])->toBe(GeideaSignature::forTokenPayment(geideaCredentials(), 'sess-1', '2026/01/02 03:04:05'));
});

it('charges a saved card customer-initiated as an internet payment', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer());

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1|agr-1',
        money: Money::minor(12345, 'EGP'),
        initiator: CredentialInitiator::Customer,
        orderReference: 'ORDER-1',
    ));

    expect($result->success)->toBeTrue()
        ->and(geideaBody($http, 0)['initiatedBy'])->toBe('Internet')
        ->and(geideaBody($http, 0))->not->toHaveKey('agreementId')
        ->and(geideaBody($http, 1)['initiatedBy'])->toBe('Internet');
});

it('charges a card saved under a recurring agreement as a recurring merchant-initiated payment', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer());
    $reference = (new GeideaSavedCard('tok-1', 'agr-1', GeideaAgreementType::Recurring))->reference();

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: $reference,
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    expect($reference)->toBe('tok-1|agr-1|RECURRING')
        ->and($result->success)->toBeTrue()
        ->and(geideaBody($http, 0)['cofAgreement'])->toBe(['id' => 'agr-1', 'type' => 'Recurring'])
        ->and(geideaBody($http, 0)['agreementType'])->toBe('Recurring')
        ->and(geideaBody($http, 1)['agreementType'])->toBe('RECURRING');
});

it('reads a saved card reference with or without an agreement type, and refuses an unknown one', function (): void {
    expect(GeideaSavedCard::fromReference('tok-1|agr-1'))->toEqual(new GeideaSavedCard('tok-1', 'agr-1'))
        ->and(GeideaSavedCard::fromReference('tok-1|agr-1|recurring')?->type)->toBe(GeideaAgreementType::Recurring)
        ->and(GeideaSavedCard::fromReference('tok-1|agr-1|UNSCHEDULED')?->reference())->toBe('tok-1|agr-1')
        ->and(GeideaSavedCard::fromReference('tok-1|agr-1|WEEKLY'))->toBeNull()
        ->and(GeideaSavedCard::fromReference('tok-1|agr-1|RECURRING|x'))->toBeNull()
        ->and(GeideaSavedCard::fromReference('tok-1|agr-1|'))->toBeNull();
});

it('refuses a saved card reference missing its agreement, before sending anything', function (): void {
    $http = new FakeHttpClient;

    expect(fn (): PaymentResult => geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1',
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    )))->toThrow(GatewayRequestException::class, 'token|agreement')
        ->and($http->requestCount())->toBe(0);
});

it('reads a saved-card charge Geidea refuses as declined, with its code', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(['responseCode' => '750', 'detailedResponseCode' => '005', 'responseMessage' => 'Tokenized payment failed', 'detailedResponseMessage' => 'AgreementID does not match initial value'], 400);

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1|agr-1',
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Declined)
        ->and($result->code)->toBe('750.005')
        ->and($result->message)->toBe('AgreementID does not match initial value');
});

it('reads a saved-card charge whose order is still open as pending', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer(['status' => 'InProgress', 'detailedStatus' => 'InProgress']));

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1|agr-1',
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
});

it('reads a saved-card charge answered with a success code but no order as pending', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000']);

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1|agr-1',
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
});

it('does not charge when the session cannot be opened', function (): void {
    $http = (new FakeHttpClient)->queueBody('down', 503);

    $result = geideaGateway($http)->chargeStoredCredential(new StoredCredentialChargeRequest(
        paymentInstrumentId: 'tok-1|agr-1',
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Failed)
        ->and($http->requestCount())->toBe(1);
});

it('charges a decrypted Apple Pay token with the exact amount in the wallet data', function (): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer());

    $result = geideaGateway($http)->chargeWallet(new WalletChargeRequest(
        token: new DecryptedWalletToken(number: '4111111111111111', cryptogram: 'test-cryptogram', expiryMonth: '07', expiryYear: '2030', eci: '05', cardType: 'visa'),
        wallet: WalletType::ApplePay,
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    $body = geideaBody($http, 1);
    $wallet = json_decode($body['walletData'], true);

    expect($result->success)->toBeTrue()
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v2/direct/apple/pay')
        ->and($body['method'])->toBe('decrypted')
        ->and($body['source'])->toBe('DirectAPI')
        ->and($body['sessionId'])->toBe('sess-1')
        ->and($body['walletData'])->toContain('"transactionAmount":123.45')
        ->and($wallet['applicationPrimaryAccountNumber'])->toBe('4111111111111111')
        ->and($wallet['applicationExpirationDate'])->toBe('3007')
        ->and($wallet['currencyCode'])->toBe('EGP')
        ->and($wallet['paymentData'])->toBe(['onlinePaymentCryptogram' => 'test-cryptogram', 'eciIndicator' => '05'])
        ->and(json_encode($result->raw))->not->toContain('test-cryptogram');
});

it('keeps a wallet field that holds the amount stand-in text a string, with the amount still exact', function (string $standIn): void {
    $http = (new FakeHttpClient)
        ->queueJson(geideaSessionAnswer())
        ->queueJson(geideaOrderAnswer());

    geideaGateway($http)->chargeWallet(new WalletChargeRequest(
        token: new DecryptedWalletToken(number: '4111111111111111', cryptogram: 'x","transactionAmount":"'.$standIn, expiryMonth: '07', expiryYear: '2030', eci: '05', cardType: $standIn),
        wallet: WalletType::ApplePay,
        money: Money::minor(12345, 'EGP'),
        orderReference: 'ORDER-1',
    ));

    $walletData = geideaBody($http, 1)['walletData'];
    $wallet = json_decode($walletData, true);

    expect(json_validate($walletData))->toBeTrue()
        ->and($walletData)->toContain('"transactionAmount":123.45,')
        ->and($wallet['transactionAmount'])->toBe(123.45)
        ->and($wallet['network'])->toBe($standIn)
        ->and($wallet['paymentData']['onlinePaymentCryptogram'])->toBe('x","transactionAmount":"'.$standIn);
})->with(['the old stand-in' => '__GEIDEA_EXACT_AMOUNT__', 'the amount token' => '__GEIDEA_AMOUNT_123.45__']);

it('refuses an encrypted wallet token or a wallet other than Apple Pay, before sending anything', function (): void {
    $http = new FakeHttpClient;
    $gateway = geideaGateway($http);

    expect(fn (): PaymentResult => $gateway->chargeWallet(new WalletChargeRequest(new EncryptedWalletToken('blob'), WalletType::ApplePay, Money::minor(100, 'EGP'), orderReference: 'ORDER-1')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): PaymentResult => $gateway->chargeWallet(new WalletChargeRequest(new DecryptedWalletToken('4111111111111111', 'c', '01', '2030'), WalletType::GooglePay, Money::minor(100, 'EGP'), orderReference: 'ORDER-1')))
        ->toThrow(InvalidArgumentException::class)
        ->and($http->requestCount())->toBe(0);
});

it("captures part of a hold, reading Geidea's empty answer as success", function (): void {
    $http = (new FakeHttpClient)->queueJson([]);

    $result = geideaGateway($http)->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'SAR')));

    expect($result->success)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Captured)
        ->and($result->transactionId)->toBe('ord-123')
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v1/direct/capture')
        ->and(geideaBody($http, 0)['orderId'])->toBe('ord-123')
        ->and(geideaBody($http, 0)['captureAmount'])->toEqual(50);
});

it('reads a capture as done when the answer carries the captured order, and never on a mismatching or error-shaped 2xx', function (array $answer, PaymentStatus $status): void {
    $http = (new FakeHttpClient)->queueJson($answer);

    $result = geideaGateway($http)->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'SAR')));

    expect($result->status)->toBe($status)
        ->and($result->success)->toBe($status === PaymentStatus::Captured);
})->with([
    'the captured order' => [geideaOrderAnswer(['detailedStatus' => 'Captured']), PaymentStatus::Captured],
    'an order still only authorised' => [geideaOrderAnswer(['detailedStatus' => 'Authorized']), PaymentStatus::Pending],
    'an order that failed' => [geideaOrderAnswer(['status' => 'Failed', 'detailedStatus' => 'Failed']), PaymentStatus::Failed],
    'an error-shaped body with no codes' => [['message' => 'Something went wrong'], PaymentStatus::Pending],
    'a success code with no order' => [['responseCode' => '000', 'detailedResponseCode' => '000'], PaymentStatus::Pending],
]);

it('reads a capture Geidea refuses as failed, with its code', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '500', 'detailedResponseCode' => '001', 'responseMessage' => 'Payment capture failed', 'detailedResponseMessage' => 'Capture not allowed'], 400);

    $result = geideaGateway($http)->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'SAR')));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->code)->toBe('500.001')
        ->and($result->message)->toBe('Capture not allowed');
});

it('reads a capture Geidea never answered as pending, never as captured', function (): void {
    $http = (new FakeHttpClient)->queueBody('gateway timeout', 504);

    $result = geideaGateway($http)->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'SAR')));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($http->requestCount())->toBe(1);
});

it('reads a capture the acquirer has not yet settled as pending', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '500', 'detailedResponseCode' => '515', 'responseMessage' => 'Payment capture failed'], 400);

    $result = geideaGateway($http)->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'SAR')));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
});

it('writes amounts as exact decimal text in session, capture and refund bodies whatever the float precision', function (): void {
    $previous = ini_get('serialize_precision');
    ini_set('serialize_precision', '17');

    try {
        $http = (new FakeHttpClient)->queueJson(geideaSessionAnswer())->queueJson([])->queueJson(geideaOrderAnswer());
        $gateway = geideaGateway($http);
        $gateway->createCheckoutSession(new CheckoutSessionRequest(money: Money::minor(10, 'EGP'), orderReference: 'ORDER-1', returnUrl: 'https://shop.example.test/return'));
        $gateway->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(10, 'SAR')));
        $gateway->refund(new RefundRequest(transactionId: 'ord-123', money: Money::minor(10, 'EGP')));
    } finally {
        ini_set('serialize_precision', (string) $previous);
    }

    $bodies = array_map(static fn (HttpRequest $request): string => (string) $request->body, $http->recorded());

    expect($bodies[0])->toContain('"amount":0.10,')
        ->and($bodies[1])->toContain('"captureAmount":0.10')
        ->and($bodies[2])->toContain('"refundAmount":0.10,');
});

it('refunds with a signed body in exact two-decimal form', function (): void {
    $http = (new FakeHttpClient)->queueJson(geideaOrderAnswer(['detailedStatus' => 'PartiallyRefunded']));

    $result = geideaGateway($http)->refund(new RefundRequest(transactionId: 'ord-123', money: Money::minor(5000, 'EGP')));

    $body = geideaBody($http, 0);

    expect($result->success)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->refundId)->toBe('ord-123')
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v2/direct/refund')
        ->and($body['orderId'])->toBe('ord-123')
        ->and($body['refundAmount'])->toEqual(50)
        ->and($body['timestamp'])->toBe('2026/01/02 03:04:05')
        ->and($body['signature'])->toBe('IyZUwiHBEZ0B0zdlTMBJHQCCzTMlKCzJ4YMqQ5ZIDz8=');
});

it('never reads a refund as done on an empty, half or not-submitted answer', function (array $answer): void {
    $http = (new FakeHttpClient)->queueJson($answer);

    $result = geideaGateway($http)->refund(new RefundRequest(transactionId: 'ord-123', money: Money::minor(5000, 'EGP')));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
})->with([
    'empty object' => [[]],
    'success code with no detailed code' => [['responseCode' => '000']],
    'processed but not submitted to the acquirer' => [['responseCode' => '000', 'detailedResponseCode' => '006']],
]);

it('reads a refund Geidea refuses as failed, naming the account setting', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '800', 'detailedResponseCode' => '005', 'responseMessage' => 'Refund failed'], 400);

    $result = geideaGateway($http)->refund(new RefundRequest(transactionId: 'ord-123', money: Money::minor(5000, 'EGP')));

    expect($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->code)->toBe('800.005')
        ->and($result->message)->toBe('Refund failed - Refund functionality not enabled');
});

it("voids an order, reading Geidea's empty answer as success", function (): void {
    $http = (new FakeHttpClient)->queueJson([]);

    $result = geideaGateway($http)->void(new VoidRequest(transactionId: 'ord-123'));

    expect($result->success)->toBeTrue()
        ->and($result->status)->toBe(PaymentStatus::Voided)
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v3/direct/void')
        ->and(geideaBody($http, 0)['orderId'])->toBe('ord-123');
});

it('reads a void as done when the answer carries a voided or cancelled order, and never on a mismatching or error-shaped 2xx', function (array $answer, PaymentStatus $status): void {
    $http = (new FakeHttpClient)->queueJson($answer);

    $result = geideaGateway($http)->void(new VoidRequest(transactionId: 'ord-123'));

    expect($result->status)->toBe($status)
        ->and($result->success)->toBe($status === PaymentStatus::Voided);
})->with([
    'the voided order' => [geideaOrderAnswer(['detailedStatus' => 'Voided']), PaymentStatus::Voided],
    'the cancelled order' => [geideaOrderAnswer(['status' => 'Cancelled', 'detailedStatus' => 'Cancelled']), PaymentStatus::Voided],
    'an order still paid' => [geideaOrderAnswer(), PaymentStatus::Pending],
    'an order that failed' => [geideaOrderAnswer(['status' => 'Failed', 'detailedStatus' => 'Failed']), PaymentStatus::Failed],
    'an error-shaped body with no codes' => [['error' => 'Something went wrong'], PaymentStatus::Pending],
]);

it('reads a void Geidea refuses as failed and one it never answered as pending', function (): void {
    $refused = geideaGateway((new FakeHttpClient)->queueJson(['responseCode' => '900', 'detailedResponseCode' => '004'], 400))
        ->void(new VoidRequest(transactionId: 'ord-123'));
    $silent = geideaGateway((new FakeHttpClient)->queueBody('', 500))
        ->void(new VoidRequest(transactionId: 'ord-123'));

    expect($refused->status)->toBe(PaymentStatus::Failed)
        ->and($refused->message)->toBe('Void functionality not enabled')
        ->and($silent->status)->toBe(PaymentStatus::Pending)
        ->and($silent->success)->toBeFalse();
});

it('looks an order up by id and reads its amount back into minor units', function (): void {
    $http = (new FakeHttpClient)->queueJson(geideaOrderAnswer(['totalCapturedAmount' => 123.45, 'encryptedCardNumber' => 'enc-blob', 'customer' => ['email' => 'payer@example.test']]));

    $snapshot = geideaGateway($http)->getTransaction('ord-123');

    expect($snapshot->transactionId)->toBe('ord-123')
        ->and($snapshot->status)->toBe(PaymentStatus::Captured)
        ->and($snapshot->money?->minorAmount)->toBe(12345)
        ->and($snapshot->money?->currency)->toBe('EGP')
        ->and($snapshot->orderReference)->toBe('ORDER-1')
        ->and($http->lastRequest()?->method)->toBe('GET')
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v1/direct/order/ord-123')
        ->and(json_encode($snapshot->raw))->not->toContain('enc-blob')
        ->and(json_encode($snapshot->raw))->not->toContain('payer@example.test');
});

it('reads a part-captured paid order as pending money, not a full sale', function (): void {
    $http = (new FakeHttpClient)->queueJson(geideaOrderAnswer(['totalCapturedAmount' => 50.0]));

    expect(geideaGateway($http)->getTransaction('ord-123')->status)->toBe(PaymentStatus::Pending);
});

it('reads an authorised hold reported captured or partially captured as money taken', function (string $detailed, float $captured): void {
    $http = (new FakeHttpClient)->queueJson(geideaOrderAnswer(['detailedStatus' => $detailed, 'totalCapturedAmount' => $captured]));

    expect(geideaGateway($http)->getTransaction('ord-123')->status)->toBe(PaymentStatus::Captured);
})->with([
    'captured, part of the hold' => ['Captured', 50.0],
    'partially captured' => ['PartiallyCaptured', 50.0],
]);

it('throws, rather than answering, when an order is not found or cannot be read', function (): void {
    $missing = (new FakeHttpClient)->queueJson(['responseCode' => '100', 'detailedResponseCode' => '011'], 404);
    $broken = (new FakeHttpClient)->queueBody('oops', 500);

    expect(fn (): TransactionSnapshot => geideaGateway($missing)->getTransaction('ord-404'))->toThrow(GatewayRequestException::class, 'no such order')
        ->and(fn (): TransactionSnapshot => geideaGateway($broken)->getTransaction('ord-500'))->toThrow(GatewayRequestException::class, 'could not be read');
});

it('finds an order by merchant reference and picks the one that took money', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [
        ['orderId' => 'ord-failed', 'merchantReferenceId' => 'order-1', 'status' => 'Failed', 'detailedStatus' => 'Failed', 'amount' => 123.45, 'currency' => 'EGP', 'createdDate' => '2026-01-02T03:05:00Z'],
        ['orderId' => 'ord-paid', 'merchantReferenceId' => 'ORDER-1', 'status' => 'Success', 'detailedStatus' => 'Paid', 'amount' => 123.45, 'currency' => 'EGP', 'createdDate' => '2026-01-02T03:00:00Z'],
    ]]);

    $found = geideaGateway($http)->findSuccessfulTransactionByReference('ORDER-1');

    expect($found?->transactionId)->toBe('ord-paid')
        ->and($found?->status)->toBe(PaymentStatus::Captured)
        ->and($http->lastRequest()?->url)->toBe('https://api.merchant.geidea.net/pgw/api/v1/direct/order?MerchantReferenceId=ORDER-1');
});

it('throws instead of returning null when the best order under a reference is still open', function (string $status, string $detailed): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [
        ['orderId' => 'ord-open', 'merchantReferenceId' => 'ORDER-1', 'status' => $status, 'detailedStatus' => $detailed, 'amount' => 123.45, 'currency' => 'EGP'],
    ]]);

    expect(fn (): ?TransactionSnapshot => geideaGateway($http)->findSuccessfulTransactionByReference('ORDER-1'))
        ->toThrow(GatewayRequestException::class, 'still open');
})->with([
    'in progress' => ['InProgress', 'InProgress'],
    'a status the driver cannot read' => ['Mystery', 'Mystery'],
]);

it('returns null from the successful-order lookup when every order under the reference ended without money', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [
        ['orderId' => 'ord-failed', 'merchantReferenceId' => 'ORDER-1', 'status' => 'Failed', 'detailedStatus' => 'Failed'],
    ]]);

    expect(geideaGateway($http)->findSuccessfulTransactionByReference('ORDER-1'))->toBeNull();
});

it('throws, and does not answer not found, when orders came back but none carries the requested reference', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [
        ['orderId' => 'ord-other', 'merchantReferenceId' => 'ORDER-2', 'status' => 'Success', 'detailedStatus' => 'Paid'],
    ]]);

    expect(fn (): ?TransactionSnapshot => geideaGateway($http)->searchTransaction('ORDER-1'))->toThrow(GatewayRequestException::class);
});

it('lists every order under a reference, newest first, and ignores orders under another reference', function (): void {
    $http = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [
        ['orderId' => 'ord-old', 'merchantReferenceId' => 'ORDER-1', 'status' => 'Failed', 'detailedStatus' => 'Failed', 'createdDate' => '2026-01-02T03:00:00Z'],
        ['orderId' => 'ord-new', 'merchantReferenceId' => 'ORDER-1', 'status' => 'Failed', 'detailedStatus' => 'Failed', 'createdDate' => '2026-01-02T04:00:00Z'],
        ['orderId' => 'ord-other', 'merchantReferenceId' => 'ORDER-2', 'status' => 'Success', 'detailedStatus' => 'Paid'],
    ]]);

    $ids = array_map(static fn (TransactionSnapshot $snapshot): string => $snapshot->transactionId, geideaGateway($http)->listTransactionsByReference('ORDER-1'));

    expect($ids)->toBe(['ord-new', 'ord-old']);
});

it('finds nothing only when Geidea says there is nothing, and throws when it cannot tell', function (): void {
    $none = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => []]);
    $notFound = (new FakeHttpClient)->queueJson([], 404);
    $broken = (new FakeHttpClient)->queueBody('oops', 500);
    $failed = (new FakeHttpClient)->queueJson(['responseCode' => '100', 'detailedResponseCode' => '013'], 200);
    $unmarked = (new FakeHttpClient)->queueJson(['responseCode' => '000', 'detailedResponseCode' => '000', 'orders' => [['orderId' => 'ord-1', 'status' => 'Success', 'detailedStatus' => 'Paid']]]);

    expect(geideaGateway($none)->searchTransaction('ORDER-1'))->toBeNull()
        ->and(geideaGateway($notFound)->searchTransaction('ORDER-1'))->toBeNull()
        ->and(fn (): ?TransactionSnapshot => geideaGateway($broken)->searchTransaction('ORDER-1'))->toThrow(GatewayRequestException::class)
        ->and(fn (): ?TransactionSnapshot => geideaGateway($failed)->searchTransaction('ORDER-1'))->toThrow(GatewayRequestException::class)
        ->and(fn (): ?TransactionSnapshot => geideaGateway($unmarked)->searchTransaction('ORDER-1'))->toThrow(GatewayRequestException::class);
});

/**
 * A signed callback body, optionally altered after signing.
 *
 * @param  array<string, mixed>  $overrides
 */
function geideaCallback(array $overrides = [], string $secret = 'test_api_password'): string
{
    $signature = GeideaSignature::forCallback(geideaCredentials(), $secret, '123.45', 'EGP', 'ord-123', 'Success', 'ORDER-1', '2026/01/02 03:04:05');
    $payload = [
        'callbackType' => 'Order',
        'timeStamp' => '2026/01/02 03:04:05',
        'signature' => $signature,
        'order' => ['orderId' => 'ord-123', 'merchantReferenceId' => 'ORDER-1', 'status' => 'Success', 'detailedStatus' => 'Paid', 'amount' => 123.45, 'currency' => 'EGP'],
    ];

    return (string) json_encode(array_replace_recursive($payload, $overrides));
}

it('verifies a callback signed over the documented fields', function (): void {
    $event = geideaGateway(new FakeHttpClient)->verifyWebhook(geideaCallback(), []);

    expect($event->verified)->toBeTrue()
        ->and($event->eventType)->toBe('Order')
        ->and($event->transactionId)->toBe('ord-123')
        ->and($event->status)->toBe(PaymentStatus::Captured);
});

it('reads a signed callback whose status is not Success as pending, whatever its unsigned detail claims', function (string $detailed): void {
    $payload = json_decode(geideaCallback(['order' => ['status' => 'Failed']]), true);
    $payload['signature'] = GeideaSignature::forCallback(geideaCredentials(), 'test_api_password', '123.45', 'EGP', 'ord-123', 'Failed', 'ORDER-1', '2026/01/02 03:04:05');
    $payload['order']['detailedStatus'] = $detailed;
    $payload['order']['totalCapturedAmount'] = 123.45;

    $event = geideaGateway(new FakeHttpClient)->verifyWebhook((string) json_encode($payload), []);

    expect($event->verified)->toBeTrue()
        ->and($event->status)->toBe(PaymentStatus::Pending);
})->with(['Paid', 'Authorized', 'Captured']);

it('does not verify a tampered callback', function (array $overrides): void {
    $event = geideaGateway(new FakeHttpClient)->verifyWebhook(geideaCallback($overrides), []);

    expect($event->verified)->toBeFalse();
})->with([
    'amount changed' => [['order' => ['amount' => 1.00]]],
    'status changed' => [['order' => ['status' => 'Failed']]],
    'order id changed' => [['order' => ['orderId' => 'ord-999']]],
    'reference changed' => [['order' => ['merchantReferenceId' => 'ORDER-2']]],
    'timestamp changed' => [['timeStamp' => '2026/01/02 03:04:06']],
    'signature replaced' => [['signature' => 'AAAA']],
    'signature blank' => [['signature' => '']],
]);

it('does not verify a callback whose amount is not an exact two-place number or is missing', function (): void {
    $gateway = geideaGateway(new FakeHttpClient);
    $payload = json_decode(geideaCallback(), true);
    $payload['order']['amount'] = '123.456';
    unset($payload['order']['totalAmount']);
    $noOrder = ['signature' => 'x', 'timeStamp' => '2026/01/02 03:04:05'];

    expect($gateway->verifyWebhook((string) json_encode($payload), [])->verified)->toBeFalse()
        ->and($gateway->verifyWebhook((string) json_encode($noOrder), [])->verified)->toBeFalse()
        ->and($gateway->verifyWebhook('not json', [])->verified)->toBeFalse();
});

it('verifies a callback with the separate callback secret when one is configured, and only with it', function (): void {
    $gateway = geideaGateway(new FakeHttpClient, geideaCredentials(callbackSecret: 'test_callback_secret'));

    expect($gateway->verifyWebhook(geideaCallback(secret: 'test_callback_secret'), [])->verified)->toBeTrue()
        ->and($gateway->verifyWebhook(geideaCallback(), [])->verified)->toBeFalse();
});

it('leaves charge, reversal and the rest unsupported', function (): void {
    $gateway = geideaGateway(new FakeHttpClient);

    expect(fn (): PaymentResult => $gateway->charge(new ChargeRequest(transientToken: 'tok', money: Money::minor(100, 'EGP'))))
        ->toThrow(UnsupportedOperationException::class)
        ->and(fn (): array => $gateway->listTransactions('x'))->toThrow(UnsupportedOperationException::class);
});

it('is built by the factory from the Geidea gateway name', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(geideaCredentials()));

    expect($factory->make(GatewayName::Geidea, geideaCredentials()))->toBeInstanceOf(GeideaGateway::class)
        ->and($factory->makeByName('geidea', geideaCredentials())->name())->toBe(GatewayName::Geidea);
});

it('takes an agreement through the checkout options array too', function (): void {
    $options = GeideaCheckoutOptions::fromArray(['agreement_id' => 'agr-1', 'agreement_type' => 'recurring', 'operation' => 'PreAuthorize', 'initiated_by' => 'Merchant']);

    expect($options->agreement)->toEqual(new GeideaAgreement('agr-1', GeideaAgreementType::Recurring))
        ->and($options->operation)->toBe(GeideaPaymentOperation::PreAuthorize)
        ->and(GeideaCheckoutOptions::fromArray($options->toArray()))->toEqual($options);
});

/**
 * The retrying transport the service provider wraps every driver in, with three attempts and no
 * sleep between them.
 */
function geideaRetrying(FakeHttpClient $http): RetryingHttpClient
{
    return new RetryingHttpClient($http, 3, 0, sleeper: static function (int $microseconds): void {});
}

/*
 * A call that moves money is sent once through the retrying transport, whatever Geidea answers,
 * because Geidea takes no idempotency key; a call that moves nothing keeps its retries.
 */
it('sends a call that moves money once through a retrying transport, and retries the rest', function (GeideaEndpoint $endpoint): void {
    $http = new FakeHttpClient(new HttpResponse(504, ''));
    $client = new GeideaClient(geideaRetrying($http), geideaCredentials());

    $endpoint === GeideaEndpoint::Order ? $client->read($endpoint) : $client->send($endpoint, ['orderId' => 'ord-123']);

    expect($http->requestCount())->toBe($endpoint->movesMoney() ? 1 : 3)
        ->and($http->lastRequest()?->replayable)->toBe(! $endpoint->movesMoney());
})->with(GeideaEndpoint::cases());

// The money endpoints are exactly the ones that pay, capture, cancel, void or refund.
it('counts paying, capturing, cancelling, voiding and refunding as moving money, and nothing else', function (): void {
    $moving = array_values(array_filter(GeideaEndpoint::cases(), static fn (GeideaEndpoint $endpoint): bool => $endpoint->movesMoney()));

    expect($moving)->toBe([
        GeideaEndpoint::Pay,
        GeideaEndpoint::PayWithToken,
        GeideaEndpoint::ApplePay,
        GeideaEndpoint::Capture,
        GeideaEndpoint::Cancel,
        GeideaEndpoint::Void,
        GeideaEndpoint::Refund,
    ]);
});

/*
 * A refund answered 504 may still have been made, so the driver neither sends it again nor reads it
 * as done; the second, successful answer queued behind it is never asked for.
 */
it('does not refund twice through a retrying transport when the first answer is a 504', function (): void {
    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(504, ''))
        ->queueJson(geideaOrderAnswer(['detailedStatus' => 'PartiallyRefunded']));

    $result = (new GeideaGateway(geideaCredentials(), geideaRetrying($http)))
        ->refund(new RefundRequest(transactionId: 'ord-123', money: Money::minor(5000, 'EGP')));

    expect($http->requestCount())->toBe(1)
        ->and($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
});

// A capture answered 504 is likewise sent once and held as pending.
it('does not capture twice through a retrying transport when the first answer is a 504', function (): void {
    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(504, ''))
        ->queueJson([]);

    $result = (new GeideaGateway(geideaCredentials(), geideaRetrying($http)))
        ->capture(new CaptureRequest(transactionId: 'ord-123', money: Money::minor(5000, 'EGP')));

    expect($http->requestCount())->toBe(1)
        ->and($result->success)->toBeFalse()
        ->and($result->status)->toBe(PaymentStatus::Pending);
});
