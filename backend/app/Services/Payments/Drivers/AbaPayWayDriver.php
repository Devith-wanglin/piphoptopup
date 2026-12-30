<?php

declare(strict_types=1);

namespace App\Services\Payments\Drivers;

use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\UnreadablePaymentException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use App\Services\Payment\KhqrGenerator;
use App\Services\Payment\PaymentConfirmationService;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * ABA Pay, directly from ABA PayWay. The customer scans the KHQR, or opens the ABA app with a link. The money goes to the
 * account of our merchant profile there. See https://developer.payway.com.kh.
 */
class AbaPayWayDriver implements PaymentInterface
{
    private const string CURRENCY = 'USD';

    /**
     * "abapay_khqr" answers with an HTML page. Only this option answers with JSON: the text of the QR and the link to the app.
     */
    private const string PAYMENT_OPTION = 'abapay_khqr_deeplink';

    /**
     * PayWay refuses less. When we send nothing, customers can pay for 30 days.
     */
    private const int MIN_LIFETIME_MINUTES = 3;

    private const int TIMEOUT_SECONDS = 10;

    private const int TIMEOUT_SECONDS_FOR_CUSTOMERS = 3;

    /**
     * Waiting time before the second and the third try.
     */
    private const array RETRY_MILLISECONDS = [500, 1500];

    private const string SUCCESS = '0';

    /**
     * Wrong hash, domain or return URL not in the whitelist, payment option not enabled, invalid merchant profile. The two
     * endpoints have different codes for the same problems.
     */
    private const array PURCHASE_ACCESS_CODES = ['1', '6', '23', '26', '81'];

    private const array CHECK_ACCESS_CODES = ['5', '8'];

    private const string CHECK_NOT_FOUND = '6';

    /**
     * Internal error, too many requests, maintenance.
     */
    private const array GATEWAY_CODES = ['11', '429', '503'];

    /**
     * Only for an answer without payment_status, because PRE-AUTH has the code 0 too.
     */
    private const array STATUS_BY_CODE = [0 => 'APPROVED', 2 => 'PENDING', 3 => 'DECLINED', 4 => 'REFUNDED', 7 => 'CANCELLED'];

    private const array UNPAID = ['PENDING', 'DECLINED', 'CANCELLED'];

    public function __construct(private readonly KhqrGenerator $khqr) {}

    /**
     * The sandbox reports orders as paid without real money.
     */
    public static function isSandbox(): bool
    {
        return stripos((string) config('services.payway.base_url'), 'sandbox') !== false;
    }

    public function generateQr(Order $order): array
    {
        $reference = $this->newReference($order);
        $amount = number_format((float) $order->amount_usd, 2, '.', '');

        // Never tried again: PayWay could have the first one, and refuses a reference that it already knows.
        ['code' => $code, 'message' => $message, 'answer' => $answer] = $this->post(
            Http::asMultipart()->timeout(self::TIMEOUT_SECONDS),
            'purchase',
            [
                'req_time' => $this->requestTime(),
                'merchant_id' => $this->setting('merchant_id'),
                'tran_id' => $reference,
                'amount' => $amount,
                'type' => 'purchase',
                'payment_option' => self::PAYMENT_OPTION,
                'return_url' => base64_encode($this->setting('callback_url')),
                'continue_success_url' => (string) config('services.payway.success_url'),
                'currency' => self::CURRENCY,
                'lifetime' => (string) max(self::MIN_LIFETIME_MINUTES, (int) now()->diffInMinutes($order->expires_at)),
            ],
            self::PURCHASE_ACCESS_CODES,
        );

        if ($code !== self::SUCCESS) {
            throw new RuntimeException("PayWay created no QR: {$message}.");
        }

        $qrString = (string) ($answer['qr_string'] ?? $answer['qrString'] ?? '');

        return [
            'qr_string' => $qrString,
            // Our page draws the QR from the text, which was checked.
            'qr_image_url' => null,
            'deeplink_url' => $this->safeLink($answer['abapay_deeplink'] ?? null),
            'reference' => $reference,
            'expires_at' => $this->checkQr($qrString, $amount, $order->expires_at),
        ];
    }

    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        ['code' => $code, 'message' => $message, 'answer' => $answer] = $this->post(
            Http::asJson()
                ->timeout($isCustomerWaiting ? self::TIMEOUT_SECONDS_FOR_CUSTOMERS : self::TIMEOUT_SECONDS)
                ->retry($isCustomerWaiting ? [] : self::RETRY_MILLISECONDS, when: $this->isTemporary(...), throw: false),
            'check-transaction-2',
            [
                'req_time' => $this->requestTime(),
                'merchant_id' => $this->setting('merchant_id'),
                'tran_id' => (string) $order->payment_ref,
            ],
            self::CHECK_ACCESS_CODES,
        );
        $payment = (array) ($answer['data'] ?? []);
        $status = $code === self::SUCCESS ? $this->statusOf($payment) : $message;
        $amount = $payment['payment_amount'] ?? null;
        $currency = $payment['payment_currency'] ?? null;

        if ($status === 'APPROVED'
            && is_numeric($amount) && $amount > 0
            && in_array($currency, PaymentConfirmationService::CURRENCIES, true)) {
            Log::info('payway.check.paid', ['reference' => $order->payment_ref, 'amount' => $amount, 'currency' => $currency]);

            return [
                'found' => true,
                'external_ref' => $order->payment_ref,
                'amount' => (string) $amount,
                'currency' => $currency,
                // One transaction is paid once, and PayWay names no hash of the bank.
                'transaction_hash' => $order->payment_ref,
                // The documentation does not say which timezone transaction_date has. PayWay takes no money after the lifetime,
                // so we take it as paid in time.
                'paid_at' => now()->min($order->expires_at),
                // BakongService::isPaidInPayWaySandbox() reads "sandbox", because the settings can change before the delivery.
                'raw' => [...$payment, 'sandbox' => self::isSandbox()],
            ];
        }

        if ($code === self::CHECK_NOT_FOUND || in_array($status, self::UNPAID, true)) {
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

        // Also a refund, and PRE-AUTH, which only holds the money.
        throw new UnreadablePaymentException(sprintf(
            'PayWay gave an unexpected answer about %s: "%s", amount %s %s.',
            $order->payment_ref,
            $status,
            json_encode($amount),
            json_encode($currency),
        ));
    }

    /**
     * PayWay takes at most 20 characters, so only the digits of the order number fit. Order numbers start again in another
     * database. A number that was already paid there must not count as paid here.
     */
    private function newReference(Order $order): string
    {
        // The order of payments:check-gateway has no digits.
        $digits = preg_replace('/\D/', '', $order->order_number) ?: now()->utc()->format('ymdHis');

        return substr($digits, -13).'-'.Str::lower(Str::random(6));
    }

    private function requestTime(): string
    {
        return now()->utc()->format('YmdHis');
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function statusOf(array $payment): string
    {
        $status = $payment['payment_status'] ?? null;
        $code = $payment['payment_status_code'] ?? null;

        return match (true) {
            is_string($status) => strtoupper($status),
            // Not every type: as an array key, false is 0 too.
            $status === null && (is_int($code) || is_string($code)) => self::STATUS_BY_CODE[$code] ?? "payment_status_code {$code}",
            default => 'no status',
        };
    }

    /**
     * The customer page makes a link of it, so "javascript:" must never get through.
     */
    private function safeLink(mixed $link): ?string
    {
        return is_string($link) && Str::startsWith($link, ['abamobilebank://', 'https://']) ? $link : null;
    }

    /**
     * The customer sends money to whatever is in this QR, so it must be the price of the order.
     *
     * @return CarbonInterface until when the customer can pay
     */
    private function checkQr(string $qrString, string $amount, CarbonInterface $orderExpiresAt): CarbonInterface
    {
        $qr = $this->khqr->read($qrString);

        if ($qr['currency'] !== self::CURRENCY || (float) $qr['amount'] !== (float) $amount) {
            throw new RuntimeException("The QR of PayWay asks for {$qr['amount']} {$qr['currency']} instead of {$amount} ".self::CURRENCY.'.');
        }

        $expiresAt = $orderExpiresAt->min($qr['expires_at'] ?? $orderExpiresAt);

        if ($expiresAt->isPast()) {
            throw new RuntimeException("The QR of PayWay has expired at {$expiresAt->toIso8601String()}. Check the clock of this server.");
        }

        // One payment would pay for both orders.
        if (! Cache::add('payway.qr.'.md5($qrString), true, now()->addDay())) {
            throw new RuntimeException('PayWay gave us the QR of another order.');
        }

        return $expiresAt;
    }

    /**
     * @param  array<string, string>  $signed  in the order of the hash. A field that is not sent counts as empty there
     * @param  list<string>  $accessCodes  the errors about our key, our domain or our profile
     * @return array{code: string, message: string, answer: array<string, mixed>}
     *
     * @throws PaymentGatewayException when every other request would fail too
     */
    private function post(PendingRequest $http, string $path, array $signed, array $accessCodes): array
    {
        $url = rtrim($this->setting('base_url'), '/')."/api/payment-gateway/v1/payments/{$path}";
        $hash = base64_encode(hash_hmac('sha512', implode('', $signed), $this->setting('api_key'), true));

        try {
            $response = $http->acceptJson()->post($url, [...$signed, 'hash' => $hash]);
        } catch (Throwable $e) {
            throw new PaymentGatewayException('PayWay could not be reached. '.$this->withoutKey($e->getMessage()));
        }

        if ($response->serverError() || $response->status() === 429) {
            throw new PaymentGatewayException("PayWay answered with status {$response->status()}.");
        }

        $answer = $response->json();
        $code = data_get($answer, 'status.code');
        // Success is "00" or 0, and errors are numbers. An answer without a code is not a success.
        $code = is_numeric($code) ? (string) (int) $code : 'none';
        $message = data_get($answer, 'status.message');
        $message = (is_string($message) ? Str::limit($this->withoutKey($message), 200) : 'no message')." (code {$code})";

        if ($response->unauthorized() || in_array($code, ['401', ...$accessCodes], true)) {
            Log::critical('payway.access_denied', ['path' => $path, 'status' => $response->status(), 'message' => $message]);

            throw new PaymentAccessDeniedException("PayWay refused the request with status {$response->status()}: {$message}.");
        }

        if (! is_array($answer)) {
            throw new PaymentGatewayException("PayWay answered with status {$response->status()}, but not with JSON.");
        }

        if (in_array($code, self::GATEWAY_CODES, true)) {
            throw new PaymentGatewayException("PayWay cannot answer now: {$message}.");
        }

        return ['code' => $code, 'message' => $message, 'answer' => $answer];
    }

    private function withoutKey(string $text): string
    {
        return str_replace($this->setting('api_key'), '***', $text);
    }

    private function isTemporary(?Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e->response ?? null)?->serverError() === true;
    }

    private function setting(string $name): string
    {
        $value = (string) config("services.payway.{$name}");

        return $value !== '' ? $value : throw new RuntimeException('PAYWAY_'.strtoupper($name).' is not set.');
    }
}
