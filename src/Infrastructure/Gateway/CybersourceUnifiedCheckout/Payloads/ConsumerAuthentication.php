<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\CybersourceUnifiedCheckout\Payloads;

use Hyprpay\Payments\Domain\Result\PayerAuthResult;

/**
 * Builds a payment's consumerAuthenticationInformation block from a 3-D Secure result.
 *
 * The enrolment and validation answers carry the challenge plumbing (access token, step-up URL,
 * ACS URL) beside the outcome. Only the outcome fields the payments API accepts are copied into
 * the authorization: the cryptogram (`cavv`, `ucafAuthenticationData`), the ECI, `xid`, the
 * PARes and VERes statuses, and the transaction ids and protocol version that tie the
 * authorization to this authentication. Two fields are renamed on the way: the authentication's
 * `specificationVersion` is sent as `paSpecificationVersion`, and its `eci` is sent as `eciRaw`
 * when no `eciRaw` was returned (the network-normalised `eciRaw` is preferred).
 */
final class ConsumerAuthentication
{
    /**
     * Payment field => the authentication-result fields it is read from, first filled one wins.
     *
     * @var array<string, list<string>>
     */
    private const FIELDS = [
        'cavv' => ['cavv'],
        'eciRaw' => ['eciRaw', 'eci'],
        'xid' => ['xid'],
        'ucafAuthenticationData' => ['ucafAuthenticationData'],
        'ucafCollectionIndicator' => ['ucafCollectionIndicator'],
        'paresStatus' => ['paresStatus'],
        'veresEnrolled' => ['veresEnrolled'],
        'authenticationTransactionId' => ['authenticationTransactionId'],
        'directoryServerTransactionId' => ['directoryServerTransactionId'],
        'acsTransactionId' => ['acsTransactionId'],
        'authenticationType' => ['authenticationType'],
        'paSpecificationVersion' => ['paSpecificationVersion', 'specificationVersion'],
        'acsReferenceNumber' => ['acsReferenceNumber'],
        'dsReferenceNumber' => ['dsReferenceNumber'],
    ];

    /**
     * The consumerAuthenticationInformation fields for a charge, read only from the given result.
     *
     * Blank fields are left out, so a result with no outcome fields yields an empty array and the
     * block is omitted from the charge.
     *
     * @param  PayerAuthResult  $result  The 3-D Secure result this server obtained for the charge's token.
     * @return array<string, mixed>
     */
    public static function fromResult(PayerAuthResult $result): array
    {
        $block = $result->consumerAuthenticationInformation;

        return array_filter(
            array_map(static fn (array $sources): mixed => self::firstFilled($block, $sources), self::FIELDS),
            filled(...),
        );
    }

    /**
     * The commerce indicator a 3-D Secure result calls for, or null when it names none.
     *
     * CyberSource returns it in the result's `indicator` (e.g. `vbv`, `spa`), or in
     * `ecommerceIndicator` when `indicator` is absent. When payer authentication and the
     * authorization are separate calls, the authorization must carry it as its
     * `processingInformation.commerceIndicator`, or the payment is not processed as authenticated.
     *
     * @param  PayerAuthResult  $result  The 3-D Secure result this server obtained for the charge's token.
     */
    public static function commerceIndicator(PayerAuthResult $result): ?string
    {
        $indicator = self::firstFilled($result->consumerAuthenticationInformation, ['indicator', 'ecommerceIndicator']);

        return is_string($indicator) ? $indicator : null;
    }

    /**
     * The value of the first source field that is filled, or null when none is.
     *
     * @param  array<string, mixed>  $block  The result's consumerAuthenticationInformation block.
     * @param  list<string>  $sources  Field names to read, in order of preference.
     */
    private static function firstFilled(array $block, array $sources): mixed
    {
        foreach ($sources as $source) {
            if (filled($block[$source] ?? null)) {
                return $block[$source];
            }
        }

        return null;
    }
}
