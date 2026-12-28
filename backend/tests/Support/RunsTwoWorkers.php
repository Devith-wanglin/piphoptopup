<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\SupplierException;
use Closure;
use Fiber;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;

/**
 * Two workers whose requests are open at the same time. The lock of FulfillOrderJob normally prevents that, but it can be
 * lost, for example when Redis loses its data.
 */
trait RunsTwoWorkers
{
    /**
     * Use this as the answer of the supplier. It keeps the request open until the test gives the answer.
     */
    private function openRequest(): Closure
    {
        return function (Request $request): PromiseInterface {
            $answer = Fiber::suspend();

            return $answer instanceof Closure ? $answer($request) : $answer;
        };
    }

    /**
     * Both workers send the order. The first one gets its answer, and only then the second one.
     *
     * @param  Closure|null  $between  what happens between the two answers
     * @param  bool  $firstEndsLast  the worker that is answered last has sent the order first
     * @return array{SupplierException|null, SupplierException|null}
     */
    private function answerInTurn(
        Closure $first,
        PromiseInterface|Closure $firstAnswer,
        Closure $second,
        PromiseInterface|Closure $secondAnswer,
        ?Closure $between = null,
        bool $firstEndsLast = false,
    ): array {
        $workers = array_map(fn (Closure $work): Fiber => new Fiber(function () use ($work): ?SupplierException {
            try {
                $work();

                return null;
            } catch (SupplierException $e) {
                return $e;
            }
        }), [$first, $second]);

        foreach ($firstEndsLast ? array_reverse($workers) : $workers as $worker) {
            $worker->start();
            $this->assertTrue($worker->isSuspended(), 'The worker did not send the order.');
        }

        $workers[0]->resume($firstAnswer);
        $between?->__invoke();
        $workers[1]->resume($secondAnswer);

        return [$workers[0]->getReturn(), $workers[1]->getReturn()];
    }
}
