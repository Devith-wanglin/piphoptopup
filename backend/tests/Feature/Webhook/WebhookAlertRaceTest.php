<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\TestCase;

/**
 * Four processes handle a report about the same order at the same time, with the row locks of MySQL. SQLite has none, so
 * this only runs with a copy of phpunit.xml that has DB_CONNECTION=mysql. With RACE_STORE=redis the queue and the cache are
 * in Redis, as in production.
 */
class WebhookAlertRaceTest extends TestCase
{
    use CreatesRobloxOrders, DatabaseMigrations, FakesLimblox, FakesTopix;

    private const int REPORTS = 4;

    private string $store;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }

        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        // The jobs must really arrive in the queue.
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        $this->store = getenv('RACE_STORE') ?: 'database';
        config([
            'queue.default' => $this->store,
            'cache.default' => $this->store,
            'database.redis.options.prefix' => 'race-'.Str::random(12).'-',
        ]);
        // So that it reads the new prefix.
        $this->app->forgetInstance('redis');
        $this->order = $this->createOrder([
            'paid_at' => now(), 'fulfillment_supplier' => 'topix', 'fulfillment_ref' => 'TPX-1', 'fulfillment_request_ref' => 'REF-1',
        ], $this->topixPackage());
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('reports')]
    public function test_nobody_gets_a_200_while_the_queue_is_down_and_one_alert_follows(array $state, string $status, OrderStatus $result): void
    {
        $this->order->update($state);

        $this->assertSame(array_fill(0, self::REPORTS, 500), $this->race(array_fill(0, self::REPORTS, function () use ($status): int {
            config(['queue.default' => 'broken']);

            return $this->report($status);
        })));
        $this->assertSame([0, $result], [$this->alerts(), $this->order->fresh()->status]);

        $this->assertSame(array_fill(0, self::REPORTS, 200), $this->race(array_fill(0, self::REPORTS, fn (): int => $this->report($status))));
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);
    }

    /**
     * The process stops while it queues the alert. Three more reports are waiting at that moment.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('reports')]
    public function test_a_killed_process_leaves_nothing_that_silences_the_alert(array $state, string $status, OrderStatus $result): void
    {
        $this->order->update($state);
        $late = function () use ($status): int {
            usleep(250_000);

            return $this->report($status);
        };

        $answers = $this->race([function () use ($status): int {
            Queue::createPayloadUsing(function (): never {
                usleep(600_000);
                $this->stop();
            });

            return $this->report($status);
        }, $late, $late, $late]);

        $this->assertSame([null, 200, 200, 200], $answers);
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);
    }

    /**
     * The queue has the alert, but nobody has saved that. A second alert is better than none.
     */
    public function test_a_process_that_is_killed_after_the_alert_was_queued_may_repeat_it_once(): void
    {
        $this->order->update(['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed']);

        $answers = $this->race([function (): int {
            Event::listen(JobQueued::class, fn () => $this->stop());

            return $this->report('successful');
        }]);
        $this->assertSame([null], $answers);

        $this->assertSame(array_fill(0, self::REPORTS, 200), $this->race(array_fill(0, self::REPORTS, fn (): int => $this->report('successful'))));
        // A queue in the database undoes the first one together with the transaction.
        $this->assertSame($this->store === 'database' ? 1 : 2, $this->alerts());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, OrderStatus}>
     */
    public static function reports(): array
    {
        return [
            'refused' => [
                ['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null, 'fulfillment_ref' => null],
                'successful', OrderStatus::Completed,
            ],
            'completed by hand' => [['status' => OrderStatus::Completed, 'failure_reason' => 'delivery_unclear'], 'successful', OrderStatus::Completed],
            'failed' => [['status' => OrderStatus::Failed, 'failure_reason' => 'supplier_failed'], 'successful', OrderStatus::Failed],
            'fails now' => [['status' => OrderStatus::Processing], 'error', OrderStatus::Failed],
        ];
    }

    /**
     * The events of Limblox do not find the order by its number, because no event has saved it yet.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('limbloxEvents')]
    public function test_no_limblox_event_gets_a_200_while_the_queue_is_down_and_one_alert_follows(array $state, string $answer, OrderStatus $result): void
    {
        $this->useLimbloxOrder($state, $answer);

        foreach (range(1, 2) as $ignored) {
            $this->assertSame(array_fill(0, self::REPORTS, 500), $this->race(array_fill(0, self::REPORTS, $this->eventWithoutQueue(...))));
            $this->assertSame([0, $result], [$this->alerts(), $this->order->fresh()->status]);
        }

        $this->assertSame(array_fill(0, self::REPORTS, 200), $this->race(array_fill(0, self::REPORTS, $this->event(...))));
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);
    }

    /**
     * The first event saves the number and cannot queue its alert. The others have read the order before that.
     *
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('limbloxEvents')]
    public function test_a_limblox_event_queues_the_alert_that_an_overlapping_event_has_lost(array $state, string $answer, OrderStatus $result): void
    {
        $this->useLimbloxOrder($state, $answer);
        $late = function (): int {
            usleep(150_000);

            return $this->event();
        };

        $this->assertSame([500, 200, 200, 200], $this->race([$this->eventWithoutQueue(...), $late, $late, $late]));
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);

        // Limblox repeats the first event.
        $this->assertSame([200], $this->race([$this->event(...)]));
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('limbloxEvents')]
    public function test_a_killed_limblox_event_leaves_nothing_that_silences_the_alert(array $state, string $answer, OrderStatus $result): void
    {
        $this->useLimbloxOrder($state, $answer);
        $late = function (): int {
            usleep(150_000);

            return $this->event();
        };

        $answers = $this->race([function (): int {
            Queue::createPayloadUsing(function (): never {
                usleep(600_000);
                $this->stop();
            });

            return $this->event();
        }, $late, $late, $late]);

        $this->assertSame([null, 200, 200, 200], $answers);
        $this->assertSame([1, $result], [$this->alerts(), $this->order->fresh()->status]);
    }

    /**
     * Three events have read the order as `processing`. Then the worker gives up in a process of its own while it cannot reach
     * the queue, and only after that the events go on.
     */
    #[DataProvider('resultsOfTheLastTry')]
    public function test_no_event_gets_a_200_when_the_worker_gives_up_meanwhile_and_loses_its_alert(string $answer, string $reason, bool $isQueueBack): void
    {
        $this->useLimbloxOrder(['status' => OrderStatus::Processing, 'failure_reason' => null, 'fulfillment_ref' => self::LIMBLOX_ORDER_ID], $answer, isGivenUp: false);
        [$hasRead, $hasGivenUp] = [tempnam(sys_get_temp_dir(), 'race'), tempnam(sys_get_temp_dir(), 'race')];
        $event = function () use ($hasRead, $hasGivenUp, $isQueueBack): int {
            Event::listen(MessageLogged::class, function (MessageLogged $log) use ($hasRead, $hasGivenUp, $isQueueBack): void {
                if ($log->message === 'limblox.webhook.ask_again') {
                    file_put_contents($hasRead, '1', FILE_APPEND | LOCK_EX);
                    $this->waitFor($hasGivenUp, bytes: 1);
                    config(['queue.default' => $isQueueBack ? $this->store : 'broken']);
                }
            });

            return $this->event();
        };
        $worker = function () use ($hasRead, $hasGivenUp): int {
            $this->waitFor($hasRead, bytes: 3);
            $this->giveUpWithoutQueue();
            $alerts = $this->alerts();
            file_put_contents($hasGivenUp, '1');

            return $alerts;
        };

        $status = $isQueueBack ? 200 : 500;
        $this->assertSame([0, $status, $status, $status], $this->race([$worker, $event, $event, $event]));
        array_map(unlink(...), [$hasRead, $hasGivenUp]);
        $order = $this->order->fresh();
        $this->assertSame([OrderStatus::ManualReview, $reason], [$order->status, $order->failure_reason]);
        $this->assertSame([$isQueueBack ? 1 : 0, $isQueueBack ? 3 : 0], [$this->alerts(), $this->jobs()]);

        $this->assertSame([200, 200, 200], $this->race(array_fill(0, 3, $this->event(...))));
        $this->race(array_fill(0, 3, $this->work(...)));
        $this->assertSame([1, 0], [$this->alerts(), $this->jobs()]);
    }

    /**
     * The events get a 200 while the worker is still trying. Then the worker gives up without the queue, and no event comes
     * any more. The jobs of the events run in processes of their own.
     */
    #[DataProvider('resultsOfTheLastTry')]
    public function test_the_job_of_an_event_queues_the_alert_that_the_worker_loses_later(string $answer, string $reason, bool $isQueueBack): void
    {
        $this->useLimbloxOrder(['status' => OrderStatus::Processing, 'failure_reason' => null, 'fulfillment_ref' => self::LIMBLOX_ORDER_ID], $answer, isGivenUp: false);

        $this->assertSame([200, 200, 200], $this->race(array_fill(0, 3, $this->event(...))));
        $this->assertSame([0], $this->race([function (): int {
            $this->giveUpWithoutQueue();

            return $this->alerts();
        }]));
        $order = $this->order->fresh();
        $this->assertSame([OrderStatus::ManualReview, $reason, 0, 3], [$order->status, $order->failure_reason, $this->alerts(), $this->jobs()]);

        if (! $isQueueBack) {
            // The queue gives out the jobs, but does not take the alert. The lock of the order may drop two of the jobs, but
            // the one that fails goes back into the queue.
            $this->race(array_fill(0, 3, function (): int {
                config(['queue.default' => 'broken']);

                return $this->work();
            }));
            $this->assertSame(0, $this->alerts());
            $this->assertGreaterThanOrEqual(1, $this->jobs());
            // Until the next try.
            sleep(11);
        }

        $this->race(array_fill(0, 3, $this->work(...)));
        $this->race([$this->work(...), $this->work(...)]);
        $this->assertSame(1, $this->alerts());
    }

    /**
     * Three workers. The first one gives up inside of its job and loses its alert. It holds the lock of the order until the two
     * others, which have the jobs of two events, are done.
     */
    #[DataProvider('resultsOfTheLastTry')]
    public function test_other_workers_queue_the_alert_while_the_first_one_holds_the_lock(string $answer, string $reason, bool $isQueueBack): void
    {
        // The worker asks about an accepted order. Without a number, it sends the order again with the same key, and the answer
        // is a conflict, so the order becomes unclear.
        Http::fake([self::LIMBLOX_URL.'/orders/smart*' => $this->limbloxError('IdempotencyConflict', 409)]);
        $this->useLimbloxOrder([
            'status' => OrderStatus::Processing, 'failure_reason' => null,
            'fulfillment_ref' => $reason === 'supplier_failed' ? self::LIMBLOX_ORDER_ID : null,
        ], $answer, isGivenUp: false);
        array_map(fn () => FulfillOrderJob::dispatch($this->order), range(1, 3));
        [$hasGivenUp, $hasWorked] = [tempnam(sys_get_temp_dir(), 'race'), tempnam(sys_get_temp_dir(), 'race')];

        $first = function () use ($hasGivenUp, $hasWorked): int {
            Event::listen(MessageLogged::class, function (MessageLogged $log) use ($hasGivenUp, $hasWorked): void {
                if (str_contains($log->message, '[broken]')) {
                    file_put_contents($hasGivenUp, '1');
                    $this->waitFor($hasWorked, bytes: 2);
                }
            });
            config(['queue.default' => 'broken']);

            return $this->work();
        };
        $other = function () use ($hasGivenUp, $hasWorked, $isQueueBack): int {
            $this->waitFor($hasGivenUp, bytes: 1);
            config(['queue.default' => $isQueueBack ? $this->store : 'broken']);
            $code = $this->work();
            file_put_contents($hasWorked, '1', FILE_APPEND | LOCK_EX);

            return $code;
        };

        $this->assertSame([0, 0, 0], $this->race([$first, $other, $other]));
        array_map(unlink(...), [$hasGivenUp, $hasWorked]);
        $order = $this->order->fresh();
        $this->assertSame([OrderStatus::ManualReview, $reason], [$order->status, $order->failure_reason]);
        $this->assertSame($isQueueBack ? [1, 0] : [0, 2], [$this->alerts(), $this->jobs()]);

        if (! $isQueueBack) {
            // Until the next try.
            sleep(11);
            $this->race([$this->work(...), $this->work(...)]);
            $this->assertSame([1, 0], [$this->alerts(), $this->jobs()]);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function resultsOfTheLastTry(): iterable
    {
        foreach (['failed' => 'supplier_failed', 'payout_uncertain' => 'delivery_unclear'] as $answer => $reason) {
            yield "{$answer}, queue is back" => [$answer, $reason, true];
            yield "{$answer}, queue stays down" => [$answer, $reason, false];
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string, OrderStatus}>
     */
    public static function limbloxEvents(): array
    {
        $refused = ['status' => OrderStatus::ManualReview, 'failure_reason' => 'supplier_failed', 'fulfillment_supplier' => null];

        return [
            'failed, then delivered' => [['status' => OrderStatus::Failed], 'completed', OrderStatus::Failed],
            'failed, still working' => [['status' => OrderStatus::Failed], 'payout_uncertain', OrderStatus::Failed],
            'completed by hand, then delivered' => [['status' => OrderStatus::Completed], 'completed', OrderStatus::Completed],
            'completed by hand, still working' => [['status' => OrderStatus::Completed], 'awaiting_payment', OrderStatus::Completed],
            'refused, then delivered' => [$refused, 'completed', OrderStatus::Completed],
            'refused, still working' => [$refused, 'awaiting_payment', OrderStatus::ManualReview],
            'message of the worker lost' => [['status' => OrderStatus::Processing, 'failure_reason' => null], 'payout_uncertain', OrderStatus::ManualReview],
        ];
    }

    /**
     * @param  array<string, mixed>  $state  an order in `processing` is given up by the worker while the queue is down
     */
    private function useLimbloxOrder(array $state, string $answer, bool $isGivenUp = true): void
    {
        $this->fakeLimblox(['/orders/'.self::LIMBLOX_ORDER_ID => function () use ($answer) {
            // Long enough that all events read the order before the first one saves its number.
            usleep(300_000);

            return Factory::response($this->limbloxOrder($answer, ['externalId' => 'TKH-20250101-0002']));
        }]);
        $this->topixPackage('robux_viaid:100', '0.83');
        $this->order = $this->createRobloxOrder([
            'order_number' => 'TKH-20250101-0002',
            'payment_method' => 'anajakpay',
            'roblox_user_id' => 156,
            'failure_reason' => 'delivery_unclear',
            'fulfillment_supplier' => 'limblox',
            'fulfillment_request_ref' => '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e',
            ...$state,
        ], 'robux_viaid:100');

        if ($isGivenUp && $state['status'] === OrderStatus::Processing) {
            config(['queue.default' => 'broken']);
            app(FulfillmentService::class)->markSupplierFailed($this->order);
            config(['queue.default' => $this->store]);
        }
    }

    private function event(): int
    {
        return $this->sendLimbloxWebhook(['data' => ['order' => ['id' => self::LIMBLOX_ORDER_ID]]])->status();
    }

    private function eventWithoutQueue(): int
    {
        config(['queue.default' => 'broken']);

        return $this->event();
    }

    private function giveUpWithoutQueue(): void
    {
        config(['queue.default' => 'broken']);
        (new FulfillOrderJob($this->order->fresh()))->failed(new DeliveryPendingException('TIMEOUT: Limblox takes too long.'));
        config(['queue.default' => $this->store]);
    }

    /**
     * One job of the events with the real worker.
     */
    private function work(): int
    {
        return Artisan::call('queue:work', ['connection' => $this->store, '--once' => true, '--queue' => 'high', '--sleep' => 0]);
    }

    private function waitFor(string $file, int $bytes): void
    {
        for ($i = 0; $i < 500; $i++) {
            clearstatcache();

            if (filesize($file) >= $bytes) {
                return;
            }
            usleep(10_000);
        }

        throw new \RuntimeException('The other process does not go on.');
    }

    private function report(string $status): int
    {
        return $this->sendTopixWebhook(['order_reference' => 'REF-1', 'order_status' => $status])->status();
    }

    private function alerts(): int
    {
        return Queue::connection($this->store)->size('default');
    }

    private function jobs(): int
    {
        return Queue::connection($this->store)->size('high');
    }

    /**
     * Runs every callback in a process of its own, all from the same moment.
     *
     * @param  list<Closure(): int>  $callbacks
     * @return list<int|null> what they return, or null for a process that was killed
     */
    private function race(array $callbacks): array
    {
        DB::disconnect();
        $startAt = microtime(true) + 0.3;
        $pipes = [];

        foreach ($callbacks as $callback) {
            [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

            if (pcntl_fork() === 0) {
                fclose($read);
                DB::reconnect();
                // Two processes on one connection would read the answers of each other.
                array_map($this->app['redis']->purge(...), ['default', 'cache']);
                time_sleep_until($startAt);
                fwrite($write, (string) $callback());
                // Without the shutdown code of PHPUnit.
                $this->stop();
            }
            fclose($write);
            $pipes[] = $read;
        }

        $answers = array_map(function ($pipe): ?int {
            $answer = stream_get_contents($pipe);

            return $answer === '' ? null : (int) $answer;
        }, $pipes);
        while (pcntl_wait($status) > 0);
        DB::reconnect();

        return $answers;
    }

    private function stop(): never
    {
        posix_kill(getmypid(), SIGKILL);
        exit;
    }
}
