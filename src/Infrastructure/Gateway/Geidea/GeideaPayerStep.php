<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea;

/**
 * Reads the payer-authentication answer of a direct card payment: may the charge go ahead, or does it
 * need a challenge no operator can complete.
 *
 * Kept apart from the gateway so the rule that fails closed on an unrecognised shape is one small,
 * separately readable class.
 */
final class GeideaPayerStep
{
    private const CONTINUE_TO_PAY = 'continuetopay';

    private const FRICTIONLESS_MARKER = 'threedsfrictionlessredirect';

    private const CHALLENGE_MARKERS = ['threedschallengeredirect', 'redirectto3ds1', 'name="pareq"', 'name="creq"'];

    /**
     * Whether the payer step's code lets the charge go ahead: a successful 3-D Secure result, or, for a
     * mail or telephone order, Geidea's "proceed without 3DS" answer.
     */
    public static function cleared(bool $moto, GeideaOperationResult $authenticated): bool
    {
        if ($authenticated->codes?->authenticated() === true) {
            return true;
        }

        return $moto && $authenticated->codes?->proceedsWithoutAuthentication() === true;
    }

    /**
     * A payer step is frictionless only when every part of the answer says so: the decision is
     * `ContinueToPay`, and the redirect content is absent or is Geidea's frictionless redirect and
     * carries no challenge marker. Anything else, including a 3DS1 `PaReq` form or content nobody
     * recognises, is a challenge, so an unknown shape fails closed instead of charging. A bare `creq`
     * is not a marker: it turns up inside base64 payloads of frictionless forms.
     */
    public static function challenges(GeideaOperationResult $authenticated): bool
    {
        $html = strtolower(trim(self::text($authenticated->payload['htmlBodyContent'] ?? null)));
        $frictionless = blank($html) || str_contains($html, self::FRICTIONLESS_MARKER);
        $challenged = array_filter(self::CHALLENGE_MARKERS, static fn (string $marker): bool => str_contains($html, $marker)) !== [];
        if (self::decision($authenticated) !== self::CONTINUE_TO_PAY) {
            return true;
        }

        if (! $frictionless) {
            return true;
        }

        return $challenged;
    }

    /**
     * Geidea's gateway decision for the payer step, lower-cased.
     */
    public static function decision(GeideaOperationResult $result): string
    {
        return strtolower(self::text($result->payload['gatewayDecision'] ?? null));
    }

    /**
     * A scalar as text, or an empty string.
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
