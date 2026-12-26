<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
     * How long a QR can be paid when it does not say so itself.
     */
    private const int QR_SECONDS = 180;

    private const int TIMEOUT_SECONDS_FOR_CUSTOMERS = 3;

    /**
     * Waiting time before the second and the third try.
     */
    private const array RETRY_MILLISECONDS = [500, 1500];

    private const array UNPAID = ['pending', 'failed', 'expired'];

    private const string UNKNOWN_TRANSACTION = 'Transaction Not Found';

    public function __construct(private readonly KhqrGenerator $khqr) {}

    public function generateQr(Order $order): array
    {
        // Order numbers start again in another database. A number that was already paid there must not count as paid here.
        $reference = $order->order_number.'-'.Str::lower(Str::random(6));
        $amount = number_format((float) $order->amount_usd, 2, '.', '');

        $answer = $this->post('qr-api', [
            'transaction_id' => $reference,
            'amount' => $amount,
            'success_url' => rtrim((string) config('app.url'), '/').'/api/webhooks/anajakpay',
            'remark' => $order->order_number,
        ], ['currency' => self::CURRENCY]);

        $qrString = (string) ($answer['data']['qr'] ?? '');

        return [
            'qr_string' => $qrString,
            // Our page draws the QR from the text, which was checked. Nobody has checked the picture of the gateway.
            'qr_image_url' => null,
            'reference' => $reference,
            'expires_at' => $this->checkQr($qrString, $amount)->min($order->expires_at),
        ];
    }

    /**
     * @throws PaymentGatewayException when no other order can be checked right now either
     */
    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        $answer = $this->post(
            'check-trans',
            ['transaction_id' => (string) $order->payment_ref],
            timeout: $isCustomerWaiting ? self::TIMEOUT_SECONDS_FOR_CUSTOMERS : null,
            retries: $isCustomerWaiting ? [] : self::RETRY_MILLISECONDS,
        );
        $payment = (array) ($answer['data'] ?? []);
        $status = strtolower((string) ($payment['status'] ?? ''));
        $isUnknown = (string) $answer['responseCode'] !== '0';

        if ($status === 'success' && is_numeric($payment['amount'] ?? null)) {
            Log::info('anajakpay.check.paid', ['reference' => $order->payment_ref, 'amount' => $payment['amount']]);

            return [
                'found' => true,
                'external_ref' => $order->payment_ref,
                'amount' => (string) $payment['amount'],
                'currency' => strtoupper((string) ($payment['currency'] ?? '')) ?: self::CURRENCY,
                // The gateway takes one payment per transaction ID, and names no hash of the bank.
                'transaction_hash' => $order->payment_ref,
                // It does not say when the customer paid. Its QR cannot be paid after the expiry, so it was before.
                'paid_at' => now()->min($order->expires_at),
                'raw' => $payment,
            ];
        }

        if ($isUnknown || in_array($status, self::UNPAID, true)) {
            return [
                'found' => false,
                'external_ref' => null,
                'amount' => null,
                'currency' => null,
                'transaction_hash' => null,
                'paid_at' => null,
                'raw' => $answer,
            ];
        }

        throw new RuntimeException(sprintf(
            'AnajakPay gave an unexpected answer about %s: status "%s", amount %s.',
            $order->payment_ref,
            $status,
            json_encode($payment['amount'] ?? null),
        ));
    }

    /**
     * hash = sha256(secret + req_time + transaction_id + amount + status)
     *
     * @param  array<string, mixed>  $payload
     */
    public function isSignedWebhook(array $payload): bool
    {
        $secret = (string) config('services.anajakpay.secret_key');
        $fields = [$payload['req_time'] ?? null, $payload['transaction_id'] ?? null, $payload['amount'] ?? null, $payload['status'] ?? null];
        $hash = $payload['hash'] ?? null;

        // With an empty secret, everybody could calculate the hash.
        if ($secret === '' || ! is_string($hash) || count(array_filter($fields, is_scalar(...))) !== count($fields)) {
            return false;
        }

        [$time, $reference, $amount, $status] = $fields;

        // As a JSON number, 12.50 arrives as 12.5, and the documentation does not say which of the two is in the hash.
        foreach ([(string) $amount, number_format((float) $amount, 2, '.', '')] as $writtenAmount) {
            if (hash_equals(hash('sha256', $secret.$time.$reference.$writtenAmount.$status), strtolower($hash))) {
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
    private function checkQr(string $qrString, string $amount): CarbonInterface
    {
        $qr = $this->khqr->read($qrString);

        if (strcasecmp((string) $qr['account_id'], (string) config('services.bakong.account_id')) !== 0) {
            throw new RuntimeException("The QR of AnajakPay pays into \"{$qr['account_id']}\", but BAKONG_ACCOUNT_ID is another account.");
        }

        if ($qr['currency'] !== self::CURRENCY || (float) $qr['amount'] !== (float) $amount) {
            throw new RuntimeException("The QR of AnajakPay asks for {$qr['amount']} {$qr['currency']} instead of {$amount} ".self::CURRENCY.'.');
        }

        return $qr['expires_at'] ?? now()->addSeconds(self::QR_SECONDS);
    }

    /**
     * @param  array<string, string>  $signed  in the order of the hash: sha1(secret + the values)
     * @param  array<string, string>  $unsigned
     * @param  list<int>  $retries
     * @return array<string, mixed> the answer, which is a success or says that the transaction is unknown
     *
     * @throws PaymentGatewayException
     */
    private function post(string $path, array $signed, array $unsigned = [], ?int $timeout = null, array $retries = []): array
    {
        $profile = $this->setting('api_key');
        $hash = sha1($this->setting('secret_key').implode('', $signed));

        try {
            $response = Http::baseUrl(rtrim($this->setting('base_url'), '/')."/api/{$profile}/payment-gateway/v1/payments")
                ->asForm()
                ->acceptJson()
                ->timeout($timeout ?? config('services.anajakpay.timeout'))
                ->retry($retries, when: $this->isTemporary(...), throw: false)
                ->post($path, [...$signed, ...$unsigned, 'hash' => $hash]);
        } catch (ConnectionException $e) {
            // Without the original exception, because its message has the address, and the key is a part of the address.
            throw new PaymentGatewayException('AnajakPay could not be reached. '.str_replace($profile, '***', $e->getMessage()));
        }

        if ($response->serverError() || $response->status() === 429) {
            throw new PaymentGatewayException("AnajakPay answered with status {$response->status()}.");
        }

        $answer = (array) $response->json();
        $message = Str::limit((string) ($answer['responseMessage'] ?? ''), 200);

        if ((string) ($answer['responseCode'] ?? '') !== '0' && strcasecmp($message, self::UNKNOWN_TRANSACTION) !== 0) {
            Log::critical('anajakpay.access_denied', ['path' => $path, 'status' => $response->status(), 'message' => $message]);

            throw new PaymentAccessDeniedException("AnajakPay refused the request with status {$response->status()}: {$message}");
        }

        return $answer;
    }

    private function isTemporary(Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e->response ?? null)?->serverError() === true;
    }

    private function setting(string $name): string
    {
        $value = (string) config("services.anajakpay.{$name}");

        return $value !== '' ? $value : throw new RuntimeException('ANAJAKPAY_'.strtoupper($name).' is not set.');
    }
}
