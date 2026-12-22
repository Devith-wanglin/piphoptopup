<?php

declare(strict_types=1);

namespace App\Enums;

enum TransactionStatus: string
{
    case Verified = 'verified';
    case LatePayment = 'late_payment';
    case DuplicatePayment = 'duplicate_payment';
    case AmountMismatch = 'amount_mismatch';
}
