<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\AdminAlert;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Services\Orders\FulfillmentService;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
     * The status is checked again under the row lock, because an admin may have settled the order since this worker has
     * read it. The lock ends before the request. Afterwards $order has the saved values: when it has a
     * `fulfillment_ref`, another worker got the order accepted, so ask for its status and do not send it.
     *
     * A repeat marks the order as unclear until it is settled: the refusal of the first request then no longer proves that
     * nobody has the order, see releaseClaim().
     *
     * @param  array<string, string>  $columns  saved together with the claim. A saved `fulfillment_request_ref` stays,
     *                                          because the supplier would deliver a second order for a new one
     * @return bool whether this is the first try
     *
     * @throws PermanentSupplierException when sending the order now could deliver it twice
     */
    public function claim(string $supplier, Order $order, array $columns = []): bool
    {
        $isFirstTry = DB::transaction(function () use ($supplier, $order, $columns): bool {
            $fresh = Order::with('package')->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($fresh->status, [OrderStatus::Paid, OrderStatus::Processing], true) && ! $this->isLateGiftCard($supplier, $order, $fresh)) {
                throw new PermanentSupplierException(
                    "UNKNOWN: order {$fresh->order_number} is already {$fresh->status->value}, so it is not sent to {$supplier}.",
                );
            }
            // Topix says that it has this order, so this is not a first try. The answer brings the claim back.
            if ($fresh->status === OrderStatus::ManualReview && $fresh->fulfillment_supplier === null) {
                return false;
            }
            if ($fresh->fulfillment_supplier === null) {
                if ($fresh->fulfillment_request_ref !== null) {
                    unset($columns['fulfillment_request_ref']);
                }

                return $fresh->update(['fulfillment_supplier' => $supplier, ...$columns]);
            }
            if ($fresh->fulfillment_supplier !== $supplier || $supplier === self::SMILE_ONE) {
                throw new PermanentSupplierException(
                    "UNKNOWN: this order was already sent to {$fresh->fulfillment_supplier}, so it is not sent again.",
                );
            }
            $fresh->update(['failure_reason' => FulfillmentService::REASON_DELIVERY_UNCLEAR]);

            return false;
        });
        $order->refresh();

        return $isFirstTry;
    }

    /**
     * The supplier has clearly refused the first try, so nobody has the order. When another worker has sent it again in
     * the meantime, the claim stays, whatever that worker was told: without it, an admin would deliver the order again.
     */
    public function releaseClaim(string $supplier, Order $order): void
    {
        Order::whereKey($order->id)
            ->where('fulfillment_supplier', $supplier)
            ->whereNull('fulfillment_ref')
            ->whereNull('failure_reason')
            ->update(['fulfillment_supplier' => null]);
        $order->refresh();
    }

    /**
     * The supplier says that it could not deliver the order it had accepted. Another delivery that was saved in the
     * meantime stays.
     */
    public function releaseFailed(string $supplier, Order $order): void
    {
        Order::whereKey($order->id)
            ->where('fulfillment_supplier', $supplier)
            ->where('fulfillment_ref', $order->fulfillment_ref)
            ->update(['fulfillment_supplier' => null, 'fulfillment_ref' => null]);
        $order->refresh();
    }

    /**
     * The supplier has accepted the order. Its name is saved again with the reference, because the refusal of another
     * worker may have removed the claim while this request was open.
     *
     * @throws PermanentSupplierException when the order already has another delivery
     */
    public function saveAccepted(string $supplier, Order $order, string $reference): void
    {
        if (! $this->saveOutcome($supplier, $order, $reference)) {
            throw new PermanentSupplierException(
                "UNKNOWN: {$supplier} accepted order {$order->order_number} as {$reference}, but it already has another delivery.",
            );
        }
    }

    /**
     * Nobody knows whether the supplier has the order. The claim comes back if the refusal of another worker has
     * removed it while this request was open.
     */
    public function keepClaim(string $supplier, Order $order): void
    {
        $this->saveOutcome($supplier, $order, null);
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
     *   instead of calling this again. When another worker has just saved it, this sends nothing and the job asks later.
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
        $isRefused = false;
        $isFirstTry = $this->claim($supplier, $order);

        if ($order->fulfillment_ref !== null) {
            throw new DeliveryPendingException("{$supplier} already has the order as {$order->fulfillment_ref}.");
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
                $this->releaseClaim($supplier, $order);
            }

            $answer = $this->read($supplier, $response);
            $reference = $referenceIn($answer);

            if (! is_int($reference) && (! is_string($reference) || $reference === '')) {
                throw new SupplierException(
                    "UNKNOWN: {$supplier} did not confirm the order ({$this->errorText($supplier, $answer)}).",
                );
            }
        } catch (SupplierException $e) {
            if (! $isRefused) {
                $this->keepClaim($supplier, $order);
            }

            throw $isRepeatable || $e instanceof PermanentSupplierException
                ? $e
                : new PermanentSupplierException($e->getMessage(), previous: $e);
        }

        $this->saveAccepted($supplier, $order, (string) $reference);

        return $answer;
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
     * The webhook of Topix can report a gift card after the order went to an admin, and before we have its number at
     * Topix. The same reference is then sent again to get that number: Topix orders nothing for a known reference. A card
     * that Topix had refused at first has no supplier any more, but it still has the reference that Topix got.
     *
     * A worker that has read the order before the review does not count, because the admin may be delivering it by hand.
     */
    private function isLateGiftCard(string $supplier, Order $order, Order $fresh): bool
    {
        $isOfTopix = $fresh->fulfillment_supplier === self::TOPIX
            || ($fresh->fulfillment_supplier === null && $fresh->fulfillment_request_ref !== null);

        return $supplier === self::TOPIX
            && $isOfTopix
            && $order->status === OrderStatus::ManualReview
            && $fresh->status === OrderStatus::ManualReview
            && $fresh->package->isGiftCard();
    }

    /**
     * Never replaces another supplier or another reference. The admin hears about it when the order may be delivered
     * twice: it has another delivery, or somebody was already told that no supplier has it.
     *
     * @param  string|null  $reference  null when the answer was not clear
     * @return bool false when the order already has another delivery
     */
    private function saveOutcome(string $supplier, Order $order, ?string $reference): bool
    {
        [$isSaved, $needsAdmin] = DB::transaction(function () use ($supplier, $order, $reference): array {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            // A report that arrives before our answer saves our own reference, because it does not have the real one.
            $known = $fresh->fulfillment_ref === $fresh->fulfillment_request_ref ? null : $fresh->fulfillment_ref;

            // Already saved, for example by another worker.
            if ($reference !== null && $known === $reference) {
                return [true, false];
            }
            if (! in_array($fresh->fulfillment_supplier, [null, $supplier], true) || ($reference !== null && $known !== null)) {
                return [false, true];
            }

            $isSettled = in_array($fresh->status, [OrderStatus::Completed, OrderStatus::Failed], true);
            $needsAdmin = $fresh->fulfillment_supplier === null
                ? $isSettled || $fresh->status === OrderStatus::ManualReview
                // An admin has settled an unclear order before the supplier accepted it.
                : $isSettled && $reference !== null && $fresh->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR;
            $fresh->fulfillment_supplier = $supplier;
            $fresh->fulfillment_ref = $reference ?? $fresh->fulfillment_ref;

            if ($needsAdmin && $fresh->status === OrderStatus::ManualReview) {
                $fresh->failure_reason = FulfillmentService::REASON_DELIVERY_UNCLEAR;
            }
            $fresh->save();

            return [true, $needsAdmin];
        });
        $order->refresh();

        if ($needsAdmin) {
            $details = [
                'order_number' => $order->order_number,
                'reason' => 'This order was settled or has another delivery, but the supplier has it or may have it.',
                'supplier' => $supplier,
                'supplier_ref' => $reference ?? $order->fulfillment_request_ref,
            ];
            Log::critical('supplier.late_acceptance', $details);
            NotifyAdminJob::dispatch(AdminAlert::DeliveryUnclear, $details);
        }

        return $isSaved;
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
