<?php

declare(strict_types=1);

namespace App\Enums;

enum AdminAlert: string
{
    case ManualReview = 'manual_review';
    case DeliveryUnclear = 'delivery_unclear';
    case DeliveryFailed = 'delivery_failed';
    case LatePayment = 'late_payment';
    case DuplicatePayment = 'duplicate_payment';
    case AmountMismatch = 'amount_mismatch';
    case InvalidSignature = 'invalid_signature';
    case UnknownOrder = 'unknown_order';
    case PaymentAccessDenied = 'payment_access_denied';
    case PaymentGatewayDown = 'payment_gateway_down';
    case UnreadablePayment = 'unreadable_payment';
    case LowPinStock = 'low_pin_stock';
    case SupplierAccessDenied = 'supplier_access_denied';
    case LowSupplierBalance = 'low_supplier_balance';

    public function title(): string
    {
        return match ($this) {
            self::ManualReview => 'Order needs manual review',
            self::DeliveryUnclear => 'Order may already be delivered. Look for it in our account at the supplier before you deliver it or pay the money back',
            self::DeliveryFailed => 'The supplier could not deliver a paid order. Pay the money back to the customer',
            self::LatePayment => 'Late payment received, order needs manual review',
            self::DuplicatePayment => 'Order was paid more than once, check if the customer needs a refund',
            self::AmountMismatch => 'Paid amount does not match the order, order needs manual review',
            self::InvalidSignature => 'Payment webhook with an invalid signature',
            self::UnknownOrder => 'Payment received for an unknown order',
            self::PaymentAccessDenied => 'The payment gateway rejects our requests, so no payment is found. Check its keys in .env and the server address',
            self::PaymentGatewayDown => 'The payment gateway does not work. Customers cannot pay, or their payments are found late',
            self::UnreadablePayment => 'We do not understand what the payment gateway says about this order. The customer may have paid, so look for the payment there',
            self::LowPinStock => 'Few Roblox PINs left, please add more',
            self::SupplierAccessDenied => 'A supplier key is missing or rejected, so nothing of this supplier can be sold',
            self::LowSupplierBalance => 'Our balance at a supplier is too low, so customers cannot order. Please add money there',
        };
    }
}
