<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentMethod;
use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentRateLimitedException;
use App\Exceptions\UnreadablePaymentException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * AnajakPay (KHQRPay) creates the KHQR and finds its payment. The money goes to the bank account that is connected to our
 * profile there. See https://anajakpay.com/llms.txt and Docs/API-CONTRACT.md, section 4.4.
 */
class AnajakPayDriver implements PaymentInterface
{
    private const string CURRENCY = 'USD';

    /**
     * ABA Pay ("KHQRcc") has its own addresses. The fields and hashes are the same.
     */
    private const array ABA_PATHS = ['qr-api' => 'qr-api-khqrcc', 'check-trans' => 'check-transv2-khqrcc'];

    /**
     * How long a QR can be paid when it does not say so itself.
     */
    private const int QR_SECONDS = 180;

    private const int TIMEOUT_SECONDS_FOR_CUSTOMERS = 3;

    /**
     * AnajakPay allows 50 requests a minute for our whole account: new QRs and checks, ABA Pay and Bakong KHQR together.
     * The checks stop earlier, and those that no customer waits for first, so that there is always room for a new order.
     */
    private const int REQUESTS_PER_MINUTE = 50;

    private const int REQUESTS_BEFORE_CUSTOMER_CHECKS_STOP = 40;

    private const int REQUESTS_BEFORE_BACKGROUND_CHECKS_STOP = 20;

    private const string LIMIT_KEY = 'anajakpay.requests';

    private const string BLOCKED_KEY = 'anajakpay.blocked';

    private const int MAX_BLOCKED_SECONDS = 3600;

    /**
     * Waiting time before the second and the third try.
     */
    private const array RETRY_MILLISECONDS = [500, 1500];

    /**
     * The status of a payment, or the message "Transaction Not Found".
     */
    private const string UNPAID = '/pending|failed|expired|not found/i';

    public function __construct(private readonly KhqrGenerator $khqr) {}

    public function generateQr(Order $order): array
    {
        // Order numbers start again in another database. A number that was already paid there must not count as paid here.
        $reference = $order->order_number.'-'.Str::lower(Str::random(6));
        $amount = number_format((float) $order->amount_usd, 2, '.', '');

        ['data' => $data, 'refusal' => $refusal] = $this->post($order, 'qr-api', [
            'transaction_id' => $reference,
            'amount' => $amount,
            'success_url' => rtrim((string) config('app.url'), '/').'/api/webhooks/anajakpay',
            'remark' => $order->order_number,
        ], self::REQUESTS_PER_MINUTE, $this->isAba($order) ? [] : ['currency' => self::CURRENCY]);

        if ($refusal !== null) {
            throw new RuntimeException("AnajakPay created no QR: {$refusal}");
        }

        $qrString = (string) ($data['qr'] ?? '');

        return [
            'qr_string' => $qrString,
            // Our page draws the QR from the text, which was checked. Nobody has checked the picture of the gateway.
            'qr_image_url' => null,
            'reference' => $reference,
            'expires_at' => $this->checkQr($order, $qrString, $amount)->min($order->expires_at),
        ];
    }

    /**
     * @throws PaymentGatewayException when no other order can be checked right now either
     */
    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        ['data' => $payment, 'refusal' => $refusal] = $this->post(
            $order,
            'check-trans',
            ['transaction_id' => (string) $order->payment_ref],
            $isCustomerWaiting ? self::REQUESTS_BEFORE_CUSTOMER_CHECKS_STOP : self::REQUESTS_BEFORE_BACKGROUND_CHECKS_STOP,
            timeout: $isCustomerWaiting ? self::TIMEOUT_SECONDS_FOR_CUSTOMERS : null,
            retries: $isCustomerWaiting ? [] : self::RETRY_MILLISECONDS,
        );
        $status = $refusal ?? (string) ($payment['status'] ?? '');
        $amount = $payment['amount'] ?? null;
        $currency = strtoupper((string) ($payment['currency'] ?? '')) ?: self::CURRENCY;

        if (strcasecmp($status, 'success') === 0
            && is_numeric($amount) && $amount > 0
            && in_array($currency, PaymentConfirmationService::CURRENCIES, true)) {
            Log::info('anajakpay.check.paid', ['reference' => $order->payment_ref, 'amount' => $amount]);

            return [
                'found' => true,
                'external_ref' => $order->payment_ref,
                'amount' => (string) $amount,
                'currency' => $currency,
                // The gateway takes one payment per transaction ID, and names no hash of the bank.
                'transaction_hash' => $order->payment_ref,
                // It does not say when the customer paid. A QR expires, so we take it as paid in time.
                'paid_at' => now()->min($order->expires_at),
                'raw' => $payment,
            ];
        }

        if (preg_match(self::UNPAID, $status) === 1) {
            return [
                'found' => false,
                'external_ref' => null,
                'amount' => null,
                'currency' => null,
                'transaction_hash' => null,
                'paid_at' => null,
                'raw' => $payment,
            ];
        }

        throw new UnreadablePaymentException(sprintf(
            'AnajakPay gave an unexpected answer about %s: "%s", amount %s %s.',
            $order->payment_ref,
            $status,
            json_encode($amount),
            $currency,
        ));
    }

    /**
     * hash = sha256(secret + req_time + transaction_id + amount + status)
     *
     * @param  array<string, mixed>  $payload
     */
    public function isSignedWebhook(array $payload): bool
    {
        // With an empty secret, everybody could calculate the hash.
        $secrets = array_unique(array_filter([
            config('services.anajakpay.secret_key'),
            config('services.anajakpay.aba_secret_key'),
        ]));
        $fields = [$payload['req_time'] ?? null, $payload['transaction_id'] ?? null, $payload['amount'] ?? null, $payload['status'] ?? null];
        $hash = $payload['hash'] ?? null;

        if (! is_string($hash) || count(array_filter($fields, is_scalar(...))) !== count($fields)) {
            return false;
        }

        [$time, $reference, $amount, $status] = $fields;

        // As a JSON number, 12.50 arrives as 12.5. The documentation does not say which of the two is in the hash.
        $amounts = [(string) $amount, number_format((float) $amount, 2, '.', '')];
        $statuses = [(string) $status, strtoupper((string) $status)];

        foreach (Arr::crossJoin($secrets, $amounts, $statuses) as [$secret, $writtenAmount, $writtenStatus]) {
            if (hash_equals(hash('sha256', $secret.$time.$reference.$writtenAmount.$writtenStatus), strtolower($hash))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The customer sends money to whatever is in this QR, so it must be our account and the price of the order.
     *
     * @return CarbonInterface when the QR expires
     */
    private function checkQr(Order $order, string $qrString, string $amount): CarbonInterface
    {
        $qr = $this->khqr->read($qrString);
        $isAba = $this->isAba($order);
        $account = (string) config($isAba ? 'services.anajakpay.aba_account_id' : 'services.bakong.account_id');

        if (strcasecmp((string) $qr['account_id'], $account) !== 0) {
            $setting = $isAba ? 'ANAJAKPAY_ABA_ACCOUNT_ID' : 'BAKONG_ACCOUNT_ID';

            throw new RuntimeException("The QR of AnajakPay pays into \"{$qr['account_id']}\", but {$setting} is another account.");
        }

        if ($isAba && (string) $qr['merchant_id'] !== (string) config('services.anajakpay.aba_merchant_id')) {
            throw new RuntimeException("The QR of AnajakPay pays the merchant \"{$qr['merchant_id']}\" of \"{$account}\", but ANAJAKPAY_ABA_MERCHANT_ID is another one.");
        }

        if ($qr['currency'] !== self::CURRENCY || (float) $qr['amount'] !== (float) $amount) {
            throw new RuntimeException("The QR of AnajakPay asks for {$qr['amount']} {$qr['currency']} instead of {$amount} ".self::CURRENCY.'.');
        }

        $expiresAt = $qr['expires_at'] ?? now()->addSeconds(self::QR_SECONDS);

        if ($expiresAt->isPast()) {
            throw new RuntimeException("The QR of AnajakPay has expired at {$expiresAt->toIso8601String()}. Check the clock of this server.");
        }

        // One payment would pay for both orders.
        if (! Cache::add('anajakpay.qr.'.md5($qrString), true, now()->addDay())) {
            throw new RuntimeException('AnajakPay gave us the QR of another order.');
        }

        return $expiresAt;
    }

    private function isAba(Order $order): bool
    {
        return $order->payment_method === PaymentMethod::AbaKhqr->value;
    }

    /**
     * @throws PaymentGatewayException
     */
    private function takeRequest(int $limit): void
    {
        if (Cache::has(self::BLOCKED_KEY)) {
            throw new PaymentGatewayException('AnajakPay has answered with status 429 and wants no requests for a while.');
        }

        if (RateLimiter::tooManyAttempts(self::LIMIT_KEY, $limit)) {
            throw new PaymentRateLimitedException("{$limit} of the ".self::REQUESTS_PER_MINUTE.' requests to AnajakPay in this minute are used up.');
        }

        RateLimiter::hit(self::LIMIT_KEY);
    }

    /**
     * @param  array<string, string>  $signed  in the order of the hash: sha1(secret + the values)
     * @param  int  $limit  no request is sent after so many others in the same minute
     * @param  array<string, string>  $unsigned
     * @param  list<int>  $retries
     * @return array{data: array<string, mixed>, refusal: string|null} refusal is a message about this one transaction
     *
     * @throws PaymentGatewayException when every other request would fail too
     */
    private function post(
        Order $order,
        string $path,
        array $signed,
        int $limit,
        array $unsigned = [],
        ?int $timeout = null,
        array $retries = [],
    ): array {
        $isAba = $this->isAba($order);
        $path = $isAba ? self::ABA_PATHS[$path] : $path;
        $url = rtrim($this->setting('base_url'), '/')."/api/{$this->setting($isAba ? 'aba_profile_id' : 'api_key')}/payment-gateway/v1/payments";
        $hash = sha1($this->setting($isAba ? 'aba_secret_key' : 'secret_key').implode('', $signed));
        $this->takeRequest($limit);

        try {
            $response = Http::baseUrl($url)
                ->asForm()
                ->acceptJson()
                ->timeout($timeout ?? config('services.anajakpay.timeout'))
                ->retry($retries, when: $this->isTemporary(...), throw: false)
                ->post($path, [...$signed, ...$unsigned, 'hash' => $hash]);
        } catch (Throwable $e) {
            // Without the original exception, because its message has the address, and the key is a part of the address.
            throw new PaymentGatewayException('AnajakPay could not be reached. '.$this->withoutKeys($e->getMessage()));
        }

        if ($response->status() === 429) {
            $seconds = min((int) $response->header('Retry-After') ?: 60, self::MAX_BLOCKED_SECONDS);
            Cache::put(self::BLOCKED_KEY, true, $seconds);
            Log::warning('anajakpay.rate_limited', ['seconds' => $seconds]);
        }

        if ($response->serverError() || $response->status() === 429) {
            throw new PaymentGatewayException("AnajakPay answered with status {$response->status()}.");
        }

        $answer = (array) $response->json();
        $message = Str::limit($this->withoutKeys((string) ($answer['responseMessage'] ?? '')), 200);
        $isRefused = (string) ($answer['responseCode'] ?? '') !== '0';

        // "Transaction Not Found" is about one order. Everything else, such as "Merchant Profile Not Found", is about our keys.
        if ($isRefused && stripos($message, 'transaction') === false) {
            Log::critical('anajakpay.access_denied', ['path' => $path, 'status' => $response->status(), 'message' => $message]);

            throw new PaymentAccessDeniedException("AnajakPay refused the request with status {$response->status()}: {$message}");
        }

        return ['data' => (array) ($answer['data'] ?? []), 'refusal' => $isRefused ? $message : null];
    }

    private function withoutKeys(string $text): string
    {
        $keys = Arr::only(config('services.anajakpay'), ['api_key', 'secret_key', 'aba_profile_id', 'aba_secret_key']);

        return str_replace(array_filter($keys), '***', $text);
    }

    private function isTemporary(?Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e->response ?? null)?->serverError() === true;
    }

    private function setting(string $name): string
    {
        $value = (string) config("services.anajakpay.{$name}");

        return $value !== '' ? $value : throw new RuntimeException('ANAJAKPAY_'.strtoupper($name).' is not set.');
    }
}
