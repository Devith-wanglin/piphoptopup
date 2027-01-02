<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

/**
 * Every service has its own test for its mock driver. These tests check the app from the outside.
 */
class ProductionSafetyTest extends TestCase
{
    use RefreshDatabase, RunsLiveCode;

    #[DataProvider('environments')]
    public function test_debug_mode_is_never_on_in_production(string $environment, bool $showsDetails): void
    {
        Route::get('/api/broken', fn () => throw new RuntimeException('the secret reason'));
        config(['app.debug' => true]);
        $this->app->detectEnvironment(fn (): string => $environment);
        (new AppServiceProvider($this->app))->boot();

        $response = $this->getJson('/api/broken')->assertStatus(500);

        $this->assertSame($showsDetails, config('app.debug'));
        $this->assertSame($showsDetails, str_contains($response->getContent(), 'the secret reason'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function environments(): array
    {
        return ['production' => ['production', false], 'local' => ['local', true]];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('requestsThatUseAMock')]
    public function test_production_answers_503_instead_of_using_a_mock(string $url, array $body, string $code): void
    {
        config([
            'services.mlbb.lookup_driver' => 'mock',
            'services.freefire.lookup_driver' => 'mock',
            'services.roblox.lookup_driver' => 'mock',
            'services.bakong.driver' => 'mock',
        ]);
        $this->seed(DatabaseSeeder::class);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->postJson($url, $body)->assertStatus(503)->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function requestsThatUseAMock(): array
    {
        return [
            'MLBB lookup' => ['/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '1234'], 'LOOKUP_UNAVAILABLE'],
            'Free Fire lookup' => ['/api/freefire/lookup', ['uid' => '1234567890'], 'LOOKUP_UNAVAILABLE'],
            'Roblox lookup' => ['/api/roblox/lookup', ['username' => 'Builder_KH'], 'LOOKUP_UNAVAILABLE'],
            'order' => ['/api/orders', ['game' => 'mlbb', 'package_id' => 1, 'player_id' => '123456789', 'zone_id' => '1234'], 'LOOKUP_UNAVAILABLE'],
        ];
    }
}
