<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\OrderNotRoutableException;
use App\Exceptions\RoutingDecisionExistsException;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\SupplierRoutingDecision;
use App\Models\User;
use App\Services\Inventory\SupplierRoutingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BuildsRouting;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesTopix;
use Tests\Support\RacesProcesses;
use Tests\TestCase;
use Throwable;

/**
 * Real processes with MySQL 8 and Redis. Two sessions approve the same order at the same moment: only one decision and
 * one supplier submission may exist.
 */
class SupplierRoutingRaceTest extends TestCase
{
    use BuildsRouting, CreatesOrders, DatabaseMigrations, FakesTopix, RacesProcesses;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs MySQL and pcntl.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-29 12:00:00');
        config([
            'inventory.routing.enabled' => true,
            'cache.default' => 'redis',
            'queue.default' => 'redis',
            'database.redis.options.prefix' => 'routing-race-'.Str::random(12).'-',
        ]);
        $this->app->forgetInstance('redis');
        $this->useTopix();
        config(['services.roblox.supplier_driver' => 'limblox']);
    }

    public function test_two_concurrent_approvals_create_one_decision_and_send_one_supplier_order(): void
    {
        Schema::create('routing_send_probe', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $this->routeHttp();
        $package = $this->topixPackage('robux_viaid:100', '1.20');
        $this->verifySupplier($package, 'limblox');
        $topix = $this->verifySupplier($package, 'topix', ['cost_usd' => '0.90']);
        $order = $this->routableOrder($package, ['amount_usd' => '1.20', 'payment_method' => 'anajakpay']);
        $first = $this->routingOwner()->id;
        $second = User::factory()->create(['role' => 'admin', 'name' => 'Owner Two']);
        $second->forceFill([
            'is_owner' => true,
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();
        $input = [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
            'customer_consent_note' => 'Customer agreed: Topix can take up to 7 days.',
        ];
        $orderId = $order->id;

        $approve = function (int $ownerId) use ($orderId, $input): int {
            try {
                app(SupplierRoutingService::class)->decide($orderId, $input, User::findOrFail($ownerId));

                return 200;
            } catch (RoutingDecisionExistsException|OrderNotRoutableException) {
                return 409;
            } catch (Throwable) {
                return 500;
            }
        };

        $answers = $this->race([
            fn (): int => $approve($first),
            fn (): int => $approve($second->id),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame([200, 409], $sorted);
        $this->assertSame(1, DB::table('routing_send_probe')->count());
        $this->assertSame(1, SupplierRoutingDecision::where('order_id', $orderId)->count());
        $this->assertSame(1, SupplierRoutingDecision::where('order_id', $orderId)->whereNotNull('active_order_id')->count());
        $decision = SupplierRoutingDecision::where('order_id', $orderId)->sole();
        $this->assertSame(['submitted', 'accepted', 'topix', $topix->id], [
            $decision->status->value, $decision->outcome_code, $decision->supplier->code, $decision->package_supplier_mapping_id,
        ]);
        $this->assertContains($decision->approved_by, [$first, $second->id]);

        $order->refresh();
        $this->assertSame(['processing', 'topix', 'TPX-1'], [$order->status->value, $order->fulfillment_supplier, $order->fulfillment_ref]);
        $this->assertStringStartsWith('TOPUKH-', (string) $order->fulfillment_request_ref);
        $this->assertSame(0, $order->fulfillmentAttempts()->count());
        $this->assertSame(1, AdminAuditLog::where('action', 'routing.approved')->where('subject_id', $orderId)->count());
        $this->assertSame(1, AdminAuditLog::where('action', 'routing.outcome')->where('subject_id', $orderId)->count());
        $this->assertSame(1, DB::table('routing_send_probe')->where('reference', 'like', 'TOPUKH-%')->count());

        Schema::dropIfExists('routing_send_probe');
    }

    private function routeHttp(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/topix_reseller_topup_api')) {
                DB::table('routing_send_probe')->insert([
                    'reference' => $request['reference'] ?? null,
                    'created_at' => now(),
                ]);

                return Http::response(['status' => 'success', 'order_id' => 'TPX-1', 'message' => 'Order submitted']);
            }
            if (str_contains($url, '/topix_api_balance')) {
                return Http::response(['code' => '200', 'balance' => 173.14, 'currency' => 'USD', 'username' => 'shop']);
            }
            if (str_contains($url, '/topix_game_fields')) {
                return Http::response(['code' => '200', 'info' => ['fields' => ['userid'], 'notes' => 'Global accounts only']]);
            }
            if (str_contains($url, '/topix_api_denominations')) {
                return Http::response(['100' => 0.90, '55' => 0.80]);
            }

            return Http::response([], 404);
        });
    }
}
