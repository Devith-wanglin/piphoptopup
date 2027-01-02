<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Exceptions\PaymentUnavailableException;
use App\Models\Order;
use App\Services\Payment\BakongService;
use Illuminate\Support\Carbon;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class BakongServiceTest extends TestCase
{
    use RunsLiveCode;

    public function test_the_mock_driver_returns_a_deterministic_qr(): void
    {
        config(['services.bakong.driver' => 'mock']);
        $expiresAt = Carbon::parse('2025-01-01 12:30:00');
        $order = new Order([
            'order_number' => 'TKH-20250101-0001',
            'amount_khr' => 4000,
            'expires_at' => $expiresAt,
        ]);
        $service = $this->app->make(BakongService::class);

        $payment = $service->generateQr($order);

        $this->assertSame('MOCK-KHQR|TKH-20250101-0001|4000|KHR', $payment['qr_string']);
        $this->assertNull($payment['qr_image_url']);
        $this->assertSame('TKH-20250101-0001', $payment['reference']);
        $this->assertTrue($expiresAt->equalTo($payment['expires_at']));
        $this->assertEquals($payment, $service->generateQr($order));
    }

    public function test_it_is_unavailable_when_the_configured_driver_does_not_exist(): void
    {
        config(['services.bakong.driver' => 'other']);

        $this->expectException(PaymentUnavailableException::class);

        $this->app->make(BakongService::class)->generateQr(new Order(['order_number' => 'TKH-20250101-0001']));
    }
}
