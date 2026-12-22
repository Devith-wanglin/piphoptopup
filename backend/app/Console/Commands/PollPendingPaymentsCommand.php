<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\PaymentPollingService;
use Illuminate\Console\Command;

class PollPendingPaymentsCommand extends Command
{
    protected $signature = 'payments:poll-pending';

    protected $description = 'Check pending orders at the payment gateway and confirm those that were paid';

    public function handle(PaymentPollingService $polling): int
    {
        $summary = $polling->pollPending();

        $this->info(sprintf(
            'Checked: %d, confirmed: %d, errors: %d',
            $summary['checked'],
            $summary['confirmed'],
            $summary['errors'],
        ));

        return self::SUCCESS;
    }
}
