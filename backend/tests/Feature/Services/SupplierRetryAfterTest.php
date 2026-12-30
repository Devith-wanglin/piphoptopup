<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\RobuxRoute;
use App\Exceptions\SupplierException;
use App\Services\Supplier\SupplierClient;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixService;
use Closure;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\Support\RunsDeliveries;
use Tests\TestCase;

class SupplierRetryAfterTest extends TestCase
{
    use FakesLimblox, FakesTopix, RunsDeliveries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTopix();
        $this->useLimblox();
        $this->travelTo('2026-12-28 12:00:00');
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('waits')]
    public function test_it_reads_how_long_to_wait(string $header, array $answer, ?int $seconds): void
    {
        $this->assertSame($seconds, SupplierClient::retryAfter($answer, $header));
    }

    /**
     * @return array<string, array{string, array<string, mixed>, int|null}>
     */
    public static function waits(): array
    {
        return [
            'seconds' => ['7', [], 7],
            'a date' => ['Mon, 28 Dec 2026 12:00:45 GMT', [], 45],
            'a date in the past' => ['Mon, 28 Dec 2026 11:00:00 GMT', [], null],
            'milliseconds are rounded up' => ['', ['retryAfterMs' => 1200], 2],
            'the header wins' => ['9', ['retryAfterMs' => 1000], 9],
            'at most five minutes' => ['86400', [], 300],
            'a number that is too large for an integer' => ['1e30', [], 300],
            'zero' => ['0', [], null],
            'negative' => ['-5', ['retryAfterMs' => -1], null],
            'not readable' => ['soon', ['retryAfterMs' => 'later'], null],
            'nothing' => ['', [], null],
        ];
    }

    public function test_limblox_gets_no_question_until_the_time_is_over(): void
    {
        $this->fakeLimblox(['/instant/quote' => Http::sequence([
            $this->limbloxError('RateLimited', 429, ['retryAfterMs' => 9500]),
            Http::response($this->limbloxQuote()),
        ])]);
        $limblox = $this->app->make(LimbloxService::class);

        $this->assertSame(10, $this->waitOf(fn () => $limblox->quote(RobuxRoute::Instant, 100, '156')));
        $this->travel(4)->seconds();
        $this->assertSame(6, $this->waitOf(fn () => $limblox->quote(RobuxRoute::Instant, 100, '156')));
        $this->assertSame(6, $this->waitOf(fn () => $limblox->order(self::LIMBLOX_ORDER_ID)));
        Http::assertSentCount(1);

        $this->travel(6)->seconds();
        $this->assertSame('buyable', $limblox->quote(RobuxRoute::Instant, 100, '156')['kind']);
    }

    /**
     * An order that was claimed and not sent would look like an order that the supplier may have.
     */
    public function test_orders_and_other_suppliers_never_wait(): void
    {
        $this->fakeTopix(['/topix_api_balance' => Http::response(['code' => '429'], 429, ['Retry-After' => '30'])]);
        $this->fakeLimblox(['/balance' => $this->limbloxError('RateLimited', 429, ['retryAfterMs' => 30000])]);
        $topix = $this->app->make(TopixService::class);
        $limblox = $this->app->make(LimbloxService::class);

        $this->assertSame(30, $this->waitOf(fn () => $topix->getBalance()));
        $this->assertSame('buyable', $limblox->quote(RobuxRoute::Instant, 100, '156')['kind']);
        $this->assertSame(30, $this->waitOf(fn () => $limblox->balance()));
        $this->assertSame(30, $this->waitOf(fn () => $topix->trackOrder('TPX-1')));
        $this->assertCount(0, $this->requestsTo('/track_order'));

        $this->assertSame('TPX-1', $topix->submitTopup('mlbb', '123456789', '1234', '86', 'TOPUKH-1-a')['order_id']);
        $this->assertTrue($topix->validatePlayer('mlbb', '123456789', '1234')['valid']);
        $this->assertSame(
            self::LIMBLOX_ORDER_ID,
            $limblox->placeSmartOrder(['robux' => 100], '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7d')['order']['id'],
        );
    }

    public function test_a_problem_without_a_time_stops_nothing(): void
    {
        $this->fakeTopix(['/topix_api_balance' => Http::response(['code' => '502'], 502)]);
        $topix = $this->app->make(TopixService::class);

        $this->assertNull($this->waitOf(fn () => $topix->getBalance()));
        $this->assertNull($this->waitOf(fn () => $topix->getBalance()));
        Http::assertSentCount(2);
    }

    private function waitOf(Closure $question): ?int
    {
        try {
            $question();
        } catch (SupplierException $e) {
            return $e->retryAfterSeconds;
        }

        $this->fail('The supplier answered.');
    }
}
