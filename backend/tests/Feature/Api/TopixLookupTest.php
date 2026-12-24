<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class TopixLookupTest extends TestCase
{
    use FakesTopix, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTopix();
    }

    /**
     * @param  array<string, string>  $input
     * @param  array<string, string>  $question
     * @param  array<string, mixed>  $player
     */
    #[DataProvider('lookups')]
    public function test_a_customer_sees_the_name_of_the_player(string $url, array $input, array $question, array $player): void
    {
        $this->fakeTopix();

        $this->postJson($url, $input)->assertStatus(200)->assertExactJson(['valid' => true, ...$input, ...$player]);
        $this->postJson($url, $input)->assertStatus(200);

        $requests = $this->requestsTo('/checkid');
        $this->assertCount(1, $requests, 'The second answer must come from the cache.');
        $this->assertSame([...$question, 'api_key' => 'test-key'], $requests[0]->data());
    }

    /**
     * @return array<string, array{string, array<string, string>, array<string, string>, array<string, mixed>}>
     */
    public static function lookups(): array
    {
        return [
            'Mobile Legends' => [
                '/api/mlbb/lookup',
                ['user_id' => '123456789', 'zone_id' => '1234'],
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234'],
                ['ign' => 'ProGamerKH', 'region' => null],
            ],
            'Free Fire' => [
                '/api/freefire/lookup',
                ['uid' => '1234567890'],
                ['game' => 'freefire_sg', 'userid' => '1234567890'],
                ['nickname' => 'ProGamerKH', 'server' => 'freefire', 'region' => null],
            ],
        ];
    }

    public function test_an_unknown_player_is_422(): void
    {
        $this->fakeTopix(['/checkid' => Http::response(['code' => '404', 'message' => 'User ID not found'], 404)]);

        foreach (self::lookups() as [$url, $input]) {
            $this->postJson($url, $input)->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PLAYER');
        }
    }

    #[DataProvider('problems')]
    public function test_a_problem_at_topix_is_503_and_is_not_remembered(PromiseInterface|callable $answer): void
    {
        $this->fakeTopix(['/checkid' => Http::sequence([$answer, Http::response(['code' => '200', 'username' => 'ProGamerKH'])])]);

        $this->postJson('/api/freefire/lookup', ['uid' => '1234567890'])
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->postJson('/api/freefire/lookup', ['uid' => '1234567890'])->assertStatus(200);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function problems(): array
    {
        return [
            'timeout' => [Factory::failedConnection()],
            'server error' => [Factory::response(['code' => '502', 'message' => 'Try again'], 502)],
            'wrong key' => [Factory::response(['code' => '401', 'message' => 'Invalid API key'], 401)],
            'player without a name' => [Factory::response(['code' => '200', 'username' => '', 'message' => 'User ID is valid'])],
            'not readable' => [Factory::response('<html>Not found</html>', 404)],
        ];
    }
}
