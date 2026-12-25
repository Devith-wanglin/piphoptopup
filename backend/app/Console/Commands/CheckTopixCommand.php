<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\SupplierException;
use App\Services\Suppliers\TopixService;
use Illuminate\Console\Command;

/**
 * For a new key, a new server or a new game. Only asks questions, so it never spends money.
 */
class CheckTopixCommand extends Command
{
    protected $signature = 'topix:check
        {--game=mlbb : The code of a game at Topix, such as mlbb, freefire_sg, robux_viaid or roblox (gift cards)}
        {--userid= : A player to look up. For robux_viaid, this is the Roblox username}
        {--serverid= : The zone of the player, only for mlbb}';

    protected $description = 'Show our balance at Topix, what a game needs, and the name of a player, without ordering anything';

    public function handle(TopixService $topix): int
    {
        $game = (string) $this->option('game');

        try {
            $balance = $topix->getBalance();
            $this->info(sprintf('Balance: %s %s', $balance['balance'], $balance['currency'] ?? 'USD'));

            $info = $topix->getGameFields($game)['info'];
            $this->info("Fields of {$game}: ".implode(', ', $info['fields']));
            $this->line('Notes: '.($info['notes'] ?? 'none'));

            return $this->option('userid') === null ? $this->withoutPlayer() : $this->checkPlayer($topix, $game);
        } catch (SupplierException $e) {
            $this->error("Failed: {$e->getMessage()}");
            $this->line(sprintf(
                'Check TOPIX_API_KEY. In the Config tab at Topix, check the domain (%s) and the IP address of this server.',
                config('services.topix.origin'),
            ));

            return self::FAILURE;
        }
    }

    private function withoutPlayer(): int
    {
        $this->line('No player was looked up. Add --userid=… and, for mlbb, --serverid=…');

        return self::SUCCESS;
    }

    /**
     * @throws SupplierException
     */
    private function checkPlayer(TopixService $topix, string $game): int
    {
        $player = $topix->validatePlayer($game, (string) $this->option('userid'), $this->option('serverid'));

        if (! $player['valid']) {
            $this->error("Player not found: {$player['message']}");

            return self::FAILURE;
        }

        $this->info("Player: {$player['username']}");

        return self::SUCCESS;
    }
}
