<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Jobs\FulfillOrderJob;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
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
        $waits = $this->work('high');
        $this->assertLessThanOrEqual(10, count($waits), 'The delivery does not end.');
        $order->refresh();

        return array_sum($waits);
    }

    /**
     * Runs the worker until the queue is empty, and skips the time between the tries.
     *
     * @return list<int> the seconds before every try
     */
    private function work(string $queue): array
    {
        $waits = [];

        while (($availableAt = DB::table('jobs')->where('queue', $queue)->min('available_at')) !== null) {
            $this->assertLessThan(30, count($waits), "The queue [{$queue}] does not end.");
            $waits[] = $seconds = max(0, $availableAt - now()->timestamp);
            $this->travel($seconds)->seconds();
            $this->workOnce($queue);
        }

        return $waits;
    }

    private function workOnce(string $queue): void
    {
        $this->artisan('queue:work', ['--once' => true, '--queue' => $queue, '--sleep' => 0]);
    }

    /**
     * The order waits for an admin. When the supplier may have it, the alert says so and names the place to look at.
     */
    private function assertManualReview(Order $order, string $reason, ?string $supplier = null, ?string $reference = null): void
    {
        $this->assertSame(OrderStatus::ManualReview, $order->status);
        $this->assertSame($reason, $order->failure_reason);
        $this->assertSame([$supplier, $reference], [$order->fulfillment_supplier, $order->fulfillment_ref]);

        $details = ['order_number' => $order->order_number, 'reason' => $reason];
        $expected = $supplier === null
            ? [AdminAlert::ManualReview, $details]
            : [AdminAlert::DeliveryUnclear, [...$details, 'supplier' => $supplier, 'supplier_ref' => $reference]];
        $alerts = Bus::dispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => [$job->alert, $job->details] === $expected);

        $this->assertCount(1, $alerts, 'The admin did not get the right alert.');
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
