<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Services\Games\Lookup\MockFreeFireDriver;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class LookupFreeFireTest extends TestCase
{
    use RunsLiveCode;

    private const string URL = '/api/freefire/lookup';

    private const array VALID_RESPONSE = [
        'valid' => true,
        'nickname' => 'FFPlayer7890',
        'uid' => '1234567890',
        'server' => 'freefire',
        'region' => 'KH',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.freefire.lookup_driver' => 'mock']);
    }

    public function test_it_returns_the_player_in_the_contract_shape(): void
    {
        $this->postJson(self::URL, ['uid' => '1234567890'])
            ->assertStatus(200)
            ->assertExactJson(self::VALID_RESPONSE);
    }

    public function test_it_returns_422_for_an_unknown_player(): void
    {
        $this->post(self::URL, ['uid' => '0001234567'])
            ->assertStatus(422)
            ->assertExactJson([
                'error' => ['code' => 'INVALID_PLAYER', 'message' => 'Player UID not found'],
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_returns_400_when_validation_fails(array $payload): void
    {
        $this->post(self::URL, $payload)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['uid']]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing' => [[]],
            'name of the MLBB field' => [['user_id' => '1234567890']],
            'too short' => [['uid' => '12345']],
            'too long' => [['uid' => '1234567890123456']],
            'not digits' => [['uid' => '12345678a']],
            'array' => [['uid' => ['1234567890']]],
        ];
    }

    public function test_it_accepts_the_shortest_and_longest_uid(): void
    {
        $this->postJson(self::URL, ['uid' => '123456'])->assertStatus(200);
        $this->postJson(self::URL, ['uid' => '123456789012345'])->assertStatus(200);
    }

    public function test_it_returns_503_when_the_driver_fails_and_does_not_cache_the_failure(): void
    {
        $this->mock(MockFreeFireDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookup')->twice()->andReturnUsing(
                fn () => throw new RuntimeException('timeout'),
                fn (): array => self::VALID_RESPONSE,
            );
        });

        $this->post(self::URL, ['uid' => '1234567890'])
            ->assertStatus(503)
            ->assertExactJson([
                'error' => [
                    'code' => 'LOOKUP_UNAVAILABLE',
                    'message' => 'Unable to verify player right now. Please try again.',
                ],
            ]);
        $this->post(self::URL, ['uid' => '1234567890'])->assertStatus(200);
    }

    public function test_it_returns_503_when_the_configured_driver_is_not_implemented(): void
    {
        config(['services.freefire.lookup_driver' => 'smileone']);

        $this->postJson(self::URL, ['uid' => '1234567890'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
    }

    public function test_it_refuses_the_mock_driver_in_production_even_with_a_cached_result(): void
    {
        $this->postJson(self::URL, ['uid' => '1234567890'])->assertStatus(200);
        $this->app->detectEnvironment(fn (): string => 'production');
        Log::spy();

        $this->postJson(self::URL, ['uid' => '1234567890'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        Log::shouldHaveReceived('critical')->once()->with('freefire.lookup.mock_driver_in_production');
    }

    public function test_it_caches_each_player_for_five_minutes(): void
    {
        $this->mock(MockFreeFireDriver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookup')->times(3)->andReturn(self::VALID_RESPONSE);
        });

        $this->postJson(self::URL, ['uid' => '1234567890'])->assertStatus(200);
        $this->travel(299)->seconds();
        $this->postJson(self::URL, ['uid' => '1234567890'])->assertStatus(200);
        $this->postJson(self::URL, ['uid' => '1234567891'])->assertStatus(200);
        $this->travel(2)->seconds();
        $this->postJson(self::URL, ['uid' => '1234567890'])->assertStatus(200);
    }
}
