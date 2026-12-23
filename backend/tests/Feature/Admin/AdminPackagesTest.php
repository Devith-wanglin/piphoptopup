<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Game;
use App\Models\Package;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminPackagesTest extends TestCase
{
    use RefreshDatabase;

    private Game $game;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bakong.exchange_rate' => 4000]);
        $this->seed(DatabaseSeeder::class);
        $this->game = Game::where('slug', 'mlbb')->firstOrFail();
        $this->package = Package::where('primary_sku', 'MLBB-DIA-56')->firstOrFail();
        Sanctum::actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_it_lists_all_packages_with_their_cost(): void
    {
        $this->package->update(['is_active' => false]);

        $response = $this->getJson('/api/admin/packages?game=mlbb')
            ->assertStatus(200)
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('game', ['id' => $this->game->id, 'slug' => 'mlbb', 'name' => 'Mobile Legends: Bang Bang']);

        $this->assertSame([
            'id' => $this->package->id,
            'game_id' => $this->game->id,
            'name' => '56 Diamonds',
            'primary_sku' => 'MLBB-DIA-56',
            'backup_sku' => null,
            'delivery_type' => 'api_direct',
            'cost_price' => '0.80',
            'sell_price_usd' => '0.99',
            'sell_price_khr' => 4000,
            'badge_note' => null,
            'is_active' => false,
        ], $response->json('data.2'));
    }

    public function test_the_list_needs_an_existing_game(): void
    {
        $this->getJson('/api/admin/packages')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->getJson('/api/admin/packages?game=nothing')->assertStatus(404)->assertJsonPath('error.code', 'GAME_NOT_FOUND');
    }

    public function test_it_updates_only_the_given_fields(): void
    {
        $this->patchJson("/api/admin/packages/{$this->package->id}", ['sell_price_usd' => '1.29', 'badge_note' => 'New'])
            ->assertStatus(200)
            ->assertExactJson([
                'data' => [
                    'id' => $this->package->id,
                    'game_id' => $this->game->id,
                    'name' => '56 Diamonds',
                    'primary_sku' => 'MLBB-DIA-56',
                    'backup_sku' => null,
                    'delivery_type' => 'api_direct',
                    'cost_price' => '0.80',
                    'sell_price_usd' => '1.29',
                    'sell_price_khr' => 5200,
                    'badge_note' => 'New',
                    'is_active' => true,
                ],
            ]);

        $guestView = $this->getJson('/api/packages?game=mlbb')->assertJsonPath('packages.2.sell_price_usd', '1.29');
        $this->assertStringNotContainsString('cost', $guestView->getContent());
    }

    public function test_it_updates_every_editable_field(): void
    {
        $changes = [
            'name' => '56 Diamonds + 5',
            'primary_sku' => 'MLBB-DIA-61',
            'backup_sku' => 'MLBB-DIA-61-BK',
            'cost_price' => '0.85',
            'sell_price_usd' => '1.05',
            'badge_note' => 'Bonus',
            'is_active' => false,
        ];
        $url = "/api/admin/packages/{$this->package->id}";

        $this->assertSame($changes, array_intersect_key($this->patchJson($url, $changes)->json('data'), $changes));
        $this->getJson('/api/packages?game=mlbb')->assertJsonCount(9, 'packages');

        $this->patchJson($url, ['backup_sku' => null, 'badge_note' => ''])
            ->assertJsonPath('data.backup_sku', null)
            ->assertJsonPath('data.badge_note', null)
            ->assertJsonPath('data.name', '56 Diamonds + 5');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('invalidChanges')]
    public function test_it_rejects_invalid_changes(array $body): void
    {
        $before = $this->package->refresh()->getAttributes();

        $this->patchJson("/api/admin/packages/{$this->package->id}", $body)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => array_keys($body)]]);
        $this->assertSame($before, $this->package->refresh()->getAttributes());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidChanges(): array
    {
        return [
            'free package' => [['sell_price_usd' => '0']],
            'negative cost' => [['cost_price' => '-0.01']],
            'three decimals' => [['sell_price_usd' => '1.299', 'cost_price' => '0.805']],
            'price with a comma' => [['sell_price_usd' => '1,29']],
            'price as a word' => [['sell_price_usd' => 'free']],
            'huge price' => [['sell_price_usd' => '10000']],
            'removed price' => [['sell_price_usd' => null, 'cost_price' => '']],
            'removed name and SKU' => [['name' => '', 'primary_sku' => null]],
            'unclear state' => [['is_active' => 'maybe']],
        ];
    }

    public function test_it_reports_an_unknown_package(): void
    {
        $this->patchJson('/api/admin/packages/999', ['name' => 'New name'])
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'PACKAGE_NOT_FOUND');
    }

    public function test_it_creates_a_package(): void
    {
        $response = $this->postJson('/api/admin/packages', [
            'game_id' => $this->game->id,
            'name' => '514 Diamonds',
            'primary_sku' => 'MLBB-DIA-514',
            'cost_price' => 7,
            'sell_price_usd' => '8.5',
        ])->assertStatus(201);

        $response->assertExactJson([
            'data' => [
                'id' => $response->json('data.id'),
                'game_id' => $this->game->id,
                'name' => '514 Diamonds',
                'primary_sku' => 'MLBB-DIA-514',
                'backup_sku' => null,
                'delivery_type' => 'api_direct',
                'cost_price' => '7.00',
                'sell_price_usd' => '8.50',
                'sell_price_khr' => 34000,
                'badge_note' => null,
                'is_active' => true,
            ],
        ]);
        $this->getJson('/api/packages?game=mlbb')->assertJsonPath('packages.10.name', '514 Diamonds');
    }

    public function test_it_manages_the_packages_of_each_game_separately(): void
    {
        $freeFire = Game::where('slug', 'freefire')->firstOrFail();
        $id = $this->postJson('/api/admin/packages', $this->newPackage([
            'game_id' => $freeFire->id,
            'name' => '50 Diamonds',
            'primary_sku' => 'FF-DIA-50',
        ]))->assertStatus(201)->json('data.id');

        $this->patchJson("/api/admin/packages/{$id}", ['sell_price_usd' => '0.65'])->assertStatus(200);

        $this->getJson('/api/admin/packages?game=freefire')
            ->assertStatus(200)
            ->assertJsonPath('game', ['id' => $freeFire->id, 'slug' => 'freefire', 'name' => 'Garena Free Fire'])
            ->assertJsonCount(14, 'data')
            ->assertJsonPath('data.13.name', '50 Diamonds')
            ->assertJsonPath('data.13.sell_price_usd', '0.65');
        $this->getJson('/api/packages?game=freefire')->assertJsonPath('packages.13.sell_price_usd', '0.65');
        $this->getJson('/api/admin/packages?game=mlbb')->assertJsonCount(10, 'data');
    }

    public function test_it_can_create_an_inactive_package(): void
    {
        $this->postJson('/api/admin/packages', $this->newPackage(['is_active' => false]))
            ->assertStatus(201)
            ->assertJsonPath('data.is_active', false);
        $this->getJson('/api/packages?game=mlbb')->assertJsonCount(10, 'packages');
    }

    public function test_it_validates_a_new_package(): void
    {
        $this->postJson('/api/admin/packages')
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['game_id', 'name', 'primary_sku', 'cost_price', 'sell_price_usd']]]);
        $this->postJson('/api/admin/packages', $this->newPackage(['delivery_type' => 'pin_stock']))
            ->assertStatus(400)
            ->assertJsonStructure(['error' => ['details' => ['delivery_type']]]);
        $this->postJson('/api/admin/packages', $this->newPackage(['game_id' => 999]))
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'GAME_NOT_FOUND');
        $this->assertDatabaseCount('packages', 26);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newPackage(array $overrides): array
    {
        return [
            'game_id' => $this->game->id,
            'name' => '514 Diamonds',
            'primary_sku' => 'MLBB-DIA-514',
            'cost_price' => '7.00',
            'sell_price_usd' => '8.50',
            ...$overrides,
        ];
    }
}
