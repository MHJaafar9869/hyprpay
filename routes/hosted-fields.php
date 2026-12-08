<?php

declare(strict_types=1);

use Hyprpay\Payments\Infrastructure\Http\Controllers\HostedFieldsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Hosted card fields routes
|--------------------------------------------------------------------------
|
| Loaded by GatewayServiceProvider only when gateway.hosted_fields.routes.enabled
| is on, inside a group that applies the configured URL prefix, the host's
| middleware, and AuthenticateHostedFieldsSession (name prefix
| "hyprpay.hosted-fields."). The payer's browser calls these with the session's
| client token as a bearer token; the OPTIONS route lets the middleware answer
| CORS preflight for the session's origin.
|
*/

Route::post('/context', [HostedFieldsController::class, 'context'])->name('context');
Route::post('/payer-auth/setup', [HostedFieldsController::class, 'setupPayerAuth'])->name('payer-auth.setup');
Route::post('/payer-auth/enroll', [HostedFieldsController::class, 'enrollPayerAuth'])->name('payer-auth.enroll');
Route::post('/payer-auth/validate', [HostedFieldsController::class, 'validatePayerAuth'])->name('payer-auth.validate');
Route::post('/pay', [HostedFieldsController::class, 'pay'])->name('pay');
Route::options('/{path?}', [HostedFieldsController::class, 'preflight'])->where('path', '.*')->name('preflight');
