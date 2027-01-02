<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Models\Package;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RunsDeliveries;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class MlbbLookupDriversTest extends TestCase
{
    use RefreshDatabase, RunsDeliveries, RunsLiveCode;

    private const string URL = 'https://smile-one.test/br/smilecoin/api/getrole';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mlbb.lookup_driver' => 'smileone',
            'services.smileone' => [
                'base_url' => 'https://smile-one.test/br',
                'uid' => '100',
                'email' => 'shop@example.com',
                'api_key' => 'test-key',
            ],
            'services.supplier.driver' => 'mock',
            'services.bakong.driver' => 'mock',
        ]);
        Http::preventStrayRequests();
        Bus::fake([NotifyAdminJob::class]);
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2025-01-01 12:00:00');
        Package::where('primary_sku', 'MLBB-DIA-56')->update(['primary_sku' => '13']);
    }

    public function test_smile_one_finds_the_name_of_a_player(): void
    {
        $logs = $this->recordLogs();
        Http::fake([self::URL => Http::response(['status' => 200, 'message' => 'success', 'username' => ' ProGamerKH '])]);

        $this->lookup()->assertStatus(200)->assertExactJson([
            'valid' => true,
            'ign' => 'ProGamerKH',
            'user_id' => '123456789',
            'zone_id' => '1234',
            'region' => null,
        ]);
        $this->lookup()->assertStatus(200);

        Http::assertSentCount(1);
        [$request] = $this->requestsTo('/getrole');
        $this->assertSame('POST', $request->method());
        $this->assertTrue($request->isForm());
        // The signature was calculated without the code of this app.
        $this->assertEquals([
            'email' => 'shop@example.com',
            'product' => 'mobilelegends',
            'productid' => '13',
            'time' => '1735732800',
            'uid' => '100',
            'userid' => '123456789',
            'zoneid' => '1234',
            'sign' => '61562bb3c2c66f1d2b191ccc102d001a',
        ], $request->data());

        $this->assertStringContainsString('mlbb.lookup', implode("\n", (array) $logs));
        $this->assertNoSecretsIn(implode("\n", (array) $logs));
    }

    public function test_an_order_gets_the_name_from_smile_one(): void
    {
        Http::fake([self::URL => Http::response(['status' => 200, 'username' => 'ProGamerKH'])]);

        $this->postJson('/api/orders', [
            'game' => 'mlbb',
            'package_id' => Package::where('primary_sku', '13')->firstOrFail()->id,
            'player_id' => '123456789',
            'zone_id' => '1234',
        ])->assertStatus(201);

        $this->assertSame('ProGamerKH', Order::sole()->player_name);
    }

    public function test_a_refused_player_is_not_found_and_the_reason_is_logged(): void
    {
        $logs = $this->recordLogs();
        Http::fake([self::URL => Http::response(['status' => 201, 'message' => 'USER ID does not exist'])]);

        $this->lookup()->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PLAYER');

        $this->assertStringContainsString(
            'smileone.lookup.refused {"answer":"201: USER ID does not exist"}',
            implode("\n", (array) $logs),
        );
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_is_503_and_not_an_unknown_player(PromiseInterface|callable $answer, string $error): void
    {
        $logs = $this->recordLogs();
        Http::fake([self::URL => $answer]);

        $this->lookup()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        Http::assertSentCount(1);
        $this->assertStringContainsString($error, $logs[0]);
        $this->assertNoSecretsIn(implode("\n", (array) $logs));
    }

    /**
     * @return array<string, array{PromiseInterface|callable, string}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out'), 'TIMEOUT: smileone did not answer.'],
            'server error' => [Factory::response('', 502), 'UNKNOWN: smileone answered with status 502 (not readable).'],
            'not readable' => [Factory::response('<html>Login</html>'), 'UNKNOWN: smileone answered with status 200 (not readable).'],
            'no status' => [Factory::response(['message' => 'Hello']), 'UNKNOWN: Smile.one answered without a status.'],
            'no name' => [
                Factory::response(['status' => 200, 'nickname' => 'ProGamerKH']),
                'UNKNOWN: Smile.one found the player, but sent no "username". Fields: status, nickname',
            ],
        ];
    }

    public function test_an_invalid_key_is_503_and_alerts_the_admin(): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Sorry'], 401)]);

        $this->lookup()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        Bus::assertDispatched(NotifyAdminJob::class, fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied
            && $job->details === ['supplier' => 'smileone', 'problem' => 'smileone answered with status 401 (Sorry)']);
    }

    /**
     * Another supplier can deliver the packages. Then `backup_sku` can hold a product id for the lookup. The id of a
     * package that is switched off is not used, because Smile.one may not sell that product any more.
     */
    public function test_the_product_id_can_come_from_the_backup_sku(): void
    {
        Package::where('primary_sku', '13')->update(['is_active' => false]);
        Exceptions::fake();
        Http::fake([self::URL => Http::response(['status' => 200, 'username' => 'ProGamerKH'])]);

        $this->lookup()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->assertStringContainsString('no active package has a product id of Smile.one', Exceptions::reported()[0]->getMessage());
        Http::assertNothingSent();

        Package::where('primary_sku', 'MLBB-DIA-11')->update(['backup_sku' => '212']);

        $this->lookup()->assertStatus(200);
        $this->assertSame('212', $this->requestsTo('/getrole')[0]['productid']);
    }

    public function test_the_nexus_has_no_lookup(): void
    {
        config(['services.mlbb.lookup_driver' => 'nexus', 'services.nexus.api_key' => 'test-key']);
        Exceptions::fake();

        $this->lookup()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        $this->assertStringContainsString('The Nexus has no player lookup', Exceptions::reported()[0]->getMessage());
        Http::assertNothingSent();
    }

    private function lookup(): TestResponse
    {
        return $this->postJson('/api/mlbb/lookup', ['user_id' => '123456789', 'zone_id' => '1234']);
    }

    private function assertNoSecretsIn(string $logs): void
    {
        $this->assertStringNotContainsString('test-key', $logs);
        // The start of the signature, because stack traces cut long arguments.
        $this->assertStringNotContainsString('61562bb3c2', $logs);
    }
}
