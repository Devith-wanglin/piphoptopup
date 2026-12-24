<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Package;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTopix;
use Tests\TestCase;

class PauseRobuxTest extends TestCase
{
    use FakesTopix, RefreshDatabase;

    private const string URL = '/api/admin/roblox/robux';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->topixPackage('robux_viaid:100');
        Sanctum::actingAs($this->admin = User::where('role', 'admin')->firstOrFail());
    }

    public function test_an_admin_stops_the_sale_of_robux_and_starts_it_again(): void
    {
        Log::spy();
        $this->assertRobux(paused: false);

        $this->patchJson(self::URL, ['robux_paused' => true])
            ->assertStatus(200)
            ->assertExactJson(['data' => ['robux_paused' => true]]);
        $this->assertRobux(paused: true);
        Log::shouldHaveReceived('info')->with('admin.robux.paused', [
            'robux_paused' => true,
            'activated_packages' => 0,
            'admin_id' => $this->admin->id,
        ]);

        $this->patchJson(self::URL, ['robux_paused' => false])->assertExactJson(['data' => ['robux_paused' => false]]);
        $this->assertRobux(paused: false);
    }

    public function test_starting_the_sale_switches_the_packages_on_when_all_of_them_are_off(): void
    {
        Log::spy();
        $this->topixPackage('robux_viaid:500');
        Package::query()->update(['is_active' => false]);
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', false);

        $this->patchJson(self::URL, ['robux_paused' => false])->assertExactJson(['data' => ['robux_paused' => false]]);

        $this->assertRobux(paused: false);
        // Not the gift cards, and not the packages of the other games.
        $this->assertSame(['robux_viaid:100', 'robux_viaid:500'], $this->activeSkus());
        Log::shouldHaveReceived('info')->with('admin.robux.paused', [
            'robux_paused' => false,
            'activated_packages' => 2,
            'admin_id' => $this->admin->id,
        ]);
    }

    public function test_a_package_that_is_off_stays_off_while_another_one_is_on(): void
    {
        $this->topixPackage('robux_viaid:500')->update(['is_active' => false]);
        $before = $this->activeSkus();

        foreach ([true, false] as $isPaused) {
            $this->patchJson(self::URL, ['robux_paused' => $isPaused])->assertStatus(200);
            $this->assertSame($before, $this->activeSkus());
        }

        $this->assertRobux(paused: false);
    }

    public function test_the_sale_can_be_started_before_there_is_a_package(): void
    {
        Package::where('primary_sku', 'robux_viaid:100')->delete();
        $before = $this->activeSkus();

        $this->patchJson(self::URL, ['robux_paused' => false])->assertStatus(200);

        $this->assertSame($before, $this->activeSkus());
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', false);
    }

    public function test_seeding_again_does_not_start_the_sale(): void
    {
        $this->patchJson(self::URL, ['robux_paused' => true])->assertStatus(200);

        $this->seed(DatabaseSeeder::class);

        $this->assertRobux(paused: true);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('unclearBodies')]
    public function test_it_needs_a_clear_answer(array $body): void
    {
        $this->patchJson(self::URL, $body)
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['robux_paused']]]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unclearBodies(): array
    {
        return ['nothing' => [[]], 'null' => [['robux_paused' => null]], 'a word' => [['robux_paused' => 'maybe']]];
    }

    /**
     * @return list<string>
     */
    private function activeSkus(): array
    {
        return Package::where('is_active', true)->orderBy('id')->pluck('primary_sku')->all();
    }

    /**
     * What the admin and the customers see.
     */
    private function assertRobux(bool $paused): void
    {
        $this->getJson('/api/admin/packages?game=roblox')->assertJsonPath('game.robux_paused', $paused);
        $this->getJson('/api/games')->assertJsonPath('games.2.robux_send.in_stock', ! $paused);
    }
}
