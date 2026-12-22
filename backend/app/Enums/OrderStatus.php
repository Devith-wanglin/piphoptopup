<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case Paid = 'paid';
    case Processing = 'processing';
    case Completed = 'completed';
    case ManualReview = 'manual_review';
    case Failed = 'failed';
}
