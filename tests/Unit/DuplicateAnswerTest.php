<?php

declare(strict_types=1);

use Hyprpay\Payments\Domain\Http\HttpResponse;
use Hyprpay\Payments\Infrastructure\Http\DuplicateAnswer;

it('reads a response as a duplicate answer by the same rule as a status and decoded body', function (HttpResponse $response, bool $duplicate): void {
    expect(DuplicateAnswer::isResponse($response))->toBe($duplicate)
        ->and(DuplicateAnswer::is($response->status, $response->json()))->toBe($duplicate);
})->with([
    'a 409 with a JSON body' => [new HttpResponse(409, '{"reason":"CONFLICT"}'), true],
    'a 409 with no body' => [new HttpResponse(409, ''), true],
    'a 409 with an HTML body' => [new HttpResponse(409, '<html>Conflict</html>'), true],
    'a 400 duplicate request' => [new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"DUPLICATE_REQUEST"}'), true],
    'a 400 with another reason' => [new HttpResponse(400, '{"status":"INVALID_REQUEST","reason":"INVALID_DATA"}'), false],
    'a 400 that is not JSON' => [new HttpResponse(400, '<html>Bad Request</html>'), false],
    'a 2xx whose body names a duplicate request' => [new HttpResponse(201, '{"reason":"DUPLICATE_REQUEST"}'), false],
    'a 422 whose body names a duplicate request' => [new HttpResponse(422, '{"reason":"DUPLICATE_REQUEST"}'), false],
]);
