<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The detailed response codes of Geidea's "API Response Codes and Messages" page that change what the
 * driver does or tells a caller, written the way the page writes them: the response-code group, a dot,
 * the detailed code ("110.003").
 *
 * Geidea sends the two halves as separate fields (`responseCode` "110", `detailedResponseCode`
 * "003"), so {@see self::compose()} joins them. The page lists one block of acquirer errors once, as
 * "x00.501" to "x00.531", for the groups 400, 500, 700, 800 and 900; those cases keep the page's own
 * "x00" value, and "700.511" resolves to "x00.511" so a decline reads the same whichever operation
 * produced it. Codes outside this list resolve to null and fall back to Geidea's own wording; the
 * classification below never treats an unknown code as final or approved.
 */
enum GeideaReasonCode: string
{
    case Declined = 'x00.501';
    case AddressCheckFailed = 'x00.502';
    case AddressAndCvvCheckFailed = 'x00.503';
    case CvvCheckFailed = 'x00.504';
    case DoNotContactIssuer = 'x00.505';
    case InvalidPin = 'x00.506';
    case PinRequired = 'x00.507';
    case PaymentPlanDeclined = 'x00.508';
    case RetryLimitExceeded = 'x00.509';
    case ExpiredCard = 'x00.510';
    case InsufficientFunds = 'x00.511';
    case InvalidCvv = 'x00.512';
    case OrderLocked = 'x00.513';
    case TransactionTypeNotSupported = 'x00.514';
    case ProviderTimedOut = 'x00.515';
    case ReferToIssuer = 'x00.516';
    case NoBalance = 'x00.517';
    case BlockedByProvider = 'x00.518';
    case CancelledByPayer = 'x00.519';
    case AbortedByPayer = 'x00.520';
    case AcquirerSystemError = 'x00.521';
    case SubmittedButNotProcessedByAcquirer = 'x00.522';
    case TransactionPending = 'x00.523';
    case ProviderSystemError = 'x00.524';
    case UnknownProviderError = 'x00.525';
    case UnspecifiedFailureProvider = 'x00.526';
    case DeclinedContactBank = 'x00.527';
    case IssuerTimedOut = 'x00.528';
    case ProviderFormatError = 'x00.529';
    case BankUnavailable = 'x00.530';
    case BankNotFoundForRouting = 'x00.531';
    case Successful = '000.000';
    case SuccessfulWithoutThreeDsCode = '000.001';
    case SuccessfulWithThreeDsCode = '000.002';
    case SuccessfulTokenNotCreated = '000.004';
    case ProcessedButNotSubmittedToAcquirer = '000.006';
    case ContinueWithoutAuthentication = '000.007';
    case ContinueWithAuthenticationAttempt = '000.008';
    case CancelledUser = '010.001';
    case TransactionCancelledUser = '010.002';
    case InternalServerError = '100.013';
    case ClientTimedOut = '100.021';
    case SystemTimedOut = '100.022';
    case MerchantAuthenticationFailed = '100.023';
    case CardOnFileNotEnabled = '100.031';
    case InvalidToken = '750.002';
    case AgreementIdDoesNotMatchInitialValue = '750.005';
    case InitiatedByNotConfigured = '750.006';
    case RefundFunctionalityNotEnabled = '800.005';
    case VoidFunctionalityNotEnabled = '900.004';

    private const ACQUIRER_FAMILY_GROUPS = ['400', '500', '700', '800', '900'];

    /**
     * Whether a value is shaped like a Geidea code ("RRR.DDD", or the older "RRR-DDD").
     */
    public static function looksLikeCode(?string $reason): bool
    {
        return preg_match('/^\d{3}[.-]\d{3}$/', trim((string) $reason)) === 1;
    }

    /**
     * The code a Geidea answer is filed under, "RRR.DDD", or null when Geidea did not send enough to
     * form one. A detailed code that already carries its group ("110.003") is kept as it is.
     */
    public static function compose(?string $responseCode, ?string $detailedResponseCode): ?string
    {
        $detailed = trim((string) $detailedResponseCode);
        $response = trim((string) $responseCode);

        return match (true) {
            self::looksLikeCode($detailed) => str_replace('-', '.', $detailed),
            preg_match('/^\d{3}$/', $response) === 1 && preg_match('/^\d{3}$/', $detailed) === 1 => $response.'.'.$detailed,
            default => null,
        };
    }

    /**
     * The case for a code in "RRR.DDD" or "RRR-DDD" form, or null when it names none of the listed codes.
     */
    public static function fromReason(?string $reason): ?self
    {
        $code = self::looksLikeCode($reason) ? str_replace('-', '.', trim((string) $reason)) : null;

        return match (true) {
            blank($code) => null,
            default => self::tryFrom($code) ?? self::tryFrom(self::acquirerFamilyKey($code)),
        };
    }

    /**
     * Whether Geidea reports the operation as having gone through: every code in its Success group.
     * That includes the notes inside the group that say the payer was not authenticated (000.007) or
     * that the request never reached the acquirer (000.006), so callers that move money read the order
     * as well.
     */
    public function isApproved(): bool
    {
        return str_starts_with($this->value, '000.');
    }

    /**
     * Whether the code says the operation timed out, was submitted, is pending or was not yet
     * processed: the request may still complete at the acquirer, so it is no answer and never a
     * refusal. Treating one as a decline would fail a payment while money may have moved.
     */
    public function isInFlight(): bool
    {
        return match ($this) {
            self::ProviderTimedOut, self::SubmittedButNotProcessedByAcquirer, self::TransactionPending, self::IssuerTimedOut, self::ClientTimedOut, self::SystemTimedOut, self::ProcessedButNotSubmittedToAcquirer => true,
            default => false,
        };
    }

    /**
     * Whether Geidea refused because of how the merchant's account or the card's agreement is set up,
     * not because of the card: card on file not enabled, initiatedBy not configured, or an agreement
     * id that differs from the one the card was saved under.
     */
    public function isAccountSetupRefusal(): bool
    {
        return match ($this) {
            self::CardOnFileNotEnabled, self::InitiatedByNotConfigured, self::AgreementIdDoesNotMatchInitialValue, self::RefundFunctionalityNotEnabled, self::VoidFunctionalityNotEnabled => true,
            default => false,
        };
    }

    /**
     * Whether charging the same card again cannot succeed: an expired card, a wrong CVV, a refer-to-issuer
     * or do-not-contact decline, a card blocked by the provider, an exceeded retry limit or a dead token.
     * A plain decline can be a passing refusal, so it is left retryable.
     */
    public function isHardDecline(): bool
    {
        return match ($this) {
            self::DoNotContactIssuer, self::InvalidPin, self::PaymentPlanDeclined, self::RetryLimitExceeded, self::ExpiredCard, self::InvalidCvv, self::ReferToIssuer, self::BlockedByProvider, self::CancelledByPayer, self::InvalidToken => true,
            default => false,
        };
    }

    /**
     * Geidea's documented wording for the code.
     */
    public function message(): string
    {
        return match ($this) {
            self::Declined => 'Transaction failed',
            self::AddressCheckFailed => 'Address verification check failed',
            self::AddressAndCvvCheckFailed => 'Address verification and CVV check failed',
            self::CvvCheckFailed => 'CVV check failed',
            self::DoNotContactIssuer => 'Transaction failed - do not contact issuer',
            self::InvalidPin => 'Invalid PIN',
            self::PinRequired => 'Transaction failed - PIN required',
            self::PaymentPlanDeclined => 'Transaction failed due to payment plan',
            self::RetryLimitExceeded => 'Retry limit exceeded',
            self::ExpiredCard => 'Transaction failed - expired card',
            self::InsufficientFunds => 'Insufficient funds',
            self::InvalidCvv => 'Transaction failed - invalid CVV',
            self::OrderLocked => 'Order is locked',
            self::TransactionTypeNotSupported => 'Transaction type not supported',
            self::ProviderTimedOut => 'Transaction timed out at the provider',
            self::ReferToIssuer => 'Transaction failed - refer to issuer',
            self::NoBalance => 'Transaction failed - no balance',
            self::BlockedByProvider => 'Transaction blocked by the provider',
            self::CancelledByPayer => 'Transaction cancelled by the payer',
            self::AbortedByPayer => 'Transaction aborted by the payer',
            self::AcquirerSystemError => 'Acquirer system error',
            self::SubmittedButNotProcessedByAcquirer => 'Transaction submitted but not yet processed by the acquirer',
            self::TransactionPending => 'Transaction pending',
            self::ProviderSystemError => 'Provider system error',
            self::UnknownProviderError => 'Unknown provider error',
            self::UnspecifiedFailureProvider => 'Unspecified failure at the provider',
            self::DeclinedContactBank => 'Transaction declined - contact the bank',
            self::IssuerTimedOut => 'Issuer timed out',
            self::ProviderFormatError => 'Provider format error',
            self::BankUnavailable => 'Bank unavailable',
            self::BankNotFoundForRouting => 'Bank not found for routing',
            self::Successful => 'Your transaction was successful',
            self::SuccessfulWithoutThreeDsCode => 'Your transaction was successful - proceed without 3DS verification code',
            self::SuccessfulWithThreeDsCode => 'Your transaction was successful - proceed with 3DS verification code',
            self::SuccessfulTokenNotCreated => 'Your transaction was successful - but token was not created',
            self::ProcessedButNotSubmittedToAcquirer => 'Your transaction was processed automatically, but it was not submitted to the acquirer',
            self::ContinueWithoutAuthentication => 'Continue to pay without successful authentication',
            self::ContinueWithAuthenticationAttempt => 'Continue to pay with authentication attempt',
            self::CancelledUser => 'Cancelled by user',
            self::TransactionCancelledUser => 'Transaction cancelled by user',
            self::InternalServerError => 'Internal Server Error',
            self::ClientTimedOut => 'Client timed out',
            self::SystemTimedOut => 'System timed out',
            self::MerchantAuthenticationFailed => 'Merchant authentication failed',
            self::CardOnFileNotEnabled => 'Card on file not enabled for this account',
            self::InvalidToken => 'Invalid token',
            self::AgreementIdDoesNotMatchInitialValue => 'AgreementID does not match initial value',
            self::InitiatedByNotConfigured => 'Parameter initiatedBy not configured for this account',
            self::RefundFunctionalityNotEnabled => 'Refund failed - Refund functionality not enabled',
            self::VoidFunctionalityNotEnabled => 'Void functionality not enabled',
        };
    }

    /**
     * The key a code in an acquirer-family group is listed under ("700.511" is listed as "x00.511").
     */
    private static function acquirerFamilyKey(string $code): string
    {
        return in_array(substr($code, 0, 3), self::ACQUIRER_FAMILY_GROUPS, true) ? 'x'.substr($code, 1) : $code;
    }
}
