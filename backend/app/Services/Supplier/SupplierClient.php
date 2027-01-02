<?php

declare(strict_types=1);

namespace App\Services\Supplier;

use App\Enums\AdminAlert;
use App\Enums\FulfillmentAttemptStatus;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\PermanentSupplierException;
use App\Exceptions\SupplierException;
use App\Jobs\NotifyAdminJob;
use App\Models\Order;
use App\Services\Orders\AlertQueue;
use App\Services\Orders\FulfillmentService;
use App\Services\Payment\BakongService;
use App\Services\Suppliers\GameCoreService;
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
        'gamecore' => ['api_key' => 'GAMECORE_API_KEY'],
    ];

    /**
     * These suppliers take the key in this header, and an Idempotency-Key with every order.
     */
    private const array KEY_HEADERS = ['fazercards' => 'X-API-Key', 'nexus' => 'X-Nexus-API-Key'];

    /**
     * These suppliers take the key in the header Authorization, after this word.
     */
    private const array AUTHORIZATION_SCHEMES = ['limblox' => 'Bearer', 'gamecore' => 'Shop'];

    /**
     * Takes the key inside the JSON, and requests only from a domain that is registered in our account.
     */
    private const string TOPIX = 'topix';

    /**
     * Takes a signed form instead of JSON, and cannot recognize an order that it gets twice.
     */
    private const string SMILE_ONE = 'smileone';

    /**
     * Recognizes an order that it gets twice by the `externalId` in the JSON, unless the first one has failed there.
     */
    private const string GAMECORE = 'gamecore';

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const int TIMEOUT_SECONDS = 10;

    /**
     * Longer than usual: after a timeout, nobody knows whether the supplier has the order.
     */
    public const int ORDER_TIMEOUT_SECONDS = 25;

    private const int TOO_MANY_REQUESTS = 429;

    /**
     * A wrong value from a supplier must not stop our questions for hours, and with them the sale.
     */
    private const int MAX_WAIT_SECONDS = 300;

    private const string RETRY_AT = 'supplier.retry_at.';

    /**
     * Error codes of The Nexus that come with status 409 or 422, but do not mean what the status says. Those in capitals come from
     * GameCore.
     */
    private const array OUT_OF_STOCK_CODES = ['insufficient_stock', 'out_of_stock', 'PRODUCT_NOT_FOUND', 'NOT_ENOUGH_STOCK'];

    private const array TRY_AGAIN_CODES = ['busy_retry', 'fx_stale'];

    private const string KEY_USED_BEFORE_CODE = 'idempotency_key_mismatch';

    /**
     * The documented statuses, besides 401 and 403, with which these suppliers refuse a request. Any other status, such as
     * 408 or 425, can come from a proxy and does not say whether the supplier has the order. Limblox names the reason of
     * a refused order in `_tag`, see LimbloxSupplierDriver.
     */
    private const array REFUSAL_STATUSES = [
        self::TOPIX => [400, 402, 404],
        'limblox' => [400, 402, 404, 409, 422],
        // 409 is usually about an earlier order with the same number, so it is no refusal. Only with PRICE_CHANGED_CODE.
        self::GAMECORE => [400, 404],
    ];

    /**
     * GameCore asks more than the `maxTotalPrice` of our order, so it has created nothing.
     */
    private const string PRICE_CHANGED_CODE = 'PRICE_CHANGED';

    /**
     * With these codes of a 503, GameCore has delivered and charged nothing, and the same request can work later. A 503 without one can
     * come from a proxy.
     */
    private const array GAMECORE_TRY_AGAIN_CODES = ['PROVIDER_ERROR', 'PROVIDER_CANCELLED', 'ROBLOX_SUPERPASS_UNAVAILABLE'];

    public function __construct(private readonly AlertQueue $alerts) {}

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
    public function get(string $supplier, string $path, array $query = [], int $timeout = self::TIMEOUT_SECONDS): array
    {
        return $this->paced($supplier, fn (): array => $this->read(
            $supplier,
            $this->send($supplier, 'GET', $path, $query, timeout: $timeout),
        ));
    }

    /**
     * Ask a question, unless the supplier has told us to wait. Then nothing is sent until that time is over.
     *
     * Never use it for an order. A question that was not sent changes nothing, but an order that was claimed and not sent
     * would look like an order that the supplier may have.
     *
     * @param  Closure(): array<mixed>  $question
     * @return array<mixed>
     *
     * @throws SupplierException
     */
    public function paced(string $supplier, Closure $question): array
    {
        $wait = $this->secondsToWait($supplier);

        if ($wait > 0) {
            throw new SupplierException("UNKNOWN: {$supplier} asked us to wait {$wait} more seconds.", retryAfterSeconds: $wait);
        }

        try {
            return $question();
        } catch (SupplierException $e) {
            if ($e->retryAfterSeconds !== null) {
                Cache::put(self::RETRY_AT.$supplier, now()->timestamp + $e->retryAfterSeconds, $e->retryAfterSeconds);
                Log::warning('supplier.retry_after', ['supplier' => $supplier, 'seconds' => $e->retryAfterSeconds]);
            }

            throw $e;
        }
    }

    /**
     * How long the supplier still wants no question from us. 0 when we may ask.
     */
    public function secondsToWait(string $supplier): int
    {
        return max(0, (int) Cache::get(self::RETRY_AT.$supplier) - now()->timestamp);
    }

    /**
     * How long an answer asks us to wait. Topix sends the header Retry-After, as seconds or as a date. Limblox sends
     * `retryAfterMs` in the JSON.
     *
     * @param  array<mixed>  $answer
     */
    public static function retryAfter(array $answer, string $header = ''): ?int
    {
        $seconds = match (true) {
            is_numeric($header) => (float) $header,
            $header !== '' && ($time = strtotime($header)) !== false => $time - now()->timestamp,
            is_numeric($answer['retryAfterMs'] ?? null) => $answer['retryAfterMs'] / 1000,
            default => 0,
        };

        return $seconds > 0 ? (int) ceil(min($seconds, self::MAX_WAIT_SECONDS)) : null;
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
     * Topix and Smile.one get an order only once. Nobody could verify that Topix recognizes a repeat in every case, so an
     * order without a clear answer waits for its webhook or for an admin. For Topix this also counts after a refusal: the
     * claim is gone then, but the saved `fulfillment_request_ref` shows that the order was sent.
     *
     * An order never moves to another supplier, also when the settings have changed since, see Order::boundSupplier(). An
     * admin has to settle it by hand.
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

            if (! in_array($fresh->status, [OrderStatus::Paid, OrderStatus::Processing], true)) {
                throw new PermanentSupplierException(
                    "UNKNOWN: order {$fresh->order_number} is already {$fresh->status->value}, so it is not sent to {$supplier}.",
                );
            }
            $bound = $fresh->boundSupplier();

            if ($bound !== null && ($bound !== $supplier || ($supplier === self::TOPIX && $fresh->fulfillment_ref === null))) {
                throw $this->alreadySent($bound);
            }
            if ($fresh->fulfillment_supplier === null) {
                if ($fresh->fulfillment_request_ref !== null) {
                    unset($columns['fulfillment_request_ref']);
                }

                return $fresh->update(['fulfillment_supplier' => $supplier, ...$columns]);
            }
            if ($supplier === self::SMILE_ONE) {
                throw $this->alreadySent($supplier);
            }
            $fresh->update(['failure_reason' => FulfillmentService::REASON_DELIVERY_UNCLEAR]);

            return false;
        });
        $order->refresh();

        return $isFirstTry;
    }

    private function alreadySent(string $supplier): PermanentSupplierException
    {
        return new PermanentSupplierException("UNKNOWN: this order was already sent to {$supplier}, so it is not sent again.");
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
     * @param  bool  $isReportNext  the caller reads the result of the order next and tells the admin about it. Then this
     *                              only sends the alert about another delivery
     *
     * @throws PermanentSupplierException when the order already has another delivery
     */
    public function saveAccepted(string $supplier, Order $order, string $reference, bool $isReportNext = false): void
    {
        if (! $this->saveOutcome($supplier, $order, $reference, $isReportNext)) {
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
     * - GameCore forgets our number when the order fails, and it can fail although the customer has the goods. So before a repeat,
     *   $earlier asks for the order of the try before.
     * - A supplier without them gets the order only once, whatever the answer is.
     * - `fulfillment_ref` is saved as soon as the supplier has accepted the order. From then on, ask about that order
     *   instead of calling this again. When another worker has just saved it, this sends nothing and the job asks later.
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(array<mixed>): mixed  $referenceIn  returns the order number of the supplier, or null when the
     *                                                     answer does not clearly say that it has accepted the order
     * @param  array<string, string>  $columns  saved together with the claim, see claim()
     * @param  (Closure(): (string|null))|null  $earlier  called before a repeat. It returns the order number of the supplier when a try
     *                                                    before has arrived, and throws when nobody knows that
     * @return array<mixed> empty when a try before has arrived
     *
     * @throws SupplierException
     */
    public function order(
        string $supplier,
        string $path,
        Order $order,
        array $data,
        Closure $referenceIn,
        array $columns = [],
        ?Closure $earlier = null,
    ): array {
        $this->assertConfigured($supplier);

        if (BakongService::isPaidInPayWaySandbox($order)) {
            throw new PermanentSupplierException("UNKNOWN: {$supplier} takes real money, but this order was paid in the sandbox of PayWay.");
        }

        $hasKeyHeader = isset(self::KEY_HEADERS[$supplier]);
        $isRepeatable = $hasKeyHeader || $supplier === self::GAMECORE;
        $isRefused = false;
        $isFirstTry = $this->claim($supplier, $order, $columns);

        if ($order->fulfillment_ref !== null) {
            throw new DeliveryPendingException("{$supplier} already has the order as {$order->fulfillment_ref}.");
        }
        if (! $isFirstTry && $earlier !== null && ($reference = $earlier()) !== null) {
            $this->saveAccepted($supplier, $order, $reference);

            return [];
        }

        try {
            $response = $this->send(
                $supplier,
                'POST',
                $path,
                $data,
                $hasKeyHeader ? ['Idempotency-Key' => $order->idempotencyKey()] : [],
                self::ORDER_TIMEOUT_SECONDS,
            );

            $isRefused = $this->isRefused($supplier, $response);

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
     * Whether the supplier has clearly created nothing for this request.
     */
    private function isRefused(string $supplier, Response $response): bool
    {
        if ($supplier !== self::GAMECORE) {
            return $response->clientError() && $response->json('code') !== self::KEY_USED_BEFORE_CODE;
        }

        return match ($response->status()) {
            // Without JSON, the answer comes from something in between.
            400, 401, 403, 404, self::TOO_MANY_REQUESTS => is_array($response->json()),
            409 => $response->json('errorCode') === self::PRICE_CHANGED_CODE,
            503 => in_array($response->json('errorCode'), self::GAMECORE_TRY_AGAIN_CODES, true),
            default => false,
        };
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
            throw new DeliveryPendingException($e->getMessage(), previous: $e, retryAfterSeconds: $e->retryAfterSeconds);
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
            [
                $answer['code'] ?? $answer['errorCode'] ?? $answer['status'] ?? null,
                $answer['error'] ?? $answer['errorMessage'] ?? $answer['message'] ?? null,
            ],
            is_scalar(...),
        ));

        return Str::limit(str_replace((string) config("services.{$supplier}.api_key"), '***', $text), 200);
    }

    /**
     * Never replaces another supplier or another reference. The admin hears about it when the order may be delivered
     * twice: it has another delivery, or somebody was already told that no supplier has it.
     *
     * @param  string|null  $reference  null when the answer was not clear
     * @return bool false when the order already has another delivery
     */
    private function saveOutcome(string $supplier, Order $order, ?string $reference, bool $isReportNext = false): bool
    {
        [$isSaved, $needsAdmin] = DB::transaction(function () use ($supplier, $order, $reference): array {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            // A report that arrives before our answer saves our own reference, because it does not have the real one.
            $known = $fresh->fulfillment_ref === $fresh->fulfillment_request_ref ? null : $fresh->fulfillment_ref;

            // Already saved, for example by another worker.
            if ($reference !== null && $known === $reference) {
                return [true, false];
            }
            if (! in_array($fresh->boundSupplier(), [null, $supplier], true) || ($reference !== null && $known !== null)) {
                return [false, true];
            }

            $isSettled = in_array($fresh->status, [OrderStatus::Completed, OrderStatus::Failed], true);
            $needsAdmin = $fresh->fulfillment_supplier === null
                ? $isSettled || $fresh->status === OrderStatus::ManualReview
                // An admin has settled an unclear order before the supplier accepted it.
                : $isSettled && $reference !== null && $fresh->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR;
            $fresh->fulfillment_supplier = $supplier;
            $fresh->fulfillment_ref = $reference ?? $fresh->fulfillment_ref;
            $fresh->save();

            return [true, $needsAdmin];
        });
        $order->refresh();

        if ($needsAdmin && ! ($isSaved && $isReportNext)) {
            $this->alertLateAcceptance($supplier, $order, $reference ?? $order->fulfillment_request_ref);
        }

        return $isSaved;
    }

    /**
     * The supplier is still working on an order. The admin must hear that when the order was refused at first, or was
     * settled without the supplier. When the order is unclear, the admin should know that. But the message may be lost when
     * the queue was down, so this queues it again, unless the admin has it or it is in the queue.
     */
    public function reportUnderway(string $supplier, Order $order, string $reference): void
    {
        $order->refresh();
        $isUnexpected = match ($order->status) {
            OrderStatus::ManualReview => $order->failure_reason !== FulfillmentService::REASON_DELIVERY_UNCLEAR,
            OrderStatus::Completed => $order->supplier_ref === null,
            OrderStatus::Failed => true,
            default => false,
        };

        if ($isUnexpected) {
            $this->alertLateAcceptance($supplier, $order, $reference);
        } elseif ($order->status === OrderStatus::ManualReview) {
            $this->alerts->failure($order, $this->lateAcceptanceKey($supplier, $order, $reference));
        }
    }

    /**
     * After another failure the admin has read something else again, so that needs an alert of its own.
     */
    private function lateAcceptanceKey(string $supplier, Order $order, ?string $reference): string
    {
        $attempt = $order->fulfillmentAttempts()->where('status', FulfillmentAttemptStatus::Failed)->max('id');

        return "supplier.late_acceptance.{$order->id}.{$supplier}.{$reference}.{$attempt}";
    }

    /**
     * An order that was refused becomes unclear only when the alert is in the queue. Until then its reason shows that the
     * admin has read something else, so the next report sends the alert.
     */
    private function alertLateAcceptance(string $supplier, Order $order, ?string $reference): void
    {
        $details = [
            'order_number' => $order->order_number,
            'reason' => 'This order was settled or has another delivery, but the supplier has it or may have it.',
            'supplier' => $supplier,
            'supplier_ref' => $reference,
        ];
        Log::critical('supplier.late_acceptance', $details);
        $this->alerts->once(
            $order,
            $this->lateAcceptanceKey($supplier, $order, $reference),
            new NotifyAdminJob(AdminAlert::DeliveryUnclear, $details),
        );

        Order::whereKey($order->id)
            ->where('status', OrderStatus::ManualReview)
            ->where('fulfillment_supplier', $supplier)
            ->update(['failure_reason' => FulfillmentService::REASON_DELIVERY_UNCLEAR]);
        $order->refresh();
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
        if (isset(self::AUTHORIZATION_SCHEMES[$supplier])) {
            $headers['Authorization'] = self::AUTHORIZATION_SCHEMES[$supplier].' '.config("services.{$supplier}.api_key");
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

        $code = is_array($answer) ? ($answer['code'] ?? $answer['errorCode'] ?? null) : null;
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

        $isRefusal = isset(self::REFUSAL_STATUSES[$supplier])
            ? is_array($answer) && (in_array($status, self::REFUSAL_STATUSES[$supplier], true) || $code === self::PRICE_CHANGED_CODE)
            : $response->clientError() && $status !== self::TOO_MANY_REQUESTS && ! in_array($code, self::TRY_AGAIN_CODES, true);

        // The customer may already have the goods. That is no refusal, so the claim stays, but another try could deliver them twice.
        if ($isRefusal || $code === GameCoreService::UNCLEAR_CODE) {
            throw new PermanentSupplierException("UNKNOWN: {$problem}.");
        }

        throw new SupplierException(
            "UNKNOWN: {$problem}.",
            retryAfterSeconds: self::retryAfter(is_array($answer) ? $answer : [], $response->header('Retry-After')),
        );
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
