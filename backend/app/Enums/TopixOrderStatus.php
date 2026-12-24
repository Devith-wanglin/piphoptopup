<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The values of `order_status` in the webhook and in the answer of /track_order.
 */
enum TopixOrderStatus: string
{
    case Pending = 'pending';
    case Successful = 'successful';
    // Our money is back in the balance at Topix after both of these.
    case Error = 'error';
    case Cancelled = 'cancelled';
}
