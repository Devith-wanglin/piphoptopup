<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Order;
use App\Services\Payments\Drivers\AbaPayWayDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakesPayWay;
use Tests\TestCase;

/**
 * The expected hashes were calculated without the code of this app: openssl dgst -sha512 -hmac test-payway-key -binary.
 */
class PayWaySignatureTest extends TestCase
{
    use FakesPayWay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePayWay();
        $this->fakePayWay();
        // For the end of the reference.
        Str::createRandomStringsUsing(fn (): string => 'ABC123');
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        parent::tearDown();
    }

    public function test_a_new_payment_is_signed_in_the_documented_order_of_the_fields(): void
    {
        $this->app->make(AbaPayWayDriver::class)->generateQr($this->newOrder());

        $fields = $this->purchaseFields(Http::recorded()->sole()[0]);
        $text = '';
        foreach ([
            'req_time', 'merchant_id', 'tran_id', 'amount', 'items', 'shipping', 'firstname', 'lastname', 'email', 'phone', 'type',
            'payment_option', 'return_url', 'cancel_url', 'continue_success_url', 'return_deeplink', 'currency', 'custom_fields',
            'return_params', 'payout', 'lifetime', 'additional_params', 'google_pay_token', 'skip_success_page',
        ] as $name) {
            $text .= $fields[$name] ?? '';
        }
        $this->assertSame(
            '20300101120000test-merchant2030010112345-abc1230.99purchaseabapay_khqr_deeplink'
            .'aHR0cDovL2xvY2FsaG9zdC9hcGkvd2ViaG9va3MvcGF5d2F5http://localhost/ordersUSD30',
            $text,
        );
        $this->assertSame('1YOWwMTZrTrK22HJ2mfqxvJH4ra6hIqRgVmjju5kUxZ3jd333TvcJYAahmOnMnjTWgF1nTR7M9SN5IdMGJ+cXA==', $fields['hash']);
    }

    public function test_a_check_is_signed_with_the_time_the_merchant_and_the_transaction(): void
    {
        $this->app->make(AbaPayWayDriver::class)->verifyTransaction($this->newOrder()->fill(['payment_ref' => '202501010001-abc123']));

        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'req_time' => '20300101120000',
            'merchant_id' => 'test-merchant',
            'tran_id' => '202501010001-abc123',
            'hash' => 'TDDg/jpxjp0oq0zmFid9t0rUMuMU2ZxmHAqQoGUnjxzcdQSPsRvnWHIJ3t+Rwyu269Uoo7SHXy2E1nTJPE4eAw==',
        ]);
    }

    private function newOrder(): Order
    {
        return new Order([
            'order_number' => 'TKH-20300101-12345',
            'payment_method' => 'aba_khqr',
            'amount_usd' => '0.99',
            'expires_at' => now()->addMinutes(30),
        ]);
    }
}
