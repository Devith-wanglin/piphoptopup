<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PinCodeStatus;
use App\Models\Order;
use App\Models\PinCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PinCode>
 */
class PinCodeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('TEST-####-####-####'),
            'code_hash' => fn (array $attributes): string => PinCode::hashOf($attributes['code']),
            'value_usd' => 10,
            'status' => PinCodeStatus::Available,
        ];
    }

    public function reservedFor(Order $order): static
    {
        return $this->state(['status' => PinCodeStatus::Reserved, 'order_id' => $order->id]);
    }
}
