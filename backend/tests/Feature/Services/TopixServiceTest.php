<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\AdminAlert;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Services\Suppliers\TopixService;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class TopixServiceTest extends TestCase
{
    use FakesTopix, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTopix();
    }

    /**
     * @param  Closure(TopixService): array<mixed>  $call
     * @param  array<string, string>  $body
     * @param  array<mixed>  $answer
     * @param  array<mixed>|null  $result  null when the answer is returned as it is
     */
    #[DataProvider('requests')]
    public function test_every_request_has_the_origin_the_key_and_the_documented_fields(
        Closure $call,
        string $path,
        array $body,
        array $answer,
        ?array $result = null,
    ): void {
        Http::fake([self::TOPIX_URL.$path => Http::response($answer)]);

        $this->assertSame($result ?? $answer, $call($this->topix()));

        [$request] = $this->requestsTo($path);
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::TOPIX_URL.$path, $request->url());
        $this->assertSame(['application/json'], $request->header('Content-Type'));
        $this->assertSame(['https://shop.example.com'], $request->header('Origin'));
        $this->assertSame([...$body, 'api_key' => 'test-key'], json_decode($request->body(), true));
        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function requests(): array
    {
        $accepted = ['order_id' => 'TPX-1', 'reference' => 'TOPUKH-1-a', 'order_status' => 'pending', 'is_duplicate' => false];
        $player = ['code' => '200', 'username' => ' ProGamerKH ', 'message' => 'User ID is valid'];
        $found = ['valid' => true, 'username' => 'ProGamerKH', 'message' => 'User ID is valid'];

        return [
            'balance' => [
                fn (TopixService $topix): array => $topix->getBalance(),
                '/topix_api_balance',
                [],
                ['code' => '200', 'balance' => 173.14, 'currency' => 'USD', 'username' => 'shop'],
            ],
            'games' => [
                fn (TopixService $topix): array => $topix->getGames(),
                '/topix_games_data',
                [],
                ['code' => '200', 'info' => ['mlbb' => 'Mobile Legends|https://example.com/mlbb.png']],
            ],
            'fields' => [
                fn (TopixService $topix): array => $topix->getGameFields('mlbb'),
                '/topix_game_fields',
                ['game' => 'mlbb'],
                ['code' => '200', 'info' => ['fields' => ['userid', 'serverid'], 'notes' => 'Global accounts only']],
            ],
            'servers' => [
                fn (TopixService $topix): array => $topix->getServersList('mlbb'),
                '/topix_servers_list',
                ['game' => 'mlbb'],
                ['code' => '200', 'servers' => []],
            ],
            'denominations' => [
                fn (TopixService $topix): array => $topix->getDenominations('mlbb'),
                '/topix_api_denominations',
                ['game' => 'mlbb'],
                ['86' => 1.11, 'Weekly Elite Pack' => 0.71],
            ],
            'player with a server' => [
                fn (TopixService $topix): array => $topix->validatePlayer('mlbb', '123456789', '1234'),
                '/checkid',
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234'],
                $player,
                $found,
            ],
            'player without a server' => [
                fn (TopixService $topix): array => $topix->validatePlayer('freefire_sg', '1234567890'),
                '/checkid',
                ['game' => 'freefire_sg', 'userid' => '1234567890'],
                $player,
                $found,
            ],
            'top-up with a server' => [
                fn (TopixService $topix): array => $topix->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a'),
                '/topix_reseller_topup_api',
                ['game' => 'mlbb', 'userid' => '123456789', 'serverid' => '1234', 'denom' => '86', 'reference' => 'TOPUKH-1-a'],
                ['status' => 'success', 'order_id' => 'TPX-1', 'message' => 'Order submitted', 'reference' => 'TOPUKH-1-a'],
                $accepted,
            ],
            'top-up without a server' => [
                fn (TopixService $topix): array => $topix->submitTopup('robux_viaid', 'Builder_KH', null, '100', 'TOPUKH-1-a'),
                '/topix_reseller_topup_api',
                ['game' => 'robux_viaid', 'userid' => 'Builder_KH', 'denom' => '100', 'reference' => 'TOPUKH-1-a'],
                ['status' => 'success', 'order_id' => 'TPX-1', 'message' => 'Order submitted', 'reference' => 'TOPUKH-1-a'],
                $accepted,
            ],
            'status of an order' => [
                fn (TopixService $topix): array => $topix->trackOrder('TPX-1'),
                '/track_order',
                ['order_id' => 'TPX-1'],
                ['order_status' => 'successful', 'order_id' => 'TPX-1', 'reference' => 'TOPUKH-1-a', 'message' => 'Delivered'],
            ],
        ];
    }

    public function test_an_unknown_player_is_an_answer_and_not_a_problem(): void
    {
        $this->fakeTopix(['/checkid' => Http::response(['code' => '404', 'message' => 'User ID not found'], 404)]);

        $this->assertSame(
            ['valid' => false, 'username' => null, 'message' => 'User ID not found'],
            $this->topix()->validatePlayer('mlbb', '000', '1'),
        );
    }

    /**
     * @param  Closure(TopixService): array<mixed>  $call
     */
    #[DataProvider('incompleteAnswers')]
    public function test_an_answer_without_the_important_part_is_a_problem(Closure $call, string $field): void
    {
        Http::fake([self::TOPIX_URL.'/*' => Http::response(['code' => '200', 'voucher' => 'SECRET-CODE'])]);

        try {
            $call($this->topix());
            $this->fail('The answer was accepted.');
        } catch (SupplierException $e) {
            $this->assertSame("UNKNOWN: topix answered without \"{$field}\". Fields: code, voucher", $e->getMessage());
        }
    }

    /**
     * @return array<string, array{Closure, string}>
     */
    public static function incompleteAnswers(): array
    {
        return [
            'balance' => [fn (TopixService $topix): array => $topix->getBalance(), 'balance'],
            'fields' => [fn (TopixService $topix): array => $topix->getGameFields('mlbb'), 'info.fields'],
            'player without a name' => [fn (TopixService $topix): array => $topix->validatePlayer('mlbb', '1', '1'), 'username'],
            'status of an order' => [fn (TopixService $topix): array => $topix->trackOrder('TPX-1'), 'order_status'],
        ];
    }

    #[DataProvider('statusesOfADuplicate')]
    public function test_a_duplicate_reference_returns_the_order_that_topix_already_has(PromiseInterface|callable $tracking, string $status): void
    {
        $this->fakeTopix(['/topix_reseller_topup_api' => $this->duplicate(), '/track_order' => $tracking]);

        $this->assertSame(
            ['order_id' => 'TPX-1', 'reference' => 'TOPUKH-1-a', 'order_status' => $status, 'is_duplicate' => true],
            $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a'),
        );

        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertSame('TPX-1', $this->requestsTo('/track_order')[0]['order_id']);
    }

    /**
     * @return array<string, array{PromiseInterface|callable, string}>
     */
    public static function statusesOfADuplicate(): array
    {
        return [
            'delivered' => [Factory::response(['order_status' => 'successful', 'reference' => 'TOPUKH-1-a']), 'successful'],
            'failed' => [Factory::response(['order_status' => 'error', 'reference' => 'TOPUKH-1-a']), 'error'],
        ];
    }

    /**
     * The order may belong to somebody else, or nobody could check it. That is never a refusal either.
     */
    #[DataProvider('unconfirmedDuplicates')]
    public function test_a_duplicate_that_is_not_confirmed_as_ours_is_unclear(PromiseInterface|callable $tracking): void
    {
        $this->fakeTopix(['/topix_reseller_topup_api' => $this->duplicate(), '/track_order' => $tracking]);

        try {
            $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a');
            $this->fail('The order was accepted.');
        } catch (SupplierException $e) {
            $this->assertNotInstanceOf(PermanentSupplierException::class, $e);
            // The admin can look for both at Topix.
            $this->assertStringContainsString('TPX-1 for TOPUKH-1-a', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unconfirmedDuplicates(): array
    {
        return [
            'another reference' => [Factory::response(['order_status' => 'successful', 'reference' => 'TOPUKH-2-b'])],
            'no reference' => [Factory::response(['order_status' => 'successful'])],
            'no answer' => [Factory::failedConnection()],
            'too many requests' => [Factory::response(['code' => '429', 'message' => 'Slow down'], 429)],
            'not found' => [Factory::response(['code' => '404', 'message' => 'Order not found'], 404)],
            'wrong key' => [Factory::response(['code' => '401', 'message' => 'Invalid API key'], 401)],
        ];
    }

    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_to_an_order_is_not_a_refusal(PromiseInterface|callable $answer): void
    {
        $this->fakeTopix(['/topix_reseller_topup_api' => $answer]);

        try {
            $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a');
            $this->fail('The order was accepted.');
        } catch (SupplierException $e) {
            $this->assertNotInstanceOf(PermanentSupplierException::class, $e);
        }
    }

    /**
     * @return array<string, array{PromiseInterface|callable}>
     */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [Factory::failedConnection('cURL error 28: Operation timed out')],
            'temporary problem' => [Factory::response(['code' => '502', 'message' => 'Try again'], 502)],
            'too many requests' => [Factory::response(['code' => '429', 'message' => 'Slow down'], 429)],
            'not readable' => [Factory::response('<html>Bad gateway</html>')],
            'success without an order' => [Factory::response(['status' => 'success', 'message' => 'Order submitted'])],
            'status 408' => [Factory::response(['message' => 'Request timeout'], 408)],
            'status 413' => [Factory::response('', 413)],
            'status 425' => [Factory::response(['message' => 'Too early'], 425)],
            'status 499' => [Factory::response('', 499)],
            'a refusal of a proxy' => [Factory::response('<html>Not found</html>', 404)],
            'duplicate without an order' => [Factory::response(['code' => '409', 'message' => 'Duplicate reference'], 409)],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_order_is_final(int $status, string $message, string $error): void
    {
        $this->fakeTopix(['/topix_reseller_topup_api' => Http::response(
            ['status' => 'error', 'code' => (string) $status, 'message' => $message],
            $status,
        )]);

        $this->expectExceptionObject(new PermanentSupplierException(
            "{$error}: topix answered with status {$status} ({$status}: {$message}).",
        ));

        $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a');
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function refusals(): array
    {
        return [
            'wrong parameters' => [400, 'Invalid denom', 'UNKNOWN'],
            'wrong key' => [401, 'Invalid API key', 'INVALID_KEY'],
            'unknown order' => [404, 'Not found', 'UNKNOWN'],
            'no money left' => [402, 'Insufficient balance', 'UNKNOWN'],
            'wrong origin or address' => [403, 'Origin not allowed', 'INVALID_KEY'],
        ];
    }

    public function test_questions_stop_at_twenty_per_minute_but_players_and_orders_do_not(): void
    {
        $this->fakeTopix();
        for ($i = 0; $i < 20; $i++) {
            $this->topix()->getBalance();
        }

        try {
            $this->topix()->getDenominations('mlbb');
            $this->fail('Topix got more than 20 requests.');
        } catch (SupplierException $e) {
            $this->assertSame('UNKNOWN: topix allows only 20 requests per minute.', $e->getMessage());
        }
        Http::assertSentCount(20);

        $this->topix()->validatePlayer('mlbb', '123456789', '1234');
        $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a');
        $this->travel(61)->seconds();
        $this->topix()->getDenominations('mlbb');
        Http::assertSentCount(23);
    }

    public function test_an_order_gets_more_time_than_a_question(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts): PromiseInterface {
            $timeouts[] = $options['timeout'];

            return Http::response(['balance' => 1, 'order_id' => 'TPX-1', 'status' => 'success']);
        });

        $this->topix()->getBalance();
        $this->topix()->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a');

        $this->assertSame([10, 25], $timeouts);
    }

    public function test_nothing_is_sent_without_a_key(): void
    {
        config(['services.topix.api_key' => null]);

        try {
            $this->topix()->getBalance();
            $this->fail('A request was sent.');
        } catch (PermanentSupplierException $e) {
            $this->assertStringContainsString('TOPIX_API_KEY', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_rejected_key_is_reported_once_and_never_logged(): void
    {
        $logs = $this->recordLogs();
        $this->fakeTopix(['/topix_api_balance' => Http::response(['code' => '401', 'message' => 'Invalid API key test-key'], 401)]);

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->topix()->getBalance();
                $this->fail('The key was accepted.');
            } catch (PermanentSupplierException $e) {
                $this->assertStringContainsString('Invalid API key ***', $e->getMessage());
                report($e);
            }
        }

        $this->assertStringContainsString('supplier.access_denied', implode("\n", (array) $logs));
        $this->assertStringNotContainsString('test-key', implode("\n", (array) $logs));
        Bus::assertDispatchedTimes(NotifyAdminJob::class, 1);
        Bus::assertDispatched(fn (NotifyAdminJob $job): bool => $job->alert === AdminAlert::SupplierAccessDenied);
    }

    private function topix(): TopixService
    {
        return $this->app->make(TopixService::class);
    }
}
