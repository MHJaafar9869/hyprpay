<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Enum\GatewayName;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Result\PaymentActivityRecord;
use Hyprpay\Payments\Domain\ValueObject\Money;

it('round-trips a fully populated record through its array form', function (): void {
    $record = PaymentActivityRecord::make(
        'PaymentCharged',
        GatewayName::CybersourceUnifiedCheckout,
        PaymentStatus::Captured,
        true,
        'ORD-1',
        'txn_1',
        'AUTH-1',
        Money::minor(2599, 'USD'),
        '2026-08-24T10:00:00+00:00',
    );

    $restored = PaymentActivityRecord::fromArray($record->toArray());

    expect($restored)->not->toBeNull()
        ->and($restored->operation)->toBe('PaymentCharged')
        ->and($restored->gateway)->toBe(GatewayName::CybersourceUnifiedCheckout)
        ->and($restored->status)->toBe(PaymentStatus::Captured)
        ->and($restored->success)->toBeTrue()
        ->and($restored->orderReference)->toBe('ORD-1')
        ->and($restored->transactionId)->toBe('txn_1')
        ->and($restored->reference)->toBe('AUTH-1')
        ->and($restored->amountMinor)->toBe(2599)
        ->and($restored->currency)->toBe('USD')
        ->and($restored->scale)->toBe(2)
        ->and($restored->recordedAt)->toBe('2026-08-24T10:00:00+00:00');
});

it('preserves a null status, outcome, and amount', function (): void {
    $record = PaymentActivityRecord::make(
        'CheckoutSessionCreated', GatewayName::Fawry, null, null, 'ORD-2', 'REF-9', null, null, '2026-08-24T10:00:00+00:00',
    );

    $restored = PaymentActivityRecord::fromArray($record->toArray());

    expect($restored)->not->toBeNull()
        ->and($restored->status)->toBeNull()
        ->and($restored->success)->toBeNull()
        ->and($restored->amountMinor)->toBeNull()
        ->and($restored->currency)->toBeNull()
        ->and($restored->scale)->toBeNull();
});

it('discards a row with an unknown gateway', function (): void {
    expect(PaymentActivityRecord::fromArray(['gateway' => 'not_a_gateway', 'operation' => 'PaymentCharged']))->toBeNull();
});

it('is successful only when the operation succeeded with a successful status', function (?PaymentStatus $status, ?bool $success, bool $expected): void {
    $record = PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, $status, $success, 'ORD', 'txn', null, null, '2026-08-24T00:00:00+00:00');

    expect($record->isSuccessful())->toBe($expected);
})->with([
    'a capture' => [PaymentStatus::Captured, true, true],
    'a pending payment that succeeded' => [PaymentStatus::Pending, true, true],
    'a call with no known outcome' => [PaymentStatus::Pending, false, false],
    'a decline' => [PaymentStatus::Declined, false, false],
    'an unverified webhook reporting a capture' => [PaymentStatus::Captured, false, false],
    'a record with no status' => [null, true, false],
    'a record with no outcome' => [PaymentStatus::Captured, null, false],
]);

it('is paid only when the operation succeeded with a status that took money', function (?PaymentStatus $status, ?bool $success, bool $expected): void {
    $record = PaymentActivityRecord::make('PaymentCharged', GatewayName::CybersourceUnifiedCheckout, $status, $success, 'ORD', 'txn', null, null, '2026-08-24T00:00:00+00:00');

    expect($record->isPaid())->toBe($expected);
})->with([
    'a capture' => [PaymentStatus::Captured, true, true],
    'an authorization' => [PaymentStatus::Authorized, true, true],
    'a pending step that succeeded' => [PaymentStatus::Pending, true, false],
    'a call with no known outcome' => [PaymentStatus::Pending, false, false],
    'a refund' => [PaymentStatus::Refunded, true, false],
    'a void' => [PaymentStatus::Voided, true, false],
    'a reversal' => [PaymentStatus::Reversed, true, false],
    'a decline' => [PaymentStatus::Declined, false, false],
    'an unverified webhook reporting a capture' => [PaymentStatus::Captured, false, false],
    'a record with no status' => [null, true, false],
    'a record with no outcome' => [PaymentStatus::Captured, null, false],
]);
