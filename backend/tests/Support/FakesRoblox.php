<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;

/**
 * The public API of Roblox, with answers in the form that it had on 24 December 2026.
 */
trait FakesRoblox
{
    use RunsLiveCode;

    private const string ROBLOX_AVATAR_URL = 'https://tr.rbxcdn.com/30DAY-AvatarHeadshot-ABC-Png/150/150/AvatarHeadshot/Png/isCircular';

    /**
     * @param  array<string, PromiseInterface|ResponseSequence|callable>  $answers  for `names`, `profile` or `avatar`, instead of the usual ones
     */
    private function fakeRoblox(array $answers = []): void
    {
        $answers = ['names' => self::robloxNames(), 'profile' => self::robloxProfile(), 'avatar' => self::robloxAvatar(), ...$answers];

        Http::fake([
            'https://users.roblox.com/v1/usernames/users' => $answers['names'],
            'https://users.roblox.com/v1/users/156' => $answers['profile'],
            'https://thumbnails.roblox.com/v1/users/avatar-headshot*' => $answers['avatar'],
        ]);
    }

    /**
     * An unknown username has no account.
     *
     * @param  list<array<string, mixed>>|null  $accounts
     */
    private static function robloxNames(?array $accounts = null): PromiseInterface
    {
        return Factory::response(['data' => $accounts ?? [[
            'requestedUsername' => 'builder_kh',
            'hasVerifiedBadge' => false,
            'id' => 156,
            'name' => 'Builder_KH',
            'displayName' => 'Builder',
        ]]]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function robloxProfile(array $changes = []): PromiseInterface
    {
        return Factory::response([
            'created' => '2021-06-15T08:30:00.123Z',
            'isBanned' => false,
            'externalAppDisplayName' => null,
            'hasVerifiedBadge' => false,
            'id' => 156,
            'name' => 'Builder_KH',
            'displayName' => 'Builder',
            ...$changes,
        ]);
    }

    /**
     * The gamepass 777 of the account 156, for sale at the price for 100 Robux.
     *
     * @param  array<string, mixed>  $changes
     */
    private function fakeGamepass(array $changes = [], int $status = 200): void
    {
        Http::fake(['https://apis.roblox.com/game-passes/v1/game-passes/777/product-info' => Factory::response([
            'TargetId' => 777,
            'ProductType' => 'Game Pass',
            'Name' => 'Robux',
            'Creator' => ['Id' => 156, 'Name' => 'Builder_KH', 'CreatorType' => 'User', 'CreatorTargetId' => 156],
            'PriceInRobux' => 143,
            'IsForSale' => true,
            ...$changes,
        ], $status)]);
    }

    private static function robloxAvatar(string $state = 'Completed', string $url = self::ROBLOX_AVATAR_URL): PromiseInterface
    {
        return Factory::response(['data' => [['targetId' => 156, 'state' => $state, 'imageUrl' => $url, 'version' => 'TN3']]]);
    }
}
