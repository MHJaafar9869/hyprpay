<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Http\Controllers;

use Closure;
use Hyprpay\Payments\Domain\Enum\HostedFieldsError;
use Hyprpay\Payments\Domain\Enum\PaymentStatus;
use Hyprpay\Payments\Domain\Exception\HostedFieldsException;
use Hyprpay\Payments\Domain\Exception\UnsupportedOperationException;
use Hyprpay\Payments\Domain\Result\PayerAuthResult;
use Hyprpay\Payments\Domain\Result\PaymentResult;
use Hyprpay\Payments\Infrastructure\HostedFields\HostedFieldsCheckout;
use Hyprpay\Payments\Infrastructure\Http\HostedFieldsResponse;
use Hyprpay\Payments\Infrastructure\Http\Middleware\AuthenticateHostedFieldsSession;
use Hyprpay\Payments\Infrastructure\Http\Requests\EnrollPayerAuthInput;
use Hyprpay\Payments\Infrastructure\Http\Requests\PayInput;
use Hyprpay\Payments\Infrastructure\Http\Requests\TransientTokenInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The browser side of a hosted card fields payment.
 *
 * Every action runs behind {@see AuthenticateHostedFieldsSession}, takes its session from the
 * verified client token, validates the body through its input class, and hands the work to
 * {@see HostedFieldsCheckout}. Answers are JSON. A gateway answer is
 * `{"success": bool, "data": {...}}`, with a `code` when it is not a success; a refusal is
 * `{"success": false, "code": "...", "message": "..."}` with the status its
 * {@see HostedFieldsError} names. Gateway error details stay on the server.
 */
final readonly class HostedFieldsController
{
    private const PENDING_MESSAGE = 'The payment result is not known yet. Do not pay again; the merchant will confirm it.';

    /**
     * What the page is told about a charge that did not go through and carries no message of its own.
     */
    private const UNPAID_MESSAGE = 'The payment did not go through.';

    /**
     * @param  HostedFieldsCheckout  $checkout  Runs the session's payment steps.
     * @param  LoggerInterface|null  $logger  Logger for the gateway errors answered as `gateway_error`, or null to log nothing.
     */
    public function __construct(
        private HostedFieldsCheckout $checkout,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * A fresh Microform capture context bound to the session's origin.
     */
    public function context(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $context = $this->checkout->context(AuthenticateHostedFieldsSession::session($request));

            return new JsonResponse(['success' => true, 'data' => [
                'capture_context' => $context->jwt,
                'client_library' => $context->clientLibrary,
                'client_library_integrity' => $context->clientLibraryIntegrity,
            ]]);
        });
    }

    /**
     * Start 3-D Secure device data collection for the card.
     */
    public function setupPayerAuth(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $input = TransientTokenInput::fromRequest($request);
            $result = $this->checkout->setupPayerAuth(AuthenticateHostedFieldsSession::session($request), $input->transientToken);

            return new JsonResponse(array_filter([
                'success' => $result->success,
                'code' => $result->success ? null : HostedFieldsError::PayerAuthFailed->value,
                'data' => [
                    'status' => $result->status,
                    'access_token' => $result->accessToken,
                    'reference_id' => $result->referenceId,
                    'device_data_collection_url' => $result->deviceDataCollectionUrl,
                ],
            ], static fn (mixed $value): bool => $value !== null));
        });
    }

    /**
     * Enroll the card in 3-D Secure; the answer says whether a challenge is needed.
     */
    public function enrollPayerAuth(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $input = EnrollPayerAuthInput::fromRequest($request);
            $result = $this->checkout->enrollPayerAuth(
                AuthenticateHostedFieldsSession::session($request),
                $input->transientToken,
                $input->referenceId,
                $input->device,
                $input->billTo,
                $input->deviceFingerprintId,
            );

            return $this->authentication($result);
        });
    }

    /**
     * Finish a 3-D Secure challenge for the card.
     */
    public function validatePayerAuth(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $input = TransientTokenInput::fromRequest($request);

            return $this->authentication(
                $this->checkout->validatePayerAuth(AuthenticateHostedFieldsSession::session($request), $input->transientToken),
            );
        });
    }

    /**
     * Charge the session's amount to the card, once.
     *
     * Answers 200 when the charge is authorized or captured; 402 with `payment_declined` or
     * `payment_failed` when it is not; and 202 with `payment_pending` when its outcome is not
     * known (the gateway's answer was lost, or the gateway holds it for review), in which case
     * the page must not offer another payment. A repeated call replays the first answer, even
     * once the session has expired.
     */
    public function pay(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): JsonResponse {
            $session = AuthenticateHostedFieldsSession::session($request);
            $input = PayInput::fromRequest($request);

            return $this->payment(
                $this->checkout->pay($session, $input->transientToken, $input->billTo, $input->deviceFingerprintId),
                $session->reference,
            );
        });
    }

    /**
     * The fallback answer to a CORS preflight; the middleware answers it before this runs.
     */
    public function preflight(): Response
    {
        return new Response('', 204);
    }

    /**
     * The answer to an enrollment or validation: whether the card is authenticated, or the
     * challenge to show when the issuer asks for one. Cryptogram fields stay on the server.
     */
    private function authentication(PayerAuthResult $result): JsonResponse
    {
        $challenge = $result->success && $result->requiresChallenge();

        return new JsonResponse(array_filter([
            'success' => $result->success,
            'code' => $result->success ? null : HostedFieldsError::PayerAuthFailed->value,
            'data' => [
                'status' => $result->status,
                'authenticated' => $result->success && ! $challenge,
                'challenge_required' => $challenge,
                'step_up_url' => $challenge ? $result->stepUpUrl : null,
                'access_token' => $challenge ? $result->accessToken : null,
            ],
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * The answer to a pay call, with the HTTP status its outcome calls for.
     */
    private function payment(PaymentResult $result, string $reference): JsonResponse
    {
        $pending = $result->status === PaymentStatus::Pending;
        $paid = $result->success && ! $pending;

        return new JsonResponse(array_filter([
            'success' => $paid,
            'code' => match (true) {
                $paid => null,
                $pending => 'payment_pending',
                $result->status === PaymentStatus::Declined => 'payment_declined',
                default => 'payment_failed',
            },
            'data' => [
                'status' => $result->status->value,
                'pending' => $pending,
                'reference' => $reference,
                'transaction_id' => $result->transactionId,
                'reason_code' => $pending ? null : $result->code,
                'message' => $this->message($result, $paid, $pending),
            ],
        ], static fn (mixed $value): bool => $value !== null), match (true) {
            $paid => 200,
            $pending => 202,
            default => 402,
        });
    }

    /**
     * The message for a pay answer: the pending notice, the result's own message, or a default.
     *
     * A result built from a charge error carries no message (see {@see HostedFieldsCheckout::pay()}),
     * so the page gets the default wording for an unpaid charge rather than anything the gateway
     * or the transport said.
     */
    private function message(PaymentResult $result, bool $paid, bool $pending): ?string
    {
        return match (true) {
            $pending => self::PENDING_MESSAGE,
            filled($result->message) => $result->message,
            $paid => null,
            default => self::UNPAID_MESSAGE,
        };
    }

    /**
     * Run an action, turning the package's refusals and gateway errors into JSON answers.
     *
     * Every error from a step keeps the stable JSON shape: any exception that is not one of the
     * package's refusals (a gateway error, a connection failure, a timeout) is answered as
     * `gateway_error` with its default message, so no exception text, URL, or response body
     * reaches the page; it is logged instead. A {@see LogicException} is not caught: it means
     * the package is misconfigured (no signing secret, a cache store without locks), which must
     * fail loudly rather than look like a gateway outage.
     *
     * @param  Closure(): JsonResponse  $action
     */
    private function respond(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (HostedFieldsException $hostedFieldsException) {
            return HostedFieldsResponse::error($hostedFieldsException->error, $hostedFieldsException->getMessage());
        } catch (UnsupportedOperationException) {
            return HostedFieldsResponse::error(HostedFieldsError::GatewayUnsupported);
        } catch (LogicException $logicException) {
            throw $logicException;
        } catch (Throwable $throwable) {
            $this->logGatewayError($throwable);

            return HostedFieldsResponse::error(HostedFieldsError::GatewayError);
        }
    }

    /**
     * Log a gateway error on a hosted fields step, ignoring a logger that throws.
     *
     * The page must still get its `gateway_error` answer with its CORS header; a failing logger
     * would otherwise turn it into a bare 500 the page cannot read.
     */
    private function logGatewayError(Throwable $throwable): void
    {
        try {
            $this->logger?->error('gateway.hosted_fields.gateway_error', ['exception' => $throwable]);
        } catch (Throwable) {
        }
    }
}
