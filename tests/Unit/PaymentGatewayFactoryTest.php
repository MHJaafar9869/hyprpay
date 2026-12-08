<?php

declare(strict_types=1);

use Hyprpay\Payments\Application\PaymentGatewayFactory;
use Hyprpay\Payments\Domain\Contract\PaymentGatewayInterface;
use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Exception\GatewayNotSupportedException;
use Hyprpay\Payments\Infrastructure\Events\RecordingEventDispatcher;
use Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\CybersourceUnifiedCheckoutGateway;
use Hyprpay\Payments\Infrastructure\Gateway\EventDispatchingGateway;
use Hyprpay\Payments\Infrastructure\Gateway\LoggingGateway;
use Hyprpay\Payments\Infrastructure\Gateway\Mpgs\MpgsGateway;
use Hyprpay\Payments\Infrastructure\Http\FakeHttpClient;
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

it('builds the bare CyberSource driver for its own operations even when decorators are configured', function (): void {
    $resolver = recordingResolver(testCredentials());
    $factory = new PaymentGatewayFactory(new FakeHttpClient, $resolver, new RecordingEventDispatcher, new NullLogger);

    expect($factory->cybersource())->toBeInstanceOf(CybersourceUnifiedCheckoutGateway::class)
        ->and($resolver->called)->toBeTrue();
});
