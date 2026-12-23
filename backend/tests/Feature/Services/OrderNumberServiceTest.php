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

    public function test_it_counts_up_and_restarts_at_midnight_in_cambodia(): void
    {
        $service = new OrderNumberService;
        $first = Carbon::parse('2025-01-01 23:59:59', 'Asia/Phnom_Penh');
        $second = Carbon::parse('2025-01-02 00:00:00', 'Asia/Phnom_Penh');

        $this->assertSame('TKH-20250101-0001', $service->nextFor($first));
        $this->assertSame('TKH-20250101-0002', $service->nextFor($first));
        $this->assertSame('TKH-20250102-0001', $service->nextFor($second));
        $this->assertSame('TKH-20250101-0003', $service->nextFor($first));
    }

    public function test_the_day_does_not_depend_on_the_time_zone_of_the_moment(): void
    {
        $service = new OrderNumberService;

        $this->assertSame('TKH-20250101-0001', $service->nextFor(Carbon::parse('2025-01-01 16:59:59', 'UTC')));
        $this->assertSame('TKH-20250102-0001', $service->nextFor(Carbon::parse('2025-01-01 17:00:00', 'UTC')));
        $this->assertSame('TKH-20250102-0002', $service->nextFor(Carbon::parse('2025-01-02 00:00:00', 'Asia/Phnom_Penh')));
    }

    /**
     * On the day of this change, the UTC day already has a counter. It must go on, because numbers are unique.
     */
    public function test_it_continues_a_counter_that_was_made_for_a_utc_day(): void
    {
        DB::table('order_sequences')->insert(['date' => '2025-01-02', 'last_number' => 5]);

        $this->assertSame('TKH-20250102-0006', (new OrderNumberService)->nextFor(Carbon::parse('2025-01-01 18:00:00', 'UTC')));
    }

    public function test_it_uses_five_digits_from_ten_thousand(): void
    {
        DB::table('order_sequences')->insert(['date' => '2025-01-01', 'last_number' => 9998]);
        $service = new OrderNumberService;
        $date = Carbon::parse('2025-01-01');

        $this->assertSame('TKH-20250101-9999', $service->nextFor($date));
        $this->assertSame('TKH-20250101-10000', $service->nextFor($date));
    }
}
