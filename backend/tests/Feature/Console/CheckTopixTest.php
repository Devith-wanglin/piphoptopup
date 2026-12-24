<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Http;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class CheckTopixTest extends TestCase
{
    use FakesTopix, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTopix();
    }

    public function test_it_shows_the_balance_the_fields_and_the_player_without_ordering(): void
    {
        $this->fakeTopix();

        $this->artisan('topix:check', ['--userid' => '123456789', '--serverid' => '1234'])
            ->expectsOutput('Balance: 173.14 USD')
            ->expectsOutput('Fields of mlbb: userid, serverid')
            ->expectsOutput('Notes: Global accounts only')
            ->expectsOutput('Player: ProGamerKH')
            ->assertSuccessful();

        $this->assertSame(
            ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'api_key' => 'test-key'],
            $this->requestsTo('/checkid')[0]->data(),
        );
        $this->assertSame([], $this->requestsTo('/topix_reseller_topup_api'));
    }

    public function test_a_player_is_optional(): void
    {
        $this->fakeTopix();

        $this->artisan('topix:check', ['--game' => 'robux_viaid'])
            ->expectsOutput('Fields of robux_viaid: userid')
            ->expectsOutput('No player was looked up. Add --userid=… and, for mlbb, --serverid=…')
            ->assertSuccessful();

        $this->assertSame([], $this->requestsTo('/checkid'));
    }

    public function test_an_unknown_player_is_a_failure(): void
    {
        $this->fakeTopix(['/checkid' => Http::response(['code' => '404', 'message' => 'User ID not found'], 404)]);

        $this->artisan('topix:check', ['--userid' => '1'])->expectsOutput('Player not found: User ID not found')->assertFailed();
    }

    public function test_a_refused_request_says_what_to_check(): void
    {
        $this->fakeTopix(['/topix_api_balance' => Http::response(['code' => '403', 'message' => 'IP not allowed'], 403)]);

        $this->artisan('topix:check')
            ->expectsOutput('Failed: INVALID_KEY: topix answered with status 403 (403: IP not allowed).')
            ->expectsOutputToContain('https://shop.example.com')
            ->assertFailed();
    }
}
