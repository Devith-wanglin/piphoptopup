<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Supplier\SmileOneService;
use Illuminate\Support\Facades\Log;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class SmileOneServiceTest extends TestCase
{
    use RunsLiveCode;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.supplier.driver' => 'mock']);
    }

    public function test_the_mock_driver_returns_a_deterministic_reference(): void
    {
        $result = $this->app->make(SmileOneService::class)->fulfill($this->order('MLBB-DIA-56'));

        $this->assertSame(['success' => true, 'supplier_ref' => 'MOCK-SMLE-TKH-20250101-0001'], $result);
    }

    public function test_the_mock_driver_fails_for_a_fail_sku(): void
    {
        $this->expectException(SupplierException::class);

        $this->app->make(SmileOneService::class)->fulfill($this->order('MLBB-FAIL-1'));
    }

    public function test_it_refuses_the_mock_driver_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        Log::shouldReceive('critical')->once();
        $this->expectException(PermanentSupplierException::class);

        $this->app->make(SmileOneService::class)->fulfill($this->order('MLBB-DIA-56'));
    }

    public function test_an_unimplemented_driver_is_a_permanent_failure(): void
    {
        config(['services.supplier.driver' => 'moogold']);
        $this->expectException(PermanentSupplierException::class);

        $this->app->make(SmileOneService::class)->fulfill($this->order('MLBB-DIA-56'));
    }

    public function test_robux_can_have_a_supplier_of_its_own(): void
    {
        $service = $this->app->make(SmileOneService::class);
        $robux = $this->package('robux_viaid:100', 'roblox');
        $mlbb = $this->package('mlbb:55', 'mlbb');

        config(['services.supplier.driver' => 'topix', 'services.roblox.supplier_driver' => '']);
        $this->assertSame('topix', $service->supplierNameFor($robux));

        config(['services.roblox.supplier_driver' => 'limblox']);
        $this->assertSame('limblox', $service->supplierNameFor($robux));
        $this->assertSame('topix', $service->supplierNameFor($mlbb));

        config(['services.supplier.driver' => 'mock', 'services.roblox.supplier_driver' => 'topix']);
        $this->assertSame('topix', $service->supplierNameFor($robux));

        // A package without a game, and every other package, use the global setting.
        config(['services.roblox.supplier_driver' => 'limblox']);
        $this->assertSame('mock', $service->supplierNameFor($this->package('MLBB-DIA-56')));
    }

    public function test_fulfill_checks_the_order_against_the_supplier_of_the_roblox_setting(): void
    {
        config(['services.supplier.driver' => 'topix', 'services.roblox.supplier_driver' => 'limblox']);
        $order = new Order(['order_number' => 'TKH-20250101-0001', 'fulfillment_supplier' => 'topix']);
        $order->setRelation('package', $this->package('robux_viaid:100', 'roblox'));

        $this->expectException(PermanentSupplierException::class);
        $this->expectExceptionMessage('this order was already sent to topix');

        $this->app->make(SmileOneService::class)->fulfill($order);
    }

    private function order(string $sku): Order
    {
        $order = new Order(['order_number' => 'TKH-20250101-0001']);

        return $order->setRelation('package', new Package(['primary_sku' => $sku]));
    }

    private function package(string $sku, ?string $game = null): Package
    {
        $package = new Package(['primary_sku' => $sku]);

        return $game === null ? $package : $package->setRelation('game', new Game(['slug' => $game]));
    }
}
