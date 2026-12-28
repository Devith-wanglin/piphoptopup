<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alerts\AlertOutbox;
use Illuminate\Console\Command;

class SweepAlertOutboxCommand extends Command
{
    protected $signature = 'alerts:sweep';

    protected $description = 'Queue every alert delivery to Telegram that is still pending or failed and is due again';

    public function handle(AlertOutbox $outbox): int
    {
        $this->info('Queued: '.$outbox->queueDue());

        return self::SUCCESS;
    }
}
