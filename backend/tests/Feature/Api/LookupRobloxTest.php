<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesRoblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

/**
 * Before a customer buys Robux, Roblox says whose account it is, and Topix says whether it can deliver to it.
 */
class LookupRobloxTest extends TestCase
{
    use FakesRoblox, FakesTopix, RunsDeliveries;

    private const string NAMES = '/usernames/users';

    private const string PROFILE = '/users/156';

    private const string AVATAR = '/avatar-headshot';

    private const string TOPIX = '/checkid';

    private const array ACCOUNT = [
        'valid' => true,
        'user_id' => 156,
        'username' => 'Builder_KH',
        'display_name' => 'Builder',
        'has_verified_badge' => false,
        'avatar_url' => self::ROBLOX_AVATAR_URL,
        'created_at' => '2021-06-15T08:30:00Z',
        'account_age_days' => 2018,
        'account_age_years' => 5,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTopix();
        $this->travelTo('2026-12-24 12:00:00');
    }

    public function test_a_customer_sees_whose_account_it_is(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix();

        $this->look('builder_kh')->assertStatus(200)->assertExactJson(self::ACCOUNT);

        $this->assertSame(['usernames' => ['builder_kh'], 'excludeBannedUsers' => false], $this->requestsTo(self::NAMES)[0]->data());
        $this->assertCount(1, $this->requestsTo(self::PROFILE));
        $this->assertSame(
            'https://thumbnails.roblox.com/v1/users/avatar-headshot?userIds=156&size=150x150&format=Png&isCircular=true',
            $this->requestsTo(self::AVATAR)[0]->url(),
        );
        // Topix gets the username as Roblox writes it, because the order will use it too.
        $this->assertSame(
            ['game' => 'robux_viaid', 'userid' => 'Builder_KH', 'api_key' => 'test-key'],
            $this->requestsTo(self::TOPIX)[0]->data(),
        );
    }

    #[DataProvider('ages')]
    public function test_the_age_of_the_account_counts_full_days_and_years(string $created, int $days, int $years): void
    {
        $this->fakeRoblox(['profile' => self::robloxProfile(['created' => $created])]);
        $this->fakeTopix();

        $this->look()->assertJson(['account_age_days' => $days, 'account_age_years' => $years]);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function ages(): array
    {
        return [
            'new' => ['2026-12-24T11:59:00Z', 0, 0],
            'one day' => ['2026-12-23T12:00:00Z', 1, 0],
            'almost a year' => ['2025-12-24T12:00:01Z', 364, 0],
            'one year' => ['2025-12-24T12:00:00Z', 365, 1],
            'the oldest account' => ['2006-02-27T21:06:40.3Z', 7604, 20],
        ];
    }

    public function test_a_username_may_start_with_an_at_sign(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix();

        foreach (['@Builder_KH', ' @Builder_KH '] as $username) {
            $this->look($username)->assertStatus(200)->assertJsonPath('username', 'Builder_KH');
        }
    }

    #[DataProvider('impossibleUsernames')]
    public function test_an_impossible_username_is_400(mixed $username): void
    {
        $this->look($username)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['username']]]);

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function impossibleUsernames(): array
    {
        return [
            'missing' => [null],
            'only the at sign' => ['@'],
            'two at signs' => ['@@Builder_KH'],
            'too short' => ['ab'],
            'too long' => ['abcdefghijklmnopqrstu'],
            'two underscores' => ['Builder_K_H'],
            'underscore at the start' => ['_Builder'],
            'space' => ['Builder KH'],
            'Khmer letters' => ['សុខា'],
            'address' => ['../users/1'],
            'list' => [['Builder_KH']],
        ];
    }

    public function test_an_unknown_username_is_422(): void
    {
        $this->fakeRoblox(['names' => self::robloxNames([])]);

        $this->look()->assertStatus(422)->assertExactJson(['error' => [
            'code' => 'INVALID_PLAYER',
            'message' => 'Roblox username not found',
        ]]);

        Http::assertSentCount(1);
    }

    public function test_a_banned_account_is_422_and_topix_is_not_asked(): void
    {
        $this->fakeRoblox(['profile' => self::robloxProfile(['isBanned' => true])]);

        foreach (range(1, 2) as $try) {
            $this->look()->assertStatus(422)->assertExactJson(['error' => [
                'code' => 'ACCOUNT_BANNED',
                'message' => 'គណនី Roblox នេះត្រូវបានបិទ (Banned) មិនអាចទិញបានទេ',
            ]]);
        }

        $this->assertCount(1, $this->requestsTo(self::NAMES));
        $this->assertCount(0, $this->requestsTo(self::TOPIX));
    }

    public function test_an_account_that_topix_refuses_is_422(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix([self::TOPIX => Http::response(['code' => '404', 'message' => 'User ID not found'], 404)]);

        $this->look()->assertStatus(422)->assertExactJson(['error' => [
            'code' => 'ACCOUNT_NOT_ELIGIBLE',
            'message' => 'This Roblox account cannot receive Robux',
        ]]);
    }

    #[DataProvider('missingAvatars')]
    public function test_a_customer_can_go_on_without_the_avatar(PromiseInterface|callable $answer): void
    {
        $this->fakeRoblox(['avatar' => $answer]);
        $this->fakeTopix();

        $this->look()->assertStatus(200)->assertExactJson([...self::ACCOUNT, 'avatar_url' => null]);
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function missingAvatars(): array
    {
        return [
            'timeout' => [Factory::failedConnection()],
            'server error' => [Factory::response(['errors' => []], 500)],
            'too many requests' => [Factory::response(['errors' => []], 429)],
            'not drawn yet' => [self::robloxAvatar('Pending', '')],
            'hidden by Roblox' => [self::robloxAvatar('Blocked')],
            'no list' => [Factory::response(['data' => []])],
            'not readable' => [Factory::response('<html>')],
        ];
    }

    /**
     * @param  array<string, PromiseInterface|callable>  $answers
     */
    #[DataProvider('problemsAtRoblox')]
    public function test_a_problem_at_roblox_is_503_and_is_not_remembered(array $answers): void
    {
        $usual = ['names' => self::robloxNames(), 'profile' => self::robloxProfile()];
        $this->fakeRoblox(collect($answers)->map(fn ($answer, $key) => Http::sequence([$answer, $usual[$key]]))->all());
        $this->fakeTopix();

        $this->look()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->look()->assertStatus(200)->assertExactJson(self::ACCOUNT);
    }

    /**
     * @return array<string, array{array<string, PromiseInterface|callable>}>
     */
    public static function problemsAtRoblox(): array
    {
        return [
            'timeout' => [['names' => Factory::failedConnection()]],
            'server error' => [['names' => Factory::response(['errors' => []], 500)]],
            'not readable' => [['names' => Factory::response('<html>')]],
            'timeout of the profile' => [['profile' => Factory::failedConnection()]],
            'too many requests for profiles' => [['profile' => Factory::response(['errors' => []], 429)]],
            'profile without the ban' => [['profile' => Factory::response(['id' => 156, 'created' => '2021-06-15T08:30:00Z'])]],
        ];
    }

    public function test_a_problem_at_topix_is_503_and_the_profile_is_not_asked_for_again(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix([self::TOPIX => Http::sequence([
            Factory::failedConnection(),
            Http::response(['code' => '200', 'username' => 'Builder']),
        ])]);

        $this->look()->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_UNAVAILABLE');
        $this->look()->assertStatus(200);

        $this->assertCount(1, $this->requestsTo(self::PROFILE));
    }

    public function test_a_profile_is_remembered_for_five_minutes_however_the_name_is_typed(): void
    {
        $this->fakeRoblox();
        $this->fakeTopix();

        $this->look('Builder_KH')->assertStatus(200);
        $this->travel(299)->seconds();
        foreach (['Builder_KH', 'builder_kh', '@BUILDER_KH'] as $username) {
            $this->look($username)->assertStatus(200);
        }
        $this->assertCount(1, $this->requestsTo(self::NAMES));
        $this->assertCount(1, $this->requestsTo(self::PROFILE));

        $this->travel(2)->seconds();
        $this->look('Builder_KH')->assertStatus(200);
        $this->assertCount(2, $this->requestsTo(self::PROFILE));
    }

    public function test_the_driver_roblox_shows_real_profiles_without_topix(): void
    {
        config(['services.roblox.lookup_driver' => 'roblox']);
        $this->fakeRoblox();

        $this->look()->assertStatus(200)->assertExactJson(self::ACCOUNT);

        $this->assertCount(0, $this->requestsTo(self::TOPIX));
    }

    public function test_the_mock_knows_every_kind_of_account_without_asking_anybody(): void
    {
        config(['services.roblox.lookup_driver' => 'mock']);

        $this->look()->assertStatus(200)->assertJson(['valid' => true, 'username' => 'Builder_KH', 'account_age_years' => 6]);
        $this->assertSame(array_keys(self::ACCOUNT), array_keys($this->look()->json()));
        $this->look('000Builder')->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PLAYER');
        $this->look('BannedBuilder')->assertStatus(422)->assertJsonPath('error.code', 'ACCOUNT_BANNED');

        Http::assertNothingSent();
    }

    private function look(mixed $username = 'Builder_KH'): TestResponse
    {
        return $this->postJson('/api/roblox/lookup', ['username' => $username]);
    }
}
