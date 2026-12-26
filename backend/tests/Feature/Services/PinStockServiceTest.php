<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\PinCodeStatus;
use App\Models\Package;
use App\Models\PinCode;
use App\Services\Roblox\PinStockService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRobloxOrders;
use Tests\TestCase;

class PinStockServiceTest extends TestCase
{
    use CreatesRobloxOrders, RefreshDatabase;

    private PinStockService $pins;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        $this->pins = $this->app->make(PinStockService::class);
    }

    public function test_codes_are_encrypted_in_the_database_and_hidden_in_json(): void
    {
        $pin = PinCode::factory()->create(['code' => 'ABCD-1234-5678']);
        $row = (array) DB::table('pin_codes')->sole();

        $this->assertStringNotContainsString('5678', json_encode($row));
        $this->assertSame('ABCD-1234-5678', $pin->fresh()->code);
        $this->assertSame('****5678', $pin->maskedCode());
        $this->assertArrayNotHasKey('code', $pin->toArray());
        $this->assertArrayNotHasKey('code_hash', $pin->toArray());
    }

    public function test_it_reserves_the_oldest_available_pin_of_the_value(): void
    {
        PinCode::factory()->create(['value_usd' => 5]);
        PinCode::factory()->create(['status' => PinCodeStatus::Used]);
        PinCode::factory()->create(['status' => PinCodeStatus::Void]);
        $oldest = PinCode::factory()->create();
        PinCode::factory()->create();

        $reserved = $this->pins->reserve(10);

        $this->assertTrue($reserved->is($oldest));
        $this->assertSame(PinCodeStatus::Reserved, $oldest->fresh()->status);
        $this->assertNull($oldest->fresh()->order_id);
        $this->assertNull($this->pins->reserve(25));
    }

    /**
     * SQLite has no row locks, so this runs one after the other. The parallel run against MySQL is described in
     * PRD-Phase3-Roblox.md.
     */
    public function test_20_buyers_get_20_different_pins_and_the_next_one_gets_none(): void
    {
        PinCode::factory()->count(20)->create();

        $ids = array_map(fn (): int => $this->pins->reserve(10, $this->createRobloxOrder())->id, range(1, 20));

        $this->assertCount(20, array_unique($ids));
        $this->assertNull($this->pins->reserve(10, $this->createRobloxOrder()));
        $this->assertSame(20, PinCode::distinct()->count('order_id'));
    }

    public function test_an_order_keeps_its_pin_when_it_asks_again(): void
    {
        PinCode::factory()->count(2)->create();
        $order = $this->createRobloxOrder();

        $first = $this->pins->reserve(10, $order);
        $second = $this->pins->reserve(10, $order);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, $this->pins->countAvailable(10));
    }

    public function test_an_order_gets_another_pin_after_the_first_one_was_void(): void
    {
        Log::spy();
        PinCode::factory()->count(2)->create();
        $order = $this->createRobloxOrder();
        $first = $this->pins->reserve(10, $order);

        $this->pins->markVoid($first, 'Roblox rejects it');
        $second = $this->pins->reserve(10, $order);

        $this->assertSame(PinCodeStatus::Void, $first->status);
        $this->assertFalse($second->is($first));
        Log::shouldHaveReceived('warning')->once()->with('pin.void', [
            'pin_id' => $first->id,
            'order_id' => $order->id,
            'reason' => 'Roblox rejects it',
        ]);
    }

    public function test_it_marks_a_reserved_pin_as_used_once(): void
    {
        $order = $this->createRobloxOrder();
        PinCode::factory()->create();
        $pin = $this->pins->reserve(10, $order);

        $this->pins->markUsed($pin, $order);
        $this->travel(5)->minutes();
        $this->pins->markUsed($pin, $order);

        $this->assertSame(PinCodeStatus::Used, $pin->status);
        $this->assertSame($order->id, $pin->order_id);
        $this->assertSame('2025-01-01T12:00:00Z', $pin->used_at->toIso8601ZuluString());
    }

    #[DataProvider('pinsThatCannotBeUsed')]
    public function test_it_never_gives_a_pin_to_an_order_that_did_not_reserve_it(PinCodeStatus $status): void
    {
        $owner = $this->createRobloxOrder();
        $pin = PinCode::factory()->create(['status' => $status, 'order_id' => $owner->id]);

        try {
            $this->pins->markUsed($pin, $this->createRobloxOrder());
            $this->fail('The PIN went to another order.');
        } catch (LogicException) {
            $this->assertSame($status, $pin->fresh()->status);
            $this->assertSame($owner->id, $pin->fresh()->order_id);
        }
    }

    /**
     * @return array<string, array{PinCodeStatus}>
     */
    public static function pinsThatCannotBeUsed(): array
    {
        return [
            'reserved for another order' => [PinCodeStatus::Reserved],
            'used by another order' => [PinCodeStatus::Used],
            'void' => [PinCodeStatus::Void],
        ];
    }

    public function test_only_a_reserved_pin_goes_back_to_the_stock(): void
    {
        [$waiting, $done] = [$this->createRobloxOrder(), $this->createRobloxOrder()];
        $reserved = PinCode::factory()->reservedFor($waiting)->create();
        $used = PinCode::factory()->create(['status' => PinCodeStatus::Used, 'order_id' => $done->id]);

        $this->pins->release($waiting);
        $this->pins->release($done);

        $this->assertSame(PinCodeStatus::Available, $reserved->fresh()->status);
        $this->assertNull($reserved->fresh()->order_id);
        $this->assertSame(PinCodeStatus::Used, $used->fresh()->status);
    }

    /**
     * A card in Robux has no value in USD. It is bought for one order, so no other order may get it.
     */
    public function test_a_card_in_robux_never_leaves_its_order(): void
    {
        PinCode::factory()->create(['value_usd' => null]);
        $order = $this->createRobloxOrder();
        $this->assertNull($this->pins->reserve(null, $order));

        $own = PinCode::factory()->reservedFor($order)->create(['value_usd' => null]);
        $this->assertTrue($this->pins->reserve(null, $order)->is($own));

        $this->pins->release($order);
        $this->assertSame([PinCodeStatus::Reserved, $order->id], [$own->fresh()->status, $own->fresh()->order_id]);
    }

    /**
     * The webhook and the polling can both bring the code of an order.
     */
    public function test_a_code_that_arrives_twice_is_saved_once(): void
    {
        $order = $this->createRobloxOrder();

        $first = $this->pins->addBought(null, 'ABCD-1234-5678', $order);
        $second = $this->pins->addBought(null, 'ABCD-1234-5678', $order);

        $this->assertTrue($first->is($second));
        $this->assertDatabaseCount('pin_codes', 1);
    }

    public function test_the_low_stock_alert_lists_values_below_the_threshold(): void
    {
        PinCode::factory()->count(5)->create(['value_usd' => 5]);
        PinCode::factory()->count(4)->create(['value_usd' => 10]);
        PinCode::factory()->create(['value_usd' => 10, 'status' => PinCodeStatus::Used]);

        $this->assertSame([
            ['value_usd' => 10, 'available' => 4],
            ['value_usd' => 25, 'available' => 0],
        ], $this->pins->lowStockAlert());
        $this->assertSame([['value_usd' => 25, 'available' => 0]], $this->pins->lowStockAlert(4));
    }

    public function test_a_value_without_an_active_package_is_not_part_of_the_stock(): void
    {
        Package::where('primary_sku', 'RBX-PIN-25')->update(['is_active' => false]);
        Package::where('primary_sku', 'RBX-PIN-5')->update(['primary_sku' => 'RBX-FIVE']);

        $this->assertSame([['value_usd' => 10, 'available' => 0]], $this->pins->counts());
    }
}
