<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Order;
use App\Models\Package;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/**
 * AnajakPay with the answers of https://anajakpay.com. The settings are in phpunit.xml.
 */
trait FakesAnajakPay
{
    use RunsLiveCode;

    private const string ANAJAKPAY_URL = 'https://anajakpay.test/api/test-profile/payment-gateway/v1/payments';

    /**
     * 0.99 USD for shop_kh@devb, created on 1 January 2030 at 12:00 UTC and valid for 3 minutes. Made with bakong-khqr
     * 1.0.20 from npm.
     */
    private const string KHQR = '00020101021229160012shop_kh@devb52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304E3DE';

    private function useAnajakPay(): void
    {
        config(['services.bakong.driver' => 'anajakpay', 'services.bakong.account_id' => 'shop_kh@devb']);
        $this->travelTo('2030-01-01 12:00:00');
        Sleep::fake();
    }

    private function fakeAnajakPay(PromiseInterface|ResponseSequence|callable|null $check = null, ?string $qr = self::KHQR): void
    {
        Http::fake([
            self::ANAJAKPAY_URL.'/qr-api' => Http::response(['responseCode' => 0, 'data' => ['qr' => $qr, 'qr_url' => 'https://anajakpay.test/qr.png']]),
            self::ANAJAKPAY_URL.'/check-trans' => $check ?? $this->paymentIs('pending'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function paymentIs(string $status, array $data = ['amount' => '0.99', 'currency' => 'USD']): PromiseInterface
    {
        return Http::response(['responseCode' => 0, 'responseMessage' => 'Success', 'data' => ['status' => $status, ...$data]]);
    }

    /**
     * Needs the trait CreatesOrders.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function anajakPayOrder(string $reference = 'TKH-20250101-0001-abc123', array $attributes = [], ?Package $package = null): Order
    {
        return $this->createOrder([
            'payment_method' => 'anajakpay',
            'payment_ref' => $reference,
            'qr_string' => self::KHQR,
            'expires_at' => now()->addMinutes(3),
            ...$attributes,
        ], $package);
    }

    /**
     * @param  array<string, mixed>  $payload  instead of the usual fields
     */
    private function sendAnajakPayWebhook(array $payload = [], string $secret = 'test-secret'): TestResponse
    {
        $payload = [
            'req_time' => '20300101120030',
            'merchantBakongId' => 'shop_kh@devb',
            'transaction_id' => 'TKH-20250101-0001-abc123',
            'amount' => '0.99',
            'status' => 'SUCCESS',
            'payment_details' => ['bank' => 'ABA'],
            ...$payload,
        ];

        return $this->postJson('/api/webhooks/anajakpay', [
            'hash' => hash('sha256', "{$secret}{$payload['req_time']}{$payload['transaction_id']}{$payload['amount']}{$payload['status']}"),
            ...$payload,
        ]);
    }
}
