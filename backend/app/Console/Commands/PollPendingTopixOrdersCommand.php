<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Suppliers\TopixOrderService;
use Illuminate\Console\Command;

class PollPendingTopixOrdersCommand extends Command
{
    protected $signature = 'topix:poll-pending';

    protected $description = 'Ask Topix about orders that are in processing for more than 3 minutes, and complete or fail them';

    public function handle(TopixOrderService $orders): int
    {
        $summary = $orders->pollPending();

        $this->info(sprintf(
            'Checked: %d, settled: %d, errors: %d',
            $summary['checked'],
            $summary['settled'],
            $summary['errors'],
        ));

        return self::SUCCESS;
    }
}
