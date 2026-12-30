<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesOrders;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use CreatesOrders, RefreshDatabase;

    /**
     * Requests with wrong input count too, and they are fast.
     */
    #[DataProvider('limits')]
    public function test_every_endpoint_has_its_own_limit(string $url, int $limit): void
    {
        for ($i = 0; $i < $limit; $i++) {
            $this->postJson($url)->assertStatus(400);
        }

        $this->postJson($url)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'RATE_LIMITED');
        foreach (array_diff(array_column(self::limits(), 0), [$url]) as $other) {
            $this->postJson($other)->assertStatus(400);
        }
        $this->getJson('/api/games')->assertStatus(200);

        $this->travel(61)->seconds();
        $this->postJson($url)->assertStatus(400);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function limits(): array
    {
        return [
            'create order' => ['/api/orders', 10],
            'MLBB lookup' => ['/api/mlbb/lookup', 20],
            'Free Fire lookup' => ['/api/freefire/lookup', 20],
            'Roblox lookup' => ['/api/roblox/lookup', 20],
            'webhook of PayWay' => ['/api/webhooks/payway', 300],
        ];
    }

    public function test_the_status_limit_counts_per_order(): void
    {
        $this->seed(DatabaseSeeder::class);
        [$first, $second] = [$this->createOrder(), $this->createOrder()];

        for ($i = 0; $i < 60; $i++) {
            $this->getJson("/api/orders/t/{$first->public_token}")->assertStatus(200);
        }

        $this->getJson("/api/orders/t/{$first->public_token}")->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson("/api/orders/t/{$second->public_token}")->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->getJson("/api/orders/t/{$first->public_token}")
            ->assertStatus(200);
    }

    public function test_one_address_cannot_try_tokens_without_end(): void
    {
        for ($i = 0; $i < 600; $i++) {
            $this->getJson('/api/orders/t/'.Str::uuid())->assertStatus(404);
        }

        $this->getJson('/api/orders/t/'.Str::uuid())->assertStatus(429);
    }
}
