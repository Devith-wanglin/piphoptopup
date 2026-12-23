<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Runs FulfillOrderJob with the real database queue and worker, so that the tries, the waiting times and the end of a
 * delivery are the same as on the server. Use Bus::fake() for other jobs: with Queue::fake(), the worker finds no job.
 */
trait RunsDeliveries
{
    /**
     * Runs the worker until the job of the order has ended, and skips the time between the tries.
     *
     * @return int the seconds between the first and the last try
     */
    private function deliver(Order $order): int
    {
        config(['queue.default' => 'database']);
        FulfillOrderJob::dispatch($order);
        $waited = 0;

        for ($try = 1; $availableAt = DB::table('jobs')->where('queue', 'high')->value('available_at'); $try++) {
            $this->assertLessThanOrEqual(10, $try, 'The delivery does not end.');
            $seconds = max(0, $availableAt - now()->timestamp);
            $waited += $seconds;
            $this->travel($seconds)->seconds();
            $this->artisan('queue:work', ['--once' => true, '--queue' => 'high', '--sleep' => 0]);
        }

        $order->refresh();

        return $waited;
    }

    /**
     * @return list<Request> the requests whose address ends like this, in the order in which they were sent
     */
    private function requestsTo(string $path): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with(strtok($request->url(), '?'), $path))
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    /**
     * @return \ArrayObject<int, string> every line that is logged from now on
     */
    private function recordLogs(): \ArrayObject
    {
        $this->showArgumentsInStackTraces();
        $lines = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($lines): void {
            $exception = $log->context['exception'] ?? null;
            $lines[] = $log->message.' '.json_encode($log->context).' '.$exception;
        });

        return $lines;
    }

    /**
     * This is the default of PHP, and our Docker image does not change it. So a secret that is passed to a function can
     * end up in the log and in failed_jobs.
     */
    private function showArgumentsInStackTraces(): void
    {
        foreach (['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '15'] as $name => $value) {
            $before = ini_set($name, $value);
            $this->beforeApplicationDestroyed(fn (): string|false => ini_set($name, $before));
        }
    }
}
