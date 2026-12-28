<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Real processes at the same time, for the row locks of MySQL. Needs MySQL and pcntl.
 */
trait RacesProcesses
{
    /**
     * Runs every callback in a process of its own, all from the same moment.
     *
     * @param  list<Closure(): int>  $callbacks
     * @return list<int|null> what they return, or null for a process that was killed
     */
    private function race(array $callbacks): array
    {
        DB::disconnect();
        $startAt = microtime(true) + 0.3;
        $pipes = [];

        foreach ($callbacks as $callback) {
            [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

            if (pcntl_fork() === 0) {
                fclose($read);
                DB::reconnect();
                // Two processes on one connection would read the answers of each other.
                array_map($this->app['redis']->purge(...), ['default', 'cache']);
                time_sleep_until($startAt);
                fwrite($write, (string) $callback());
                // Without the shutdown code of PHPUnit.
                $this->stop();
            }
            fclose($write);
            $pipes[] = $read;
        }

        $answers = array_map(function ($pipe): ?int {
            $answer = stream_get_contents($pipe);

            return $answer === '' ? null : (int) $answer;
        }, $pipes);
        while (pcntl_wait($status) > 0);
        DB::reconnect();

        return $answers;
    }

    private function stop(): never
    {
        posix_kill(getmypid(), SIGKILL);
        exit;
    }
}
