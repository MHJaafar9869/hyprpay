<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Command\ChargeRequest;
use Hyprpay\Payments\Domain\Contract\PaymentGatewayInterface;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Exception\GatewayNotSupportedException;
use Hyprpay\Payments\Domain\ValueObject\Money;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\EventDispatchingGateway;
use Hyprpay\Payments\Infrastructure\Gateway\LoggingGateway;
use Hyprpay\Payments\Infrastructure\Gateway\Mpgs\MpgsGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
use Hyprpay\Payments\Tests\Support\FailingLogger;
use Psr\Log\NullLogger;

it('builds the CyberSource driver from explicit credentials without touching the resolver', function (): void {
    $resolver = recordingResolver(testCredentials());
    $factory = new PaymentGatewayFactory(new FakeHttpClient, $resolver);

    $gateway = $factory->make(GatewayName::CybersourceUnifiedCheckout, testCredentials());

    expect($gateway)->toBeInstanceOf(CybersourceUnifiedCheckoutGateway::class)
        ->and($resolver->called)->toBeFalse();
});

it('falls back to the resolver when no credentials are supplied', function (): void {
    $resolver = recordingResolver(testCredentials());
    $factory = new PaymentGatewayFactory(new FakeHttpClient, $resolver);

    $factory->make(GatewayName::CybersourceUnifiedCheckout);

    expect($resolver->called)->toBeTrue();
});

it('builds the MPGS driver', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()));

    expect($factory->make(GatewayName::Mpgs, testCredentials()))->toBeInstanceOf(MpgsGateway::class);
});

it('resolves a driver by its string name', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()));

    expect($factory->makeByName('cybersource_uc', testCredentials()))
        ->toBeInstanceOf(CybersourceUnifiedCheckoutGateway::class);
});

it('throws for an unknown gateway name', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()));

    expect(fn (): PaymentGatewayInterface => $factory->makeByName('unknown_gateway'))->toThrow(GatewayNotSupportedException::class);
});

it('wraps the driver in an event-dispatching decorator when a dispatcher is supplied', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()), new RecordingEventDispatcher);

    expect($factory->make(GatewayName::CybersourceUnifiedCheckout, testCredentials()))
        ->toBeInstanceOf(EventDispatchingGateway::class);
});

it('returns the bare driver when no dispatcher is supplied', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()));

    expect($factory->make(GatewayName::CybersourceUnifiedCheckout, testCredentials()))
        ->toBeInstanceOf(CybersourceUnifiedCheckoutGateway::class);
});

it('wraps the driver in a logging decorator when a logger is supplied', function (): void {
    $factory = new PaymentGatewayFactory(new FakeHttpClient, recordingResolver(testCredentials()), null, new RecordingLogger);

    expect($factory->make(GatewayName::CybersourceUnifiedCheckout, testCredentials()))
        ->toBeInstanceOf(LoggingGateway::class);
});

it('builds drivers that dispatch no events, keeping the logging decorator, from withoutEvents', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $events = new RecordingEventDispatcher;
    $driver = (new PaymentGatewayFactory($http, recordingResolver(testCredentials()), $events, new NullLogger))
        ->withoutEvents()
        ->make(GatewayName::CybersourceUnifiedCheckout, testCredentials());

    $driver->charge(new ChargeRequest(transientToken: 'tt', money: Money::minor(1000, 'USD'), orderReference: 'ORDER-1'));

    expect($driver)->toBeInstanceOf(LoggingGateway::class)
        ->and($events->count())->toBe(0);
});

it('builds the bare CyberSource driver for its own operations even when decorators are configured', function (): void {
    $resolver = recordingResolver(testCredentials());
    $factory = new PaymentGatewayFactory(new FakeHttpClient, $resolver, new RecordingEventDispatcher, new NullLogger);

    expect($factory->cybersource())->toBeInstanceOf(CybersourceUnifiedCheckoutGateway::class)
        ->and($resolver->called)->toBeTrue();
});

it('returns an authorized charge when the operations logger throws', function (): void {
    $http = (new FakeHttpClient)->queueJson(['id' => 'txn-1', 'status' => 'AUTHORIZED']);
    $driver = (new PaymentGatewayFactory($http, recordingResolver(testCredentials()), null, new FailingLogger))
        ->make(GatewayName::CybersourceUnifiedCheckout, testCredentials());

    $result = $driver->charge(new ChargeRequest(transientToken: 'tt', money: Money::minor(1000, 'USD'), orderReference: 'ORDER-1'));

    expect($driver)->toBeInstanceOf(LoggingGateway::class)
        ->and($result->status)->toBe(PaymentStatus::Authorized)
        ->and($result->success)->toBeTrue()
        ->and($result->transactionId)->toBe('txn-1')
        ->and($http->requestCount())->toBe(1);
});
