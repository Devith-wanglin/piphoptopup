<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Payment\BakongService;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesPayWay;
use Tests\Support\RacesProcesses;
use Tests\TestCase;

/**
 * Eight processes hear at the same time from PayWay that one order is paid, with the row locks of MySQL. SQLite has none, so
 * this only runs with phpunit.mysql.xml. With RACE_STORE=redis the queue and the cache are in Redis, as in production.
 */
class PayWayWebhookRaceTest extends TestCase
{
    use CreatesOrders, DatabaseMigrations, FakesPayWay, RacesProcesses;

    private string $store;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }

        $this->seed(DatabaseSeeder::class);
        $this->store = getenv('RACE_STORE') ?: 'database';
        config([
            'queue.default' => $this->store,
            'cache.default' => $this->store,
            'database.redis.options.prefix' => 'race-'.Str::random(12).'-',
            'services.bakong.driver' => 'anajakpay',
            'services.payway.base_url' => self::PAYWAY_SANDBOX,
        ]);
        // So that it reads the new prefix.
        $this->app->forgetInstance('redis');
        $this->order = $this->abaOrder(attributes: ['expires_at' => now()->addMinutes(30)]);
    }

    public function test_webhooks_and_the_polling_at_the_same_moment_pay_an_order_once(): void
    {
        $asked = tempnam(sys_get_temp_dir(), 'race');
        $this->fakePayWay(function () use ($asked) {
            file_put_contents($asked, '1', FILE_APPEND | LOCK_EX);
            // Nobody saves the payment before all of them have the answer, so only the row lock can stop the others.
            $this->waitFor($asked, bytes: 8);

            return $this->payWayPayment('APPROVED');
        });

        $answers = $this->race([
            ...array_fill(0, 5, fn (): int => $this->countFailures(fn () => $this->sendPayWayWebhook()->assertStatus(200))),
            ...array_fill(0, 3, fn (): int => $this->countFailures(fn () => Artisan::call('payments:poll-pending'))),
        ]);

        // Without the row lock, the others would run into the unique key of the transactions.
        $this->assertSame(array_fill(0, 8, 0), $answers);
        $this->assertSame(8, filesize($asked), 'Not every process has asked PayWay.');
        unlink($asked);
        $this->assertPaidOnce();
    }

    /**
     * With the cache that all processes share, as in production: only one of the webhooks asks PayWay.
     */
    public function test_the_limit_of_the_webhook_holds_for_all_processes(): void
    {
        $asked = tempnam(sys_get_temp_dir(), 'race');
        $this->fakePayWay(function () use ($asked) {
            file_put_contents($asked, '1', FILE_APPEND | LOCK_EX);
            usleep(300_000);

            return $this->payWayPayment('APPROVED');
        });

        $answers = $this->race(array_fill(0, 6, fn (): int => $this->sendPayWayWebhook()->status()));

        $this->assertSame(array_fill(0, 6, 200), $answers);
        $this->assertSame(1, filesize($asked));
        unlink($asked);
        $this->assertPaidOnce();
    }

    /**
     * Every process has a cache of its own here. Otherwise the limit of one question in 3 seconds would stop the other webhooks.
     *
     * @return int how many payments were found, but could not be saved
     */
    private function countFailures(Closure $findPayment): int
    {
        Cache::setDefaultDriver('array');
        $failures = 0;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$failures): void {
            $failures += $log->message === 'payments.poll.failed' ? 1 : 0;
        });

        $findPayment();

        return $failures;
    }

    private function assertPaidOnce(): void
    {
        $order = $this->order->fresh();
        $this->assertSame([OrderStatus::Paid, false], [$order->status, $order->payment_mismatch_flag]);
        $this->assertDatabaseCount('transactions', 1);
        // One FulfillOrderJob, and one message about the payment. A second payment would also queue an alert.
        $this->assertSame([1, 1], [Queue::connection($this->store)->size('high'), Queue::connection($this->store)->size('default')]);
        // MySQL finds the sandbox in the JSON of the payment, also when the settings have the real address now.
        config(['services.payway.base_url' => 'https://payway.test']);
        $this->assertTrue(BakongService::isPaidInPayWaySandbox($order));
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

        throw new \RuntimeException('The other processes do not go on.');
    }
}
