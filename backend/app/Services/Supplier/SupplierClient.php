<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\AdminAlert;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Every request to a supplier goes through this class. It checks the settings, adds the key and turns every answer
 * that is not a success into an exception. The text of the exception starts with INVALID_KEY, OUT_OF_STOCK, TIMEOUT or
 * UNKNOWN, and an admin reads it in the list of delivery attempts. It never contains a key or a gift card code.
 *
 * PHP keeps the arguments of functions in stack traces, so read a key from the config where it is needed and never pass
 * it on as an argument.
 */
class SupplierClient
{
    /**
     * What each supplier cannot work without, with the names in .env.
     */
    private const array REQUIRED_SETTINGS = [
        'fazercards' => ['api_key' => 'FAZERCARDS_API_KEY'],
        'nexus' => ['api_key' => 'NEXUS_API_KEY'],
        'smileone' => [
            'base_url' => 'SMILE_ONE_BASE_URL',
            'uid' => 'SMILE_ONE_UID',
            'email' => 'SMILE_ONE_EMAIL',
            'api_key' => 'SMILE_ONE_API_KEY',
        ],
    ];

    /**
     * These suppliers take JSON, a key in this header, and an Idempotency-Key with every order. Smile.one has none of
     * that: it takes a signed form.
     */
    private const array KEY_HEADERS = ['fazercards' => 'X-API-Key', 'nexus' => 'X-Nexus-API-Key'];

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const int TIMEOUT_SECONDS = 10;

    /**
     * Longer than usual: after a timeout, nobody knows whether the supplier has the order.
     */
    private const int ORDER_TIMEOUT_SECONDS = 25;

    private const int TOO_MANY_REQUESTS = 429;

    /**
     * Error codes of The Nexus that come with status 409 or 422, but do not mean what the status says.
     */
    private const array OUT_OF_STOCK_CODES = ['insufficient_stock', 'out_of_stock'];

    private const array TRY_AGAIN_CODES = ['busy_retry', 'fx_stale'];

    private const string KEY_USED_BEFORE_CODE = 'idempotency_key_mismatch';

    /**
     * Without its settings, a supplier cannot deliver anything. Call this before a customer pays.
     *
     * @throws PermanentSupplierException
     */
    public function assertConfigured(string $supplier): void
    {
        $missing = array_values(array_filter(
            self::REQUIRED_SETTINGS[$supplier],
            fn (string $setting): bool => blank(config("services.{$supplier}.{$setting}")),
            ARRAY_FILTER_USE_KEY,
        ));

        if ($missing === []) {
            return;
        }

        $problem = implode(', ', $missing).' not set';
        Log::critical('supplier.not_configured', ['supplier' => $supplier, 'missing' => $missing]);
        $this->alertAdmin($supplier, $problem);

        throw new PermanentSupplierException("INVALID_KEY: {$supplier} cannot be used, {$problem}.");
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    public function get(string $supplier, string $path, array $query = []): array
    {
        return $this->read($supplier, $this->send($supplier, 'GET', $path, $query));
    }

    /**
     * For questions only. Use order() for everything that costs money.
     *
     * @param  array<string, string>  $data
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    public function post(string $supplier, string $path, array $data): array
    {
        return $this->read($supplier, $this->send($supplier, 'POST', $path, $data));
    }

    /**
     * Send an order. Nothing else may do that, because an order must never be delivered twice:
     *
     * - `fulfillment_supplier` is saved before the request. While it is set, this supplier has the order or may have it.
     * - A supplier with idempotency keys gets the same key on every try, so it recognizes the order. When it clearly
     *   refuses the first try, nobody has the order, and `fulfillment_supplier` is removed again.
     * - A supplier without them gets the order only once, whatever the answer is.
     * - `fulfillment_ref` is saved as soon as the supplier has accepted the order. From then on, ask about that order
     *   instead of calling this again.
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(array<mixed>): mixed  $referenceIn  returns the order number of the supplier, or null when the
     *                                                     answer does not clearly say that it has accepted the order
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    public function order(string $supplier, string $path, Order $order, array $data, Closure $referenceIn): array
    {
        $this->assertConfigured($supplier);

        $isRepeatable = isset(self::KEY_HEADERS[$supplier]);
        $isFirstTry = Order::whereKey($order->id)
            ->whereNull('fulfillment_supplier')
            ->update(['fulfillment_supplier' => $supplier]) === 1;
        $order->refresh();

        if (! $isFirstTry && ($order->fulfillment_supplier !== $supplier || ! $isRepeatable)) {
            throw new PermanentSupplierException(
                "UNKNOWN: this order was already sent to {$order->fulfillment_supplier}, so it is not sent again.",
            );
        }

        try {
            $response = $this->send(
                $supplier,
                'POST',
                $path,
                $data,
                $isRepeatable ? ['Idempotency-Key' => $order->idempotencyKey()] : [],
                self::ORDER_TIMEOUT_SECONDS,
            );

            $isRefused = $response->clientError() && $response->json('code') !== self::KEY_USED_BEFORE_CODE;

            if ($isRepeatable && $isFirstTry && $isRefused) {
                $order->update(['fulfillment_supplier' => null]);
            }

            $answer = $this->read($supplier, $response);
            $reference = $referenceIn($answer);

            if (! is_int($reference) && (! is_string($reference) || $reference === '')) {
                throw new SupplierException(
                    "UNKNOWN: {$supplier} did not confirm the order ({$this->errorText($supplier, $answer)}).",
                );
            }
            $order->update(['fulfillment_ref' => (string) $reference]);

            return $answer;
        } catch (SupplierException $e) {
            throw $isRepeatable || $e instanceof PermanentSupplierException
                ? $e
                : new PermanentSupplierException($e->getMessage(), previous: $e);
        }
    }

    /**
     * For a question about an order that the supplier has accepted. A problem with the question says nothing about the
     * delivery, so it only means that we have to wait longer.
     *
     * @template T
     *
     * @param  Closure(): T  $question
     * @return T
     *
     * @throws DeliveryPendingException
     */
    public function poll(Closure $question): mixed
    {
        try {
            return $question();
        } catch (SupplierException $e) {
            throw new DeliveryPendingException($e->getMessage(), previous: $e);
        }
    }

    /**
     * What a supplier says about a problem, in a form that may be logged.
     *
     * @param  array<mixed>  $answer
     */
    public function errorText(string $supplier, array $answer): string
    {
        $text = implode(': ', array_filter(
            [$answer['code'] ?? $answer['status'] ?? null, $answer['error'] ?? $answer['message'] ?? null],
            is_scalar(...),
        ));

        return Str::limit(str_replace((string) config("services.{$supplier}.api_key"), '***', $text), 200);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     *
     * @throws SupplierException
     */
    private function send(
        string $supplier,
        string $method,
        string $path,
        array $data,
        array $headers = [],
        int $timeout = self::TIMEOUT_SECONDS,
    ): Response {
        $this->assertConfigured($supplier);

        $keyHeader = self::KEY_HEADERS[$supplier] ?? null;
        $request = Http::baseUrl(config("services.{$supplier}.base_url"))
            ->acceptJson()
            ->withHeaders($keyHeader === null ? $headers : [...$headers, $keyHeader => config("services.{$supplier}.api_key")])
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout($timeout)
            // A redirect to another server would take the key with it.
            ->withoutRedirecting();

        try {
            return match (true) {
                $method === 'GET' => $request->get($path, $data),
                $keyHeader === null => $request->asForm()->post($path, $data),
                default => $request->post($path, $data),
            };
        } catch (ConnectionException $e) {
            throw new SupplierException("TIMEOUT: {$supplier} did not answer.", previous: $e);
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    private function read(string $supplier, Response $response): array
    {
        $answer = $response->json();
        $status = $response->status();

        if ($response->successful() && is_array($answer)) {
            return $answer;
        }

        $code = is_array($answer) ? ($answer['code'] ?? null) : null;
        $text = is_array($answer) ? $this->errorText($supplier, $answer) : 'not readable';
        $problem = "{$supplier} answered with status {$status} ({$text})";

        if ($status === 401 || $status === 403) {
            Log::critical('supplier.access_denied', ['supplier' => $supplier, 'status' => $status, 'error' => $text]);
            $this->alertAdmin($supplier, $problem);

            throw new PermanentSupplierException("INVALID_KEY: {$problem}.");
        }
        if (in_array($code, self::OUT_OF_STOCK_CODES, true)) {
            throw new PermanentSupplierException("OUT_OF_STOCK: {$problem}.", PermanentSupplierException::OUT_OF_STOCK);
        }
        if ($response->clientError() && $status !== self::TOO_MANY_REQUESTS && ! in_array($code, self::TRY_AGAIN_CODES, true)) {
            throw new PermanentSupplierException("UNKNOWN: {$problem}.");
        }

        throw new SupplierException("UNKNOWN: {$problem}.");
    }

    /**
     * At most one alert per supplier and hour, because every customer runs into the same problem.
     */
    private function alertAdmin(string $supplier, string $problem): void
    {
        if (Cache::add("supplier.access_denied.{$supplier}", true, now()->addHour())) {
            NotifyAdminJob::dispatch(AdminAlert::SupplierAccessDenied, ['supplier' => $supplier, 'problem' => $problem]);
        }
    }
}
