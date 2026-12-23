<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PinCode;
use Illuminate\Database\Seeder;

/**
 * Invented codes for local development. They cannot be redeemed, so every other environment is left alone.
 */
class PinCodeSeeder extends Seeder
{
    private const array VALUES = [5, 10, 25];

    private const int PINS_PER_VALUE = 20;

    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        foreach (self::VALUES as $value) {
            for ($number = 1; $number <= self::PINS_PER_VALUE; $number++) {
                $code = sprintf('TEST-%04d-%04d', $value, $number);

                PinCode::firstOrCreate(['code_hash' => PinCode::hashOf($code)], ['code' => $code, 'value_usd' => $value]);
            }
        }
    }
}
