<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\SupplierProduct;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Before a customer pays for Group Payout: can a group send Robux to this account now?
 */
class RobloxGroupsTest extends TestCase
{
    use FakesLimblox, FakesRoblox, FakesTopix, RefreshDatabase, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->useTopix();
        $this->useLimblox();
        $this->fakeRoblox();
        $this->travelTo('2026-12-31 12:00:00');
        SupplierProduct::where('product_code', 'group_payout')->update(['is_paused' => false]);
        // 8.80 USD for 1,000 Robux is the most that we take.
        $this->topixPackage('robux_group:100', '0.88');
        $this->topixPackage('robux_group:1000', '8.50');
    }

    public function test_a_new_customer_reads_which_groups_to_join(): void
    {
        $this->fakeLimblox();

        $answer = $this->ask()->assertStatus(200)->assertExactJson([
            'can_receive' => false,
            'max_robux' => 0,
            'waiting' => [],
            // Not the group that is more expensive than our price: nobody should wait 14 days for it.
            'to_join' => [
                ['name' => '~Style Savvy~', 'url' => 'https://www.roblox.com/communities/34241253', 'wait_days' => 14, 'eligible_at' => '2027-01-14T12:00:00Z'],
                ['name' => '~Otaku Threads~', 'url' => 'https://www.roblox.com/communities/33591484', 'wait_days' => 14, 'eligible_at' => '2027-01-14T12:00:00Z'],
                ['name' => 'Big Group', 'url' => 'https://www.roblox.com/communities/222', 'wait_days' => 14, 'eligible_at' => '2027-01-14T12:00:00Z'],
            ],
        ]);

        // Everybody can read this answer.
        $this->assertStringNotContainsStringIgnoringCase('limblox', $answer->getContent());
        $this->assertSame(['robux' => 100], $this->requestsTo('/recipients/156/eligibility')[0]->data());
    }

    public function test_a_member_reads_how_many_robux_a_group_can_send(): void
    {
        $this->fakeLimblox(['/recipients/*' => Factory::response($this->limbloxGroups([
            'eligibleGroups' => [
                ['groupId' => '1', 'groupName' => 'A', 'availableRobux' => 441, 'ratePer1kUsd' => 6.5],
                ['groupId' => '2', 'groupName' => 'B', 'availableRobux' => 2372, 'ratePer1kUsd' => 6.75],
                // Too expensive for our price, so these Robux do not count.
                ['groupId' => '3', 'groupName' => 'C', 'availableRobux' => 50000, 'ratePer1kUsd' => 9.5],
            ],
            'pendingGroups' => [
                ['groupId' => '4', 'groupName' => 'D', 'availableRobux' => 5000, 'ratePer1kUsd' => 8, 'eligibleAt' => '2027-01-13T21:14:06.384Z'],
            ],
        ]))]);

        $this->ask()->assertStatus(200)
            ->assertJsonPath('can_receive', true)
            ->assertJsonPath('max_robux', 2372)
            ->assertJsonPath('waiting', [['name' => 'D', 'eligible_at' => '2027-01-13T21:14:06Z']]);
    }

    /**
     * The address is a link on our page, so it must lead to Roblox.
     */
    public function test_a_link_to_another_site_is_left_out(): void
    {
        $this->fakeLimblox(['/recipients/*' => Factory::response($this->limbloxGroups(['recommendedGroupsToJoin' => [
            ['groupId' => '1', 'groupName' => 'A', 'ratePer1kUsd' => 8, 'estimatedWaitDays' => 14, 'joinUrl' => 'https://www.roblox.com.evil.example/communities/1'],
            ['groupId' => '2', 'groupName' => 'B', 'ratePer1kUsd' => 8, 'estimatedWaitDays' => 14, 'joinUrl' => 'javascript:alert(1)'],
        ]]))]);

        $this->ask()->assertStatus(200)->assertJsonPath('to_join', []);
    }

    public function test_the_answer_is_kept_for_a_minute(): void
    {
        $this->fakeLimblox();

        $this->ask();
        $this->ask('BUILDER_KH');
        $this->assertCount(1, $this->requestsTo('/recipients/156/eligibility'));

        $this->travel(61)->seconds();
        $this->ask();
        $this->assertCount(2, $this->requestsTo('/recipients/156/eligibility'));
    }

    public function test_it_is_not_asked_when_nobody_can_buy_by_this_route(): void
    {
        $this->fakeLimblox();
        SupplierProduct::where('product_code', 'group_payout')->update(['is_paused' => true]);

        $this->ask()->assertStatus(503)->assertJsonPath('error.code', 'DELIVERY_UNAVAILABLE');

        $this->assertSame([], $this->requestsTo('/eligibility'));
    }

    public function test_a_problem_is_never_the_answer_that_nobody_can_send(): void
    {
        Exceptions::fake();
        $this->fakeLimblox(['/recipients/*' => Factory::response(['robloxUserId' => '156'])]);

        $this->ask()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->ask('x')->assertStatus(400);
    }

    /**
     * Limblox counts these questions together with those about paid orders.
     */
    public function test_all_customers_together_ask_at_most_40_times_per_minute(): void
    {
        $this->fakeLimblox();
        foreach (range(1, 40) as $ignored) {
            RateLimiter::hit('roblox-groups');
        }

        $this->ask()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');

        $this->assertSame([], $this->requestsTo('/eligibility'));
    }

    public function test_mock_mode_asks_nobody(): void
    {
        config(['services.mode' => 'mock', 'services.roblox.lookup_driver' => 'mock', 'services.roblox.supplier_driver' => '', 'services.supplier.driver' => 'mock']);

        $this->ask('Builder_KH')->assertJsonPath('can_receive', true);
        $this->ask('newplayer')->assertJsonPath('can_receive', false)->assertJsonPath('waiting', [])->assertJsonCount(2, 'to_join');
        $this->ask('waiting1')->assertJsonPath('can_receive', false)->assertJsonCount(1, 'waiting');
        $this->assertSame([], $this->requestsTo('/eligibility'));
    }

    private function ask(string $username = 'builder_kh'): TestResponse
    {
        return $this->postJson('/api/roblox/groups', ['username' => $username]);
    }
}
