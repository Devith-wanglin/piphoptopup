<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The value is the column of `orders` with the time when the message was sent. A new result of the delivery makes its
 * column empty again, because the admin only knows the old result.
 */
enum OrderNotification: string
{
    case Payment = 'telegram_notified_at';
    case Delivery = 'telegram_fulfillment_notified_at';
}
