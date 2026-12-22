<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Services\Orders\OrderNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderNumberServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_up_and_restarts_each_day(): void
    {
        $service = new OrderNumberService;
        $first = Carbon::parse('2025-01-01 23:59:59');
        $second = Carbon::parse('2025-01-02 00:00:00');

        $this->assertSame('TKH-20250101-0001', $service->nextForDate($first));
        $this->assertSame('TKH-20250101-0002', $service->nextForDate($first));
        $this->assertSame('TKH-20250102-0001', $service->nextForDate($second));
        $this->assertSame('TKH-20250101-0003', $service->nextForDate($first));
    }

    public function test_it_uses_five_digits_from_ten_thousand(): void
    {
        DB::table('order_sequences')->insert(['date' => '2025-01-01', 'last_number' => 9998]);
        $service = new OrderNumberService;
        $date = Carbon::parse('2025-01-01');

        $this->assertSame('TKH-20250101-9999', $service->nextForDate($date));
        $this->assertSame('TKH-20250101-10000', $service->nextForDate($date));
    }
}
