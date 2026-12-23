<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Support\BusinessDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class OrderNumberService
{
    /**
     * Reserve the next order number at the given moment, such as TKH-20250101-0001.
     * The date is the date in Cambodia, and the counter starts again at midnight there.
     */
    public function nextFor(CarbonInterface $moment): string
    {
        $day = BusinessDay::dateOf($moment);

        // Runs before the transaction on purpose. MySQL keeps a shared lock after an ignored duplicate insert,
        // so two transactions doing this insert and then locking the row would deadlock.
        DB::table('order_sequences')->insertOrIgnore(['date' => $day, 'last_number' => 0]);

        $number = DB::transaction(function () use ($day): int {
            $next = (int) DB::table('order_sequences')->where('date', $day)->lockForUpdate()->value('last_number') + 1;
            DB::table('order_sequences')->where('date', $day)->update(['last_number' => $next]);

            return $next;
        });

        return sprintf('TKH-%s-%04d', str_replace('-', '', $day), $number);
    }
}
