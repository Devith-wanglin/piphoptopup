<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class InvalidWebhookSignatureException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('WEBHOOK_INVALID_SIGNATURE', 401, 'Invalid webhook signature');
    }
}
