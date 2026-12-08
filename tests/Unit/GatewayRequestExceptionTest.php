<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Exception\GatewayRequestException;

it('reads a status after which the request may have been processed as not retryable', function (int $status): void {
    expect((new GatewayRequestException($status, '<html>'))->isRetryable())->toBeFalse();
})->with([
    'a 500' => [500],
    'a 502' => [502],
    'a 504' => [504],
]);

it('reads a status which says the gateway did not handle the request as retryable', function (int $status): void {
    expect((new GatewayRequestException($status, ''))->isRetryable())->toBeTrue();
})->with([
    'a 408' => [408],
    'a 429' => [429],
    'a 503' => [503],
]);

it('reads a refusal as not retryable', function (int $status): void {
    expect((new GatewayRequestException($status, '{}'))->isRetryable())->toBeFalse();
})->with([
    'a 400' => [400],
    'a 409' => [409],
]);
