<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Order;
use App\Models\Package;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/**
 * ABA PayWay with the answers of its documentation (https://developer.payway.com.kh). The settings are in phpunit.xml.
 */
trait FakesPayWay
{
    use RunsLiveCode;

    private const string PAYWAY_URL = 'https://payway.test/api/payment-gateway/v1/payments';

    private const string PAYWAY_SANDBOX = 'https://checkout-sandbox.payway.test';

    /**
     * 0.99 USD for the merchant 123456 of shop_kh@devb, created on 1 January 2030 at 12:00 UTC and valid for 3 minutes. Made with
     * bakong-khqr 1.0.20 from npm.
     */
    private const string ABA_KHQR = '00020101021230380012shop_kh@devb01061234560208Dev Bank52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304154D';

    private const string ABA_KHQR_OF_3_CENTS = '00020101021230380012shop_kh@devb01061234560208Dev Bank52045999530384054040.035802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-00019934001318934992000000113189349938000063044276';

    private const string ABA_LINK = 'abamobilebank://ababank.com?type=payway&qrcode=00020101021230';

    private function usePayWay(string $bakongDriver = 'anajakpay'): void
    {
        config(['services.bakong.driver' => $bakongDriver]);
        $this->travelTo('2030-01-01 12:00:00');
        Sleep::fake();
    }

    /**
     * At the address of the settings.
     *
     * @param  array<string, mixed>  $purchase  instead of the usual fields of the answer to a new payment
     */
    private function fakePayWay(PromiseInterface|ResponseSequence|callable|null $check = null, array $purchase = []): void
    {
        $url = config('services.payway.base_url').'/api/payment-gateway/v1/payments';

        Http::fake([
            "{$url}/purchase" => Http::response([
                'status' => ['code' => '00', 'message' => 'Success!'],
                'qr_string' => self::ABA_KHQR,
                'abapay_deeplink' => self::ABA_LINK,
                'checkout_qr_url' => 'https://payway.test/qr',
                ...$purchase,
            ]),
            "{$url}/check-transaction-2" => $check ?? $this->payWayPayment('PENDING'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  instead of the usual fields
     */
    private function payWayPayment(string $status, array $data = []): PromiseInterface
    {
        $isPaid = $status === 'APPROVED';

        return Http::response(['status' => ['code' => '00', 'message' => 'Success!'], 'data' => [
            'payment_status_code' => ['APPROVED' => 0, 'PRE-AUTH' => 0, 'PENDING' => 2, 'DECLINED' => 3, 'REFUNDED' => 4, 'CANCELLED' => 7][$status],
            'payment_status' => $status,
            'payment_amount' => $isPaid ? 0.99 : 0,
            'payment_currency' => $isPaid ? 'USD' : '',
            ...$data,
        ]]);
    }

    private function payWayError(int|string $code, string $message = 'Sorry', int $status = 200): PromiseInterface
    {
        return Http::response(['status' => ['code' => $code, 'message' => $message]], $status);
    }

    /**
     * @return array<string, string> the fields of a new payment, which is sent as multipart
     */
    private function purchaseFields(Request $request): array
    {
        return array_column($request->data(), 'contents', 'name');
    }

    /**
     * Needs the trait CreatesOrders.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function abaOrder(string $reference = '202501010001-abc123', array $attributes = [], ?Package $package = null): Order
    {
        return $this->createOrder([
            'payment_method' => 'aba_khqr',
            'payment_ref' => $reference,
            'qr_string' => self::ABA_KHQR,
            'expires_at' => now()->addMinutes(3),
            ...$attributes,
        ], $package);
    }

    /**
     * PayWay signs nothing, so everybody can send this.
     *
     * @param  array<string, mixed>  $payload  instead of the usual fields
     */
    private function sendPayWayWebhook(array $payload = []): TestResponse
    {
        return $this->postJson('/api/webhooks/payway', ['tran_id' => '202501010001-abc123', 'apv' => '123456', 'status' => '0', ...$payload]);
    }
}
