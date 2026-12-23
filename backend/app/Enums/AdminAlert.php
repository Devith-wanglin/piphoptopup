<?php

declare(strict_types=1);

namespace App\Enums;

enum AdminAlert: string
{
    case ManualReview = 'manual_review';
    case DeliveryUnclear = 'delivery_unclear';
    case LatePayment = 'late_payment';
    case DuplicatePayment = 'duplicate_payment';
    case AmountMismatch = 'amount_mismatch';
    case InvalidSignature = 'invalid_signature';
    case UnknownOrder = 'unknown_order';
    case PaymentAccessDenied = 'payment_access_denied';
    case LowPinStock = 'low_pin_stock';
    case SupplierAccessDenied = 'supplier_access_denied';

    public function title(): string
    {
        return match ($this) {
            self::ManualReview => 'Order needs manual review',
            self::DeliveryUnclear => 'Order may already be delivered. Look for it in our account at the supplier before you deliver it or pay the money back',
            self::LatePayment => 'Late payment received, order needs manual review',
            self::DuplicatePayment => 'Order was paid more than once, check if the customer needs a refund',
            self::AmountMismatch => 'Paid amount does not match the order, order needs manual review',
            self::InvalidSignature => 'Payment webhook with an invalid signature',
            self::UnknownOrder => 'Payment received for an unknown order',
            self::PaymentAccessDenied => 'Bakong rejects our requests, so no payment is found. Check BAKONG_TOKEN and the server address',
            self::LowPinStock => 'Few Roblox PINs left, please add more',
            self::SupplierAccessDenied => 'A supplier key is missing or rejected, so nothing of this supplier can be sold',
        };
    }
}
