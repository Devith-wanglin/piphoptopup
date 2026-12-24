<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\PermanentSupplierException;
use App\Models\Order;
use App\Services\Supplier\SupplierClient;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

/**
 * What the tests of the adapters cannot see from the outside.
 */
class SupplierClientTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.nexus.api_key' => 'test-key',
            'services.smileone' => [
                'base_url' => 'https://smile-one.test/br',
                'uid' => '100',
                'email' => 'shop@example.com',
                'api_key' => 'test-key',
            ],
        ]);
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * FulfillOrderJob may run for 60 seconds, so all requests of one try must fit into that time.
     */
    public function test_an_order_gets_more_time_than_a_question_and_no_redirect_is_followed(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen): PromiseInterface {
            $seen[$request->method()] = [$options['connect_timeout'], $options['timeout'], $options['allow_redirects']];

            return Http::response(['id' => 'REF-1']);
        });

        $this->client()->get('nexus', '/products');
        $this->send('nexus', $this->createOrder());

        $this->assertSame(['GET' => [5, 10, false], 'POST' => [5, 25, false]], $seen);
    }

    /**
     * Both workers have read the order before one of them sends it.
     */
    #[DataProvider('claims')]
    public function test_a_second_worker_does_not_send_an_order_twice(string $firstSupplier, string $secondSupplier): void
    {
        $order = $this->createOrder();
        Order::whereKey($order->id)->update(['fulfillment_supplier' => $firstSupplier]);
        $this->assertNull($order->fulfillment_supplier);

        try {
            $this->send($secondSupplier, $order);
            $this->fail('The order was sent.');
        } catch (PermanentSupplierException $e) {
            $this->assertSame("UNKNOWN: this order was already sent to {$firstSupplier}, so it is not sent again.", $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame($firstSupplier, $order->fresh()->fulfillment_supplier);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function claims(): array
    {
        return [
            'no idempotency key' => ['smileone', 'smileone'],
            'another supplier' => ['nexus', 'smileone'],
            'another supplier with idempotency keys' => ['smileone', 'nexus'],
        ];
    }

    public function test_the_claim_is_saved_before_the_request(): void
    {
        $order = $this->createOrder();
        Http::fake(function () use ($order): PromiseInterface {
            $this->assertSame('nexus', $order->fresh()->fulfillment_supplier);

            return Http::response(['id' => 'REF-1']);
        });

        $this->send('nexus', $order);

        $this->assertSame('REF-1', $order->fresh()->fulfillment_ref);
        Http::assertSentCount(1);
    }

    public function test_the_idempotency_key_never_changes_and_belongs_to_one_order(): void
    {
        $token = (string) Str::uuid();
        $order = $this->createOrder(['order_number' => 'TKH-20250101-0001', 'public_token' => $token]);
        $key = $order->idempotencyKey();

        // The Nexus accepts 8 to 100 of these characters.
        $this->assertMatchesRegularExpression('/^TKH-20250101-0001-[0-9a-f]{12}$/', $key);
        $this->assertStringNotContainsString(substr($key, -12), $token);
        $this->assertSame($key, Order::sole()->idempotencyKey());

        // The same number in another database, for example on a test server with the same account at the supplier.
        $order->delete();
        $this->assertNotSame($key, $this->createOrder(['order_number' => 'TKH-20250101-0001'])->idempotencyKey());
    }

    /**
     * @return array<mixed>
     */
    private function send(string $supplier, Order $order): array
    {
        return $this->client()->order($supplier, '/orders', $order, ['quantity' => 1], fn (array $answer): mixed => $answer['id']);
    }

    private function client(): SupplierClient
    {
        return $this->app->make(SupplierClient::class);
    }
}
