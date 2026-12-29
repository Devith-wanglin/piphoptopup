<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a customer can choose. An order with ABA Pay keeps this value in orders.payment_method. An order with a Bakong KHQR
 * keeps the gateway that made its QR there: "bakong" or "anajakpay".
 */
enum PaymentMethod: string
{
    case AbaKhqr = 'aba_khqr';
    case BakongKhqr = 'bakong_khqr';
}
