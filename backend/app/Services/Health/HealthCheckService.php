<?php

declare(strict_types=1);

namespace App\Services\Health;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Tells a monitor whether the app can work: orders need the database, and the queue and the cache need Redis.
 */
class HealthCheckService
{
    /**
     * The answer is public, so it only says which part fails. The reason is in the log.
     *
     * @return array{status: 'ok'|'fail', checks: array<string, 'ok'|'fail'>}
     */
    public function check(): array
    {
        $checks = [
            'database' => $this->run('database', fn (): array => DB::select('select 1')),
            'redis' => $this->run('redis', fn (): mixed => Redis::connection()->ping()),
        ];

        return ['status' => in_array('fail', $checks, true) ? 'fail' : 'ok', 'checks' => $checks];
    }

    /**
     * @return 'ok'|'fail'
     */
    private function run(string $name, Closure $check): string
    {
        try {
            $check();

            return 'ok';
        } catch (Throwable $e) {
            Log::critical('health.failed', ['check' => $name, 'error' => $e->getMessage()]);

            return 'fail';
        }
    }
}
