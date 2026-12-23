<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

class HealthzTest extends TestCase
{
    public function test_it_answers_200_when_the_database_and_redis_work(): void
    {
        Redis::shouldReceive('connection->ping')->once()->andReturn(true);

        $this->get('/healthz')
            ->assertStatus(200)
            ->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']]);
    }

    public function test_it_answers_503_without_redis_and_keeps_the_reason_in_the_log(): void
    {
        Redis::shouldReceive('connection->ping')->andThrow(new RuntimeException('Connection to redis:6379 refused'));
        Log::spy();

        $response = $this->get('/healthz')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'fail', 'checks' => ['database' => 'ok', 'redis' => 'fail']]);

        $this->assertStringNotContainsString('6379', $response->getContent());
        Log::shouldHaveReceived('critical')->once()->with('health.failed', [
            'check' => 'redis',
            'error' => 'Connection to redis:6379 refused',
        ]);
    }

    public function test_it_answers_503_without_the_database(): void
    {
        Redis::shouldReceive('connection->ping')->once()->andReturn(true);
        DB::shouldReceive('select')->andThrow(new RuntimeException('No connection'));

        $this->get('/healthz')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'fail', 'checks' => ['database' => 'fail', 'redis' => 'ok']]);
    }
}
