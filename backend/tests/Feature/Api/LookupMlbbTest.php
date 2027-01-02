<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Services\Games\Lookup\MockMlbbLookupDriver;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class LookupMlbbTest extends TestCase
{
    use RunsLiveCode;

    private const array VALID_RESPONSE = [
        'valid' => true,
        'ign' => 'Player6789',
        'user_id' => '123456789',
        'zone_id' => '1234',
        'region' => 'KH',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mlbb.lookup_driver' => 'mock']);
    }

    public function test_it_returns_the_player_in_the_contract_shape(): void
    {
        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '1234'])
            ->assertStatus(200)
            ->assertExactJson(self::VALID_RESPONSE);
    }

    #[DataProvider('pastedIds')]
    public function test_it_splits_a_pasted_id_into_user_and_zone(string $pasted): void
    {
        $this->postJson('/api/mlbb/lookup', ['user_id' => $pasted])
            ->assertStatus(200)
            ->assertExactJson(self::VALID_RESPONSE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pastedIds(): array
    {
        return [
            'with space' => ['123456789 (1234)'],
            'without space' => ['123456789(1234)'],
            'extra spaces' => ['  123456789  ( 1234 ) '],
        ];
    }

    #[DataProvider('unknownPlayers')]
    public function test_it_returns_422_for_an_unknown_player(string $userId): void
    {
        $this->post('/api/mlbb/lookup', ['user_id' => $userId, 'zone_id' => '1234'])
            ->assertStatus(422)
            ->assertExactJson([
                'error' => ['code' => 'INVALID_PLAYER', 'message' => 'Player ID or Zone ID not found'],
            ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownPlayers(): array
    {
        return [
            'sentinel' => ['000000000'],
            'sentinel prefix' => ['000123456'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_returns_400_when_validation_fails(array $payload, string $field): void
    {
        $this->post('/api/mlbb/lookup', $payload)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => [$field]]]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing user_id' => [['zone_id' => '1234'], 'user_id'],
            'missing zone_id' => [['user_id' => '123456789'], 'zone_id'],
            'user_id too short' => [['user_id' => '12345', 'zone_id' => '1234'], 'user_id'],
            'user_id too long' => [['user_id' => '1234567890123456', 'zone_id' => '1234'], 'user_id'],
            'user_id not digits' => [['user_id' => '12345678a', 'zone_id' => '1234'], 'user_id'],
            'user_id array' => [['user_id' => ['123456789'], 'zone_id' => '1234'], 'user_id'],
            'zone_id too short' => [['user_id' => '123456789', 'zone_id' => '1'], 'zone_id'],
            'zone_id too long' => [['user_id' => '123456789', 'zone_id' => '123456'], 'zone_id'],
            'pasted zone too long' => [['user_id' => '123456789 (123456)'], 'zone_id'],
        ];
    }

    public function test_it_accepts_the_shortest_and_longest_ids(): void
    {
        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456', 'zone_id' => '12'])->assertStatus(200);
        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789012345', 'zone_id' => '12345'])->assertStatus(200);
    }

    public function test_it_returns_503_when_the_driver_fails_and_does_not_cache_the_failure(): void
    {
        $this->mock(MockMlbbLookupDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookup')->twice()->andReturnUsing(
                fn () => throw new RuntimeException('timeout'),
                fn (): array => self::VALID_RESPONSE,
            );
        });
        $payload = ['user_id' => '123456789', 'zone_id' => '1234'];

        $this->post('/api/mlbb/lookup', $payload)
            ->assertStatus(503)
            ->assertExactJson([
                'error' => [
                    'code' => 'LOOKUP_UNAVAILABLE',
                    'message' => 'Unable to verify player right now. Please try again.',
                ],
            ]);
        $this->post('/api/mlbb/lookup', $payload)->assertStatus(200);
    }

    public function test_it_returns_503_when_the_configured_driver_is_not_implemented(): void
    {
        config(['services.mlbb.lookup_driver' => 'moogold']);

        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '1234'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
    }

    public function test_it_refuses_the_mock_driver_in_production_even_with_a_cached_result(): void
    {
        $payload = ['user_id' => '123456789', 'zone_id' => '1234'];
        $this->postJson('/api/mlbb/lookup', $payload)->assertStatus(200);
        $this->app->detectEnvironment(fn (): string => 'production');
        Log::spy();

        $this->postJson('/api/mlbb/lookup', $payload)
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        Log::shouldHaveReceived('critical')->once();
    }

    public function test_it_caches_each_player_for_five_minutes(): void
    {
        $this->mock(MockMlbbLookupDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookup')->times(3)->andReturn(self::VALID_RESPONSE);
        });
        $payload = ['user_id' => '123456789', 'zone_id' => '1234'];

        $this->postJson('/api/mlbb/lookup', $payload)->assertStatus(200);
        $this->travel(299)->seconds();
        $this->postJson('/api/mlbb/lookup', $payload)->assertStatus(200);
        $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '5678'])->assertStatus(200);
        $this->travel(2)->seconds();
        $this->postJson('/api/mlbb/lookup', $payload)->assertStatus(200);
    }
}
