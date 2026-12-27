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
        'topix' => ['api_key' => 'TOPIX_API_KEY'],
        'limblox' => ['api_key' => 'LIMBLOX_API_KEY'],
    ];

    /**
     * These suppliers take the key in this header, and an Idempotency-Key with every order.
     */
    private const array KEY_HEADERS = ['fazercards' => 'X-API-Key', 'nexus' => 'X-Nexus-API-Key'];

    /**
     * These suppliers take the key as `Authorization: Bearer <key>`.
     */
    private const array BEARER_KEY_HEADERS = ['limblox' => 'Authorization'];

    /**
     * Takes the key inside the JSON, and requests only from a domain that is registered in our account.
     */
    private const string TOPIX = 'topix';

    /**
     * Takes a signed form instead of JSON, and cannot recognize an order that it gets twice.
     */
    private const string SMILE_ONE = 'smileone';

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const int TIMEOUT_SECONDS = 10;

    /**
     * Longer than usual: after a timeout, nobody knows whether the supplier has the order.
     */
    public const int ORDER_TIMEOUT_SECONDS = 25;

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
     * For questions. Everything that costs money needs order(), or a claim() before it.
     *
     * @param  array<string, string>  $data
     * @param  list<int>  $accept  the statuses of errors that the caller reads itself
     * @param  array<string, string>  $headers  extra headers, such as Idempotency-Key
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    public function post(
        string $supplier,
        string $path,
        array $data,
        array $accept = [],
        int $timeout = self::TIMEOUT_SECONDS,
        array $headers = [],
    ): array {
        return $this->read($supplier, $this->send($supplier, 'POST', $path, $data, $headers, $timeout), $accept);
    }

    /**
     * Save that this supplier gets the order. This has to happen before the request: while `fulfillment_supplier` is
     * set, the supplier has the order or may have it.
     *
     * @param  array<string, string>  $columns  saved together with the claim
     * @return bool whether this is the first try
     *
     * @throws PermanentSupplierException when sending the order now could deliver it twice
     */
    public function claim(string $supplier, Order $order, array $columns = []): bool
    {
        $isFirstTry = Order::whereKey($order->id)
            ->whereNull('fulfillment_supplier')
            ->update(['fulfillment_supplier' => $supplier, ...$columns]) === 1;
        $order->refresh();

        if (! $isFirstTry && ($order->fulfillment_supplier !== $supplier || $supplier === self::SMILE_ONE)) {
            throw new PermanentSupplierException(
                "UNKNOWN: this order was already sent to {$order->fulfillment_supplier}, so it is not sent again.",
            );
        }

        return $isFirstTry;
    }

    /**
     * Send an order. Nothing else may do that, because an order must never be delivered twice. Topix has rules of its
     * own, see TopixSupplierDriver.
     *
     * - claim() comes before the request.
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
        $isFirstTry = $this->claim($supplier, $order);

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

        if (isset(self::KEY_HEADERS[$supplier])) {
            $headers[self::KEY_HEADERS[$supplier]] = config("services.{$supplier}.api_key");
        }
        if (isset(self::BEARER_KEY_HEADERS[$supplier])) {
            $headers[self::BEARER_KEY_HEADERS[$supplier]] = 'Bearer '.config("services.{$supplier}.api_key");
        }
        if ($supplier === self::TOPIX) {
            $headers['Origin'] = config('services.topix.origin');
            $data['api_key'] = config('services.topix.api_key');
        }

        $request = Http::baseUrl(config("services.{$supplier}.base_url"))
            ->acceptJson()
            ->withHeaders($headers)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout($timeout)
            // A redirect to another server would take the key with it.
            ->withoutRedirecting();

        try {
            return match (true) {
                $method === 'GET' => $request->get($path, $data),
                $supplier === self::SMILE_ONE => $request->asForm()->post($path, $data),
                default => $request->post($path, $data),
            };
        } catch (ConnectionException $e) {
            throw new SupplierException("TIMEOUT: {$supplier} did not answer.", previous: $e);
        }
    }

    /**
     * @param  list<int>  $accept
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    private function read(string $supplier, Response $response, array $accept = []): array
    {
        $answer = $response->json();
        $status = $response->status();

        if (is_array($answer) && ($response->successful() || in_array($status, $accept, true))) {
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
