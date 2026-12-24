<?php

declare(strict_types=1);

namespace App\Services\Games;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Reads the public profile of an account at Roblox itself, without a key or a login:
 * https://create.roblox.com/docs/cloud/reference/domains/users and .../thumbnails
 *
 * Roblox does not publish the age of the player or the type of the account (Roblox Kids, Roblox Select). So this class
 * cannot say whether an account may receive Robux.
 *
 * On 24 December 2026, Roblox allowed 30 profiles per minute and IP address (500 usernames, 120 avatars).
 */
class RobloxProfileService
{
    private const string USERS_URL = 'https://users.roblox.com/v1';

    private const string AVATARS_URL = 'https://thumbnails.roblox.com/v1/users/avatar-headshot';

    private const int CACHE_SECONDS = 300;

    private const int TIMEOUT_SECONDS = 5;

    /**
     * Shorter, because a customer can do without the picture.
     */
    private const int AVATAR_TIMEOUT_SECONDS = 3;

    /**
     * Returns null when no account has this name. Roblox also knows the previous names of an account, so the `username`
     * of the answer can be another one.
     *
     * @return array{user_id: int, username: string, display_name: string, has_verified_badge: bool, is_banned: bool, avatar_url: string|null, created_at: string}|null
     *
     * @throws Throwable when Roblox does not answer
     */
    public function find(string $username): ?array
    {
        $normalizedUsername = Str::lower($username);

        return Cache::remember(
            "roblox_lookup:{$normalizedUsername}",
            self::CACHE_SECONDS,
            fn (): ?array => $this->load($normalizedUsername),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(string $username): ?array
    {
        $accounts = Http::acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            // Without the banned accounts, the customer would read that the account does not exist.
            ->post(self::USERS_URL.'/usernames/users', ['usernames' => [$username], 'excludeBannedUsers' => false])
            ->throw()
            ->json('data');

        if (! is_array($accounts)) {
            throw new RuntimeException('Roblox answered without a list of accounts.');
        }
        if ($accounts === []) {
            return null;
        }

        [$account] = $accounts;
        ['profile' => $profile, 'avatar' => $avatar] = Http::pool(fn (Pool $pool): array => [
            $pool->as('profile')
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get(self::USERS_URL."/users/{$account['id']}"),
            $pool->as('avatar')
                ->acceptJson()
                ->timeout(self::AVATAR_TIMEOUT_SECONDS)
                ->get(self::AVATARS_URL, [
                    'userIds' => $account['id'],
                    'size' => '150x150',
                    'format' => 'Png',
                    'isCircular' => 'true',
                ]),
        ]);

        // A pool returns the exception of a request instead of throwing it.
        if ($profile instanceof Throwable) {
            throw $profile;
        }
        $profile->throw();

        return [
            'user_id' => $account['id'],
            'username' => $account['name'],
            'display_name' => $account['displayName'],
            'has_verified_badge' => $account['hasVerifiedBadge'],
            'is_banned' => $profile['isBanned'],
            'avatar_url' => $this->avatarUrl($avatar),
            'created_at' => $profile['created'],
        ];
    }

    /**
     * Null when there is no picture: Roblox did not answer in time, is still drawing it ("Pending") or hides it
     * ("Blocked").
     */
    private function avatarUrl(Response|Throwable $answer): ?string
    {
        $avatar = $answer instanceof Response && $answer->successful() ? $answer->json('data.0') : null;

        return ($avatar['state'] ?? null) === 'Completed' ? $avatar['imageUrl'] : null;
    }
}
