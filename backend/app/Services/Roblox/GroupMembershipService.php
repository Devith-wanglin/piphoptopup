<?php

declare(strict_types=1);

namespace App\Services\Roblox;

use App\Enums\RobuxRoute;
use App\Exceptions\AccountNotEligibleException;
use App\Exceptions\DeliveryUnavailableException;
use App\Exceptions\InvalidPlayerException;
use App\Exceptions\LookupUnavailableException;
use App\Exceptions\SupplierException;
use App\Models\Game;
use App\Models\Package;
use App\Services\Games\RobloxService;
use App\Services\Suppliers\LimbloxService;
use App\Support\ServiceMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The route Group Payout: Roblox lets a group send Robux only to somebody who has been a member for 3 to 14 days. A customer
 * must know that before the payment, so nobody pays and then waits for days.
 *
 * Everybody can ask this, so the answer has no price of the supplier and does not say who it is.
 */
class GroupMembershipService
{
    private const int CACHE_SECONDS = 60;

    /**
     * Of the 120 questions per minute that Limblox allows. The others stay for orders and for the stock.
     */
    private const int QUESTIONS_PER_MINUTE = 40;

    /**
     * Each group has its own wait and can sell out, so a customer should join more than one.
     */
    private const int GROUPS_TO_JOIN = 3;

    private const string ROBLOX_URL = 'https://www.roblox.com/';

    public function __construct(
        private readonly RobloxService $roblox,
        private readonly RobuxRouteService $routes,
        private readonly LimbloxService $limblox,
    ) {}

    /**
     * @return array{can_receive: bool, max_robux: int, waiting: list<array{name: string, eligible_at: string}>, to_join: list<array{name: string, url: string, wait_days: int, eligible_at: string}>}
     *
     * @throws InvalidPlayerException
     * @throws AccountNotEligibleException
     * @throws LookupUnavailableException
     * @throws DeliveryUnavailableException while nobody can buy by this route
     */
    public function check(string $username): array
    {
        $game = Game::with(['packages' => fn ($packages) => $packages->where('is_active', true)])->where('slug', Game::ROBLOX)->first();

        if ($game === null || ! in_array(RobuxRoute::Group, $this->routes->onSale($game, $game->packages), true)) {
            throw new DeliveryUnavailableException;
        }

        $userId = $this->roblox->lookupPlayer($username)['user_id'] ?? null;

        if (! is_numeric($userId)) {
            // Limblox knows an account only by its number.
            throw new LookupUnavailableException;
        }

        return ServiceMode::isMock()
            ? $this->invent($username)
            : $this->present($this->ask((string) $userId), $this->highestRate($game->packages));
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws LookupUnavailableException
     */
    private function ask(string $userId): array
    {
        return Cache::remember("roblox.groups.{$userId}", self::CACHE_SECONDS, function () use ($userId): array {
            if (! RateLimiter::attempt('roblox-groups', self::QUESTIONS_PER_MINUTE, fn (): bool => true)) {
                throw new LookupUnavailableException;
            }

            try {
                return $this->limblox->groupsOf($userId);
            } catch (SupplierException $e) {
                report($e);

                throw new LookupUnavailableException($e);
            }
        });
    }

    /**
     * The most that we take for 1,000 Robux. We cannot buy from a group that is more expensive, so a customer must not wait
     * 14 days for it.
     *
     * @param  Collection<int, Package>  $packages
     */
    private function highestRate(Collection $packages): float
    {
        return (float) $packages
            ->filter(fn (Package $package): bool => RobuxRoute::ofSku($package->primary_sku) === RobuxRoute::Group)
            ->max(fn (Package $package): float => (float) $package->sell_price / max(1, RobuxRoute::robuxIn($package->primary_sku) ?? 1) * 1000);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $groups
     * @return array{can_receive: bool, max_robux: int, waiting: list<array{name: string, eligible_at: string}>, to_join: list<array{name: string, url: string, wait_days: int, eligible_at: string}>}
     */
    private function present(array $groups, float $highestRate): array
    {
        $usable = fn (string $list): Collection => collect($groups[$list])
            ->filter(fn (array $group): bool => is_numeric($group['ratePer1kUsd'] ?? null) && $group['ratePer1kUsd'] <= $highestRate);
        $maxRobux = (int) $usable('eligibleGroups')->max('availableRobux');

        return [
            'can_receive' => $maxRobux >= RobuxRoute::Group->minRobux(),
            'max_robux' => $maxRobux,
            'waiting' => $usable('pendingGroups')->map(fn (array $group): array => [
                'name' => (string) $group['groupName'],
                'eligible_at' => CarbonImmutable::parse($group['eligibleAt'])->toIso8601ZuluString(),
            ])->values()->all(),
            'to_join' => $usable('recommendedGroupsToJoin')
                ->filter(fn (array $group): bool => str_starts_with((string) ($group['joinUrl'] ?? ''), self::ROBLOX_URL))
                ->take(self::GROUPS_TO_JOIN)
                ->map(fn (array $group): array => [
                    'name' => (string) $group['groupName'],
                    'url' => $group['joinUrl'],
                    'wait_days' => (int) $group['estimatedWaitDays'],
                    // Not calculated in the browser, because the clock of a phone can be wrong.
                    'eligible_at' => now()->addDays((int) $group['estimatedWaitDays'])->toIso8601ZuluString(),
                ])->values()->all(),
        ];
    }

    /**
     * For mock mode: an account whose name starts with "new" is in no group, and one with "wait" is still waiting.
     *
     * @return array{can_receive: bool, max_robux: int, waiting: list<array{name: string, eligible_at: string}>, to_join: list<array{name: string, url: string, wait_days: int, eligible_at: string}>}
     */
    private function invent(string $username): array
    {
        $isNew = stripos($username, 'new') === 0;
        $isWaiting = stripos($username, 'wait') === 0;

        return [
            'can_receive' => ! $isNew && ! $isWaiting,
            'max_robux' => $isNew || $isWaiting ? 0 : 41_797,
            'waiting' => $isWaiting ? [['name' => 'Mock Studio', 'eligible_at' => now()->addDays(9)->toIso8601ZuluString()]] : [],
            'to_join' => [
                ['name' => 'Mock Garage', 'url' => self::ROBLOX_URL.'communities/1', 'wait_days' => 14, 'eligible_at' => now()->addDays(14)->toIso8601ZuluString()],
                ['name' => 'Mock Threads', 'url' => self::ROBLOX_URL.'communities/2', 'wait_days' => 3, 'eligible_at' => now()->addDays(3)->toIso8601ZuluString()],
            ],
        ];
    }
}
