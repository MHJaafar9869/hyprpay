<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Gateway\Geidea\Enums;

/**
 * The response-code groups on Geidea's "API Response Codes and Messages" page: the three digits in
 * front of the dot of a detailed code ("110" in "110.003").
 *
 * A group says which part of Geidea's processing refused the request; the detailed code in
 * {@see GeideaReasonCode} says why.
 */
enum GeideaResponseGroup: string
{
    case Success = '000';
    case Cancelled = '010';
    case GeneralError = '100';
    case IntegrationError = '110';
    case PaymentValidationFailed = '200';
    case PaymentIntentProcessingFailed = '210';
    case EInvoiceTemplateProcessingFailed = '230';
    case EInvoiceUploadProcessingFailed = '240';
    case CustomerProcessingFailed = '250';
    case BrandingProcessingFailed = '260';
    case StaticPaymentLinkProcessingFailed = '270';
    case ThreeDsAuthenticationFailed = '300';
    case PaymentAuthorizationFailed = '400';
    case PaymentCaptureFailed = '500';
    case PaymentBlockedByGateway = '600';
    case PaymentFailed = '700';
    case SubscriptionsFailed = '710';
    case BnplTransactionFailed = '720';
    case TokenizedPaymentFailed = '750';
    case GleFailed = '760';
    case RefundFailed = '800';
    case VoidFailed = '900';

    /**
     * The group a stored code or a bare group value belongs to, or null when it names none.
     */
    public static function fromReason(?string $reason): ?self
    {
        return preg_match('/^(\d{3})(?:[.-]\d{3})?$/', trim((string) $reason), $parts) === 1 ? self::tryFrom($parts[1]) : null;
    }

    /**
     * Geidea's documented name for the group.
     */
    public function message(): string
    {
        return match ($this) {
            self::Success => 'Success',
            self::Cancelled => 'Cancelled',
            self::GeneralError => 'General error - Payment was not successful',
            self::IntegrationError => 'Integration error',
            self::PaymentValidationFailed => 'Payment validation failed',
            self::PaymentIntentProcessingFailed => 'Payment intent processing failed',
            self::EInvoiceTemplateProcessingFailed => 'EInvoice template processing failed',
            self::EInvoiceUploadProcessingFailed => 'EInvoice upload processing failed',
            self::CustomerProcessingFailed => 'Customer processing failed',
            self::BrandingProcessingFailed => 'Branding processing failed',
            self::StaticPaymentLinkProcessingFailed => 'Static payment link processing failed',
            self::ThreeDsAuthenticationFailed => '3DS authentication failed',
            self::PaymentAuthorizationFailed => 'Payment authorization failed',
            self::PaymentCaptureFailed => 'Payment capture failed',
            self::PaymentBlockedByGateway => 'Payment blocked by gateway',
            self::PaymentFailed => 'Payment failed',
            self::SubscriptionsFailed => 'Subscriptions failed',
            self::BnplTransactionFailed => 'BNPL transaction failed',
            self::TokenizedPaymentFailed => 'Tokenized payment failed',
            self::GleFailed => 'GLE Failed',
            self::RefundFailed => 'Refund failed',
            self::VoidFailed => 'Void Failed',
        };
    }
}
