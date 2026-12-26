<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentAccessDeniedException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\UnreadablePaymentException;
use App\Interfaces\PaymentInterface;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Bakong Open API v1 of the National Bank of Cambodia, see https://api-bakong.nbc.gov.kh/document.
 */
class RealBakongDriver implements PaymentInterface
{
    private const int TIMEOUT_SECONDS = 10;

    private const int TIMEOUT_SECONDS_FOR_CUSTOMERS = 3;

    /**
     * Waiting time before the second and the third try.
     */
    private const array RETRY_MILLISECONDS = [500, 1500];

    private const int ERROR_NOT_FOUND = 1;

    private const int ERROR_TRANSACTION_FAILED = 3;

    private const int ERROR_UNAUTHORIZED = 6;

    public function __construct(private readonly KhqrGenerator $khqr) {}

    /**
     * The QR is built here without a request, because the Open API has no endpoint for it.
     */
    public function generateQr(Order $order): array
    {
        // Without a token the payment could never be found, so no customer may get a QR.
        $this->token();

        return [
            'qr_string' => $this->khqr->dynamicKhr(
                accountId: (string) config('services.bakong.account_id'),
                merchantName: (string) config('services.bakong.merchant_name'),
                merchantCity: (string) config('services.bakong.merchant_city'),
                amountKhr: $order->amount_khr,
                billNumber: $order->order_number,
                createdAt: now(),
                expiresAt: $order->expires_at,
            ),
            'qr_image_url' => null,
            'reference' => $order->order_number,
            'expires_at' => $order->expires_at,
        ];
    }

    /**
     * @throws PaymentGatewayException when no other order can be checked right now either
     */
    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array
    {
        $md5Hash = md5((string) $order->qr_string);
        $response = $this->post('/v1/check_transaction_by_md5', ['md5' => $md5Hash], $isCustomerWaiting);
        $errorCode = $response->json('errorCode');

        if ($response->json('responseCode') === 0) {
            return $this->found($md5Hash, $response);
        }

        // A failed transaction moved no money, so for us it is the same as no payment.
        if (in_array($errorCode, [self::ERROR_NOT_FOUND, self::ERROR_TRANSACTION_FAILED], true)) {
            Log::debug('bakong.check.not_paid', ['md5' => $md5Hash, 'error_code' => $errorCode]);

            return [
                'found' => false,
                'external_ref' => null,
                'amount' => null,
                'currency' => null,
                'transaction_hash' => null,
                'paid_at' => null,
                'raw' => (array) $response->json(),
            ];
        }

        throw new UnreadablePaymentException(sprintf(
            'Bakong gave an unexpected answer: status %d, error code %s.',
            $response->status(),
            json_encode($errorCode),
        ));
    }

    /**
     * @return array{found: true, external_ref: string|null, amount: string, currency: string, transaction_hash: string, paid_at: CarbonInterface|null, raw: array<string, mixed>}
     */
    private function found(string $md5Hash, Response $response): array
    {
        $data = $response->json('data');

        if (! is_array($data) || ! isset($data['hash'], $data['amount'], $data['currency'])) {
            throw new UnreadablePaymentException('Bakong reported a payment without a hash, an amount or a currency.');
        }

        Log::info('bakong.check.paid', [
            'md5' => $md5Hash,
            'transaction_hash' => $data['hash'],
            'amount' => $data['amount'],
            'currency' => $data['currency'],
        ]);

        return [
            'found' => true,
            'external_ref' => $data['externalRef'] ?? null,
            'amount' => (string) $data['amount'],
            'currency' => (string) $data['currency'],
            'transaction_hash' => (string) $data['hash'],
            'paid_at' => is_numeric($data['createdDateMs'] ?? null) ? Date::createFromTimestampMs($data['createdDateMs']) : null,
            'raw' => $data,
        ];
    }

    /**
     * @param  array<string, string>  $body
     *
     * @throws PaymentGatewayException
     */
    private function post(string $path, array $body, bool $isCustomerWaiting): Response
    {
        try {
            $response = Http::baseUrl((string) config('services.bakong.api_url'))
                ->withToken($this->token())
                ->acceptJson()
                ->timeout($isCustomerWaiting ? self::TIMEOUT_SECONDS_FOR_CUSTOMERS : self::TIMEOUT_SECONDS)
                ->retry($isCustomerWaiting ? [] : self::RETRY_MILLISECONDS, when: $this->isTemporary(...), throw: false)
                ->post($path, $body);
        } catch (ConnectionException $e) {
            throw new PaymentGatewayException('Bakong could not be reached.', previous: $e);
        }

        // The answer is logged without the request headers, because they contain the token.
        if (in_array($response->status(), [401, 403], true) || $response->json('errorCode') === self::ERROR_UNAUTHORIZED) {
            Log::critical('bakong.access_denied', ['path' => $path, 'status' => $response->status()]);

            throw new PaymentAccessDeniedException("Bakong rejected the token or the server address with status {$response->status()}.");
        }

        if ($response->serverError() || $response->status() === 429) {
            throw new PaymentGatewayException("Bakong answered with status {$response->status()}. {$response->json('responseMessage')}");
        }

        return $response;
    }

    private function isTemporary(Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e->response ?? null)?->serverError() === true;
    }

    private function token(): string
    {
        $token = (string) config('services.bakong.token');

        return $token !== '' ? $token : throw new RuntimeException('BAKONG_TOKEN is not set.');
    }
}
