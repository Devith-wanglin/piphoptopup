<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\FulfillmentAttemptStatus;
use App\Enums\MappingState;
use App\Enums\OrderStatus;
use App\Enums\SyncRunStatus;
use App\Jobs\FulfillOrderJob;
use App\Models\AdminAuditLog;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierRoutingDecision;
use App\Models\SupplierSyncRun;
use App\Models\User;
use App\Services\Inventory\SupplierRoutingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsRouting;
use Tests\Support\CreatesOrders;
use Tests\Support\FakesLimblox;
use Tests\Support\FakesTopix;
use Tests\TestCase;

class SupplierRoutingTest extends TestCase
{
    use BuildsRouting, CreatesOrders, FakesLimblox, FakesTopix, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-29 12:00:00');
        $this->admin = User::where('role', 'admin')->firstOrFail();
        config(['inventory.routing.enabled' => true]);
        $this->useTopix();
    }

    private function asOwner(string $token): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
    }

    private function robuxPackage(string $price = '1.20'): Package
    {
        return $this->topixPackage('robux_viaid:100', $price);
    }

    /**
     * @return list<Request>
     */
    private function requestsTo(string $path): array
    {
        return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $path))
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    private function candidatesFor(int $orderId, ?string $token = null): TestResponse
    {
        $token ??= $this->tokenFor($this->routingOwner());
        $this->asOwner($token);

        return $this->getJson("/api/admin/orders/{$orderId}/routing-candidates");
    }

    private function decide(int $orderId, array $body, ?string $token = null): TestResponse
    {
        $token ??= $this->tokenFor($this->routingOwner());
        $this->asOwner($token);

        return $this->postJson("/api/admin/orders/{$orderId}/routing-decisions", $body);
    }

    public function test_routing_needs_the_flag_the_owner_and_a_verified_2fa_session(): void
    {
        $package = $this->topixPackage('mlbb:55', '0.99');
        $order = $this->routableOrder($package);

        config(['inventory.routing.enabled' => false]);
        $this->candidatesFor($order->id, $this->tokenFor($this->routingOwner()))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_DISABLED');

        config(['inventory.routing.enabled' => true]);
        $plainAdmin = User::factory()->create(['role' => 'admin']);
        $this->candidatesFor($order->id, $this->tokenFor($plainAdmin, ['admin']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_OWNER_ONLY');

        $owner = $this->routingOwner();
        $this->candidatesFor($order->id, $this->tokenFor($owner, ['admin']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_2FA_REQUIRED');

        $owner->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->candidatesFor($order->id, $this->tokenFor($owner->fresh(), ['admin', 'owner:2fa']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_2FA_REQUIRED');

        $owner->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->decide($order->id, ['supplier' => 'limblox', 'package_supplier_mapping_id' => 1, 'confirmed' => true], $this->tokenFor($owner->fresh(), ['admin']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_2FA_REQUIRED');
        $this->assertDatabaseCount('supplier_routing_decisions', 0);
        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);
    }

    public function test_mock_mode_opens_routing_to_the_owner_without_2fa(): void
    {
        $order = $this->routableOrder($this->topixPackage('mlbb:55', '0.99'));
        config(['inventory.routing.enabled' => true, 'services.mode' => 'mock']);

        $plainAdmin = User::factory()->create(['role' => 'admin']);
        $this->candidatesFor($order->id, $this->tokenFor($plainAdmin, ['admin']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ROUTING_OWNER_ONLY');

        $owner = $this->routingOwner();
        $owner->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->candidatesFor($order->id, $this->tokenFor($owner->fresh(), ['admin']))->assertStatus(200);
        // Past the 2FA check: this answer comes from the validation.
        $this->decide($order->id, [], $this->tokenFor($owner->fresh(), ['admin']))
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_d3_eligibility_rejects_every_sent_or_unpaid_order(): void
    {
        $package = $this->topixPackage('mlbb:55', '0.99');
        $this->verifySupplier($package, 'topix');
        $service = $this->app->make(SupplierRoutingService::class);

        $eligible = $this->routableOrder($package);
        $this->assertTrue($service->eligibility($eligible)['eligible']);

        $processing = $this->routableOrder($package, ['status' => OrderStatus::Processing, 'failure_reason' => null]);
        $this->assertTrue($service->eligibility($processing)['eligible']);

        $cases = [
            'not_paid' => $this->routableOrder($package, ['paid_at' => null]),
            'pending status' => $this->routableOrder($package, ['status' => OrderStatus::PendingPayment]),
            'bound supplier' => $this->routableOrder($package, ['fulfillment_supplier' => 'topix']),
            'topix request ref' => $this->routableOrder($package, ['fulfillment_request_ref' => 'TOPUKH-abc']),
            'limblox request ref' => $this->routableOrder($package, ['fulfillment_request_ref' => '3f9d2c1a-7b4e-4a8f-9c6d-2e5b8a1f0c7e']),
            'supplier ref' => $this->routableOrder($package, ['supplier_ref' => 'TPX-1']),
            'payment mismatch' => $this->routableOrder($package, ['payment_mismatch_flag' => true]),
            'delivery unclear' => $this->routableOrder($package, ['failure_reason' => 'delivery_unclear']),
        ];

        foreach ($cases as $label => $order) {
            $eligibility = $service->eligibility($order);
            $this->assertFalse($eligibility['eligible'], $label);
            $this->assertNotEmpty($eligibility['reasons'], $label);
        }

        $withAttempt = $this->routableOrder($package);
        $withAttempt->fulfillmentAttempts()->create([
            'method' => 'api_direct',
            'status' => FulfillmentAttemptStatus::Failed,
            'error_message' => 'TIMEOUT: supplier did not answer.',
        ]);
        $this->assertContains('attempt_exists', $service->eligibility($withAttempt->fresh())['reasons']);

        $response = $this->candidatesFor($cases['bound supplier']->id);
        $response->assertStatus(200)->assertJsonPath('data.eligibility.eligible', false);
        $this->assertContains('already_sent_or_bound', $response->json('data.eligibility.reasons'));
    }

    public function test_candidates_compare_only_active_verified_mappings_with_verified_evidence(): void
    {
        $package = $this->robuxPackage('1.20');
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'limblox']);
        $limblox = $this->verifySupplier($package, 'limblox');
        $topix = $this->verifySupplier($package, 'topix', ['cost_usd' => '0.90']);
        $order = $this->routableOrder($package, ['payment_method' => 'anajakpay']);

        $response = $this->candidatesFor($order->id)->assertStatus(200)->assertJsonPath('data.enabled', true);
        $response->assertJsonPath('data.order.primary_sku', 'robux_viaid:100');
        $response->assertJsonPath('data.eligibility.eligible', true);
        $response->assertJsonPath('data.active_decision', null);
        $candidates = collect($response->json('data.candidates'))->keyBy('supplier.code');
        $this->assertSame(['limblox', 'topix'], $candidates->keys()->sort()->values()->all());

        $limbloxCandidate = $candidates['limblox'];
        $this->assertSame($limblox->id, $limbloxCandidate['mapping_id']);
        $this->assertTrue($limbloxCandidate['is_preferred']);
        $this->assertFalse($limbloxCandidate['eligible']);
        $this->assertContains('preferred_supplier', $limbloxCandidate['ineligible_reasons']);
        $this->assertSame('HEALTHY', $limbloxCandidate['health']);
        $this->assertSame('5_60_seconds', $limbloxCandidate['delivery']['notice_code']);

        $topixCandidate = $candidates['topix'];
        $this->assertSame($topix->id, $topixCandidate['mapping_id']);
        $this->assertTrue($topixCandidate['eligible']);
        $this->assertSame('robux_viaid:100', $topixCandidate['supplier_sku']);
        $this->assertSame(['0.9000', '0.30', 'USD'], [$topixCandidate['cost_usd'], $topixCandidate['expected_margin_usd'], $topixCandidate['currency']]);
        $this->assertSame('up_to_7_days', $topixCandidate['delivery']['notice_code']);
        $this->assertTrue($topixCandidate['delivery']['requires_customer_consent']);
        $this->assertTrue($topixCandidate['availability']['is_fresh']);
        $this->assertSame('UNKNOWN', $topixCandidate['availability']['status']);
        $this->assertNotNull($topixCandidate['mapping']['verified_at']);

        // Disabled and unverified mappings never appear. Stale stock is not eligible.
        $topix->update(['state' => MappingState::Disabled]);
        $after = collect($this->candidatesFor($order->id)->json('data.candidates'))->keyBy('supplier.code');
        $this->assertSame(['limblox'], $after->keys()->all());

        $topix->update(['state' => MappingState::Verified]);
        $topix->product->update(['observed_at' => now()->subMinutes(91)]);
        $stale = collect($this->candidatesFor($order->id)->json('data.candidates'))->firstWhere('supplier.code', 'topix');
        $this->assertFalse($stale['eligible']);
        $this->assertContains('stock_stale', $stale['ineligible_reasons']);
        $this->assertFalse($stale['availability']['is_fresh']);
    }

    public function test_candidate_health_and_order_amount_change_eligibility(): void
    {
        $package = $this->robuxPackage('1.20');
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'limblox']);
        $this->verifySupplier($package, 'limblox');
        $this->verifySupplier($package, 'topix', ['cost_usd' => '0.90']);
        $order = $this->routableOrder($package, ['payment_method' => 'anajakpay', 'amount_usd' => '0.50']);

        $candidates = collect($this->candidatesFor($order->id)->json('data.candidates'))->keyBy('supplier.code');
        $this->assertFalse($candidates['topix']['eligible']);
        $this->assertContains('margin_negative', $candidates['topix']['ineligible_reasons']);

        $this->routableOrder($package, ['amount_usd' => '1.20']);
        // A failed latest sync run makes the supplier degraded, which is never eligible.
        SupplierSyncRun::whereRelation('supplier', 'code', 'topix')->delete();
        SupplierSyncRun::create([
            'supplier_id' => Supplier::where('code', 'topix')->value('id'),
            'scope' => 'topix',
            'status' => SyncRunStatus::Failed,
            'error_category' => 'timeout',
            'started_at' => now()->subSeconds(2),
            'finished_at' => now(),
        ]);
        $topix = collect($this->candidatesFor($order->id)->json('data.candidates'))->firstWhere('supplier.code', 'topix');
        $this->assertFalse($topix['eligible']);
        $this->assertContains('health_degraded', $topix['ineligible_reasons']);
    }

    public function test_it_approves_and_submits_limblox_once_without_consent_note(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'topix', 'services.bakong.driver' => 'anajakpay']);
        $this->fakeLimblox();
        Queue::fake();
        $package = $this->robuxPackage('0.83');
        $this->verifySupplier($package, 'topix');
        $limblox = $this->verifySupplier($package, 'limblox');
        $order = $this->routableOrder($package, ['amount_usd' => '0.83', 'payment_method' => 'anajakpay']);
        $owner = $this->routingOwner();

        $response = $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $this->tokenFor($owner));

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.outcome_code', 'pending')
            ->assertJsonPath('data.supplier', 'limblox')
            ->assertJsonPath('data.supplier_sku', 'instant_transfer')
            ->assertJsonPath('data.cost_usd', '0.5800')
            ->assertJsonPath('data.expected_margin_usd', '0.25')
            ->assertJsonPath('data.customer_consent_note', null);

        $order->refresh();
        $this->assertSame(['limblox', self::LIMBLOX_ORDER_ID, 'processing'], [$order->fulfillment_supplier, $order->fulfillment_ref, $order->status->value]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $order->fulfillment_request_ref);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
        Queue::assertPushed(FulfillOrderJob::class, 1);
        $this->assertSame(1, SupplierRoutingDecision::where('order_id', $order->id)->whereNotNull('active_order_id')->count());

        $decision = SupplierRoutingDecision::where('order_id', $order->id)->sole();
        $this->assertSame(['limblox', '0.5800', '0.25', null], [$decision->supplier->code, $decision->cost_usd, $decision->expected_margin_usd, $decision->customer_consent_note]);
        $approved = AdminAuditLog::where('action', 'routing.approved')->sole();
        $outcome = AdminAuditLog::where('action', 'routing.outcome')->sole();
        $this->assertSame($owner->id, $approved->admin_id);
        $this->assertSame($owner->id, $outcome->admin_id);
        $this->assertSame($decision->id, $outcome->changes['after']['decision_id']);
        $this->assertSame('manual_review', $approved->changes['before']['order_status']);
        $this->assertSame('submitted', $outcome->changes['after']['status']);
        $this->assertSame($limblox->id, $approved->changes['after']['evidence']['chosen']['mapping_id']);
        $this->assertSame($order->id, $decision->active_order_id);
    }

    public function test_d4_robux_to_topix_requires_a_customer_consent_note(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'limblox']);
        $this->fakeTopix();
        Queue::fake();
        $package = $this->robuxPackage('1.20');
        $this->verifySupplier($package, 'limblox');
        $topix = $this->verifySupplier($package, 'topix', ['cost_usd' => '0.90']);
        $order = $this->routableOrder($package, ['payment_method' => 'anajakpay']);
        $owner = $this->routingOwner();
        $token = $this->tokenFor($owner);

        $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
            'customer_consent_note' => '   ',
        ], $token)->assertStatus(422)->assertJsonPath('error.code', 'ROUTING_CONSENT_REQUIRED');
        $this->assertDatabaseCount('supplier_routing_decisions', 0);
        Http::assertNothingSent();
        $this->assertSame(OrderStatus::ManualReview, $order->fresh()->status);

        $note = 'Customer agreed by Telegram: Topix can take up to 7 days, Limblox is faster.';
        $response = $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
            'customer_consent_note' => $note,
        ], $token);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.outcome_code', 'accepted')
            ->assertJsonPath('data.supplier', 'topix')
            ->assertJsonPath('data.customer_consent_note', $note);

        $order->refresh();
        $this->assertSame(['topix', 'TPX-1', 'processing'], [$order->fulfillment_supplier, $order->fulfillment_ref, $order->status->value]);
        $this->assertStringStartsWith('TOPUKH-', (string) $order->fulfillment_request_ref);
        $this->assertCount(1, $this->requestsTo('/topix_reseller_topup_api'));
        $this->assertSame(1, SupplierRoutingDecision::where('order_id', $order->id)->count());
        $this->assertSame($note, SupplierRoutingDecision::where('order_id', $order->id)->sole()->customer_consent_note);
        Queue::assertNotPushed(FulfillOrderJob::class);

        // Secrets of either supplier never reach the decision evidence or the audit log.
        $decisionJson = json_encode(SupplierRoutingDecision::where('order_id', $order->id)->sole()->evidence);
        $auditJson = json_encode(AdminAuditLog::whereIn('action', ['routing.approved', 'routing.outcome'])->get()->map->changes);
        foreach ([$decisionJson, $auditJson] as $json) {
            $this->assertStringNotContainsString('sk_test_limblox_key', (string) $json);
            $this->assertStringNotContainsString('test-key', (string) $json);
        }
    }

    public function test_it_validates_input_confirmation_and_candidate_mapping(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'limblox']);
        $package = $this->robuxPackage('1.20');
        $this->verifySupplier($package, 'limblox');
        $topix = $this->verifySupplier($package, 'topix');
        $limblox = Package::findOrFail($package->id)->supplierMappings()->whereRelation('supplier', 'code', 'limblox')->sole();
        $order = $this->routableOrder($package, ['payment_method' => 'anajakpay']);
        $token = $this->tokenFor($this->routingOwner());

        $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'customer_consent_note' => 'agreed',
        ], $token)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->decide($order->id, [
            'supplier' => 'other',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
        ], $token)->assertStatus(400);

        // The mapping belongs to another supplier.
        $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
            'customer_consent_note' => 'agreed',
        ], $token)->assertStatus(422)->assertJsonPath('error.code', 'ROUTING_CANDIDATE_INVALID');

        // The preferred supplier is never an alternative.
        $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $token)->assertStatus(422)->assertJsonPath('error.code', 'ROUTING_CANDIDATE_INVALID');

        $topix->update(['state' => MappingState::Unverified]);
        $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
            'customer_consent_note' => 'agreed',
        ], $token)->assertStatus(422)->assertJsonPath('error.code', 'ROUTING_CANDIDATE_INVALID');

        $this->assertDatabaseCount('supplier_routing_decisions', 0);
        Http::assertNothingSent();
    }

    public function test_live_revalidation_failure_sends_nothing_and_audits_the_attempt(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'limblox']);
        $this->fakeTopix(['/topix_api_denominations' => Http::response(['55' => 0.80, '100' => 2.00])]);
        // The current sell price allows the live 2.00 USD price, but the customer paid 1.20 USD for this order.
        $package = $this->robuxPackage('2.50');
        $this->verifySupplier($package, 'limblox');
        $topix = $this->verifySupplier($package, 'topix', ['cost_usd' => '0.90']);
        $order = $this->routableOrder($package, ['payment_method' => 'anajakpay']);
        $before = $order->fresh()->getAttributes();

        $this->decide($order->id, [
            'supplier' => 'topix',
            'package_supplier_mapping_id' => $topix->id,
            'confirmed' => true,
            'customer_consent_note' => 'Customer agreed to the slower delivery.',
        ])->assertStatus(409)->assertJsonPath('error.code', 'ROUTING_REVALIDATION_FAILED');

        $this->assertDatabaseCount('supplier_routing_decisions', 0);
        $this->assertEquals($before, $order->fresh()->getAttributes());
        $this->assertSame(1, AdminAuditLog::where('action', 'routing.revalidation_failed')->where('subject_id', $order->id)->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'topix_reseller_topup_api'));
        $this->assertStringContainsString('margin_negative', (string) AdminAuditLog::where('action', 'routing.revalidation_failed')->sole()->changes['after']['reason']);
    }

    public function test_a_timeout_after_a_claim_asks_for_reconciliation_and_never_retries(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'topix', 'services.bakong.driver' => 'anajakpay']);
        $this->fakeLimblox(['/orders/smart' => Factory::failedConnection('cURL error 28: Operation timed out')]);
        Queue::fake();
        $package = $this->robuxPackage('0.83');
        $this->verifySupplier($package, 'topix');
        $limblox = $this->verifySupplier($package, 'limblox');
        $order = $this->routableOrder($package, ['amount_usd' => '0.83', 'payment_method' => 'anajakpay']);
        $owner = $this->routingOwner();
        $token = $this->tokenFor($owner);

        $response = $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $token);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'reconciliation_required')
            ->assertJsonPath('data.outcome_code', 'reconciliation_required');

        $order->refresh();
        $this->assertSame([OrderStatus::ManualReview, 'delivery_unclear', 'limblox', null], [
            $order->status, $order->failure_reason, $order->fulfillment_supplier, $order->fulfillment_ref,
        ]);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
        Queue::assertNotPushed(FulfillOrderJob::class);
        $decision = SupplierRoutingDecision::where('order_id', $order->id)->sole();
        $this->assertSame($order->id, $decision->active_order_id);

        // A second approval is refused and sends nothing.
        $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $token)->assertStatus(409)->assertJsonPath('error.code', 'ROUTING_DECISION_EXISTS');
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
        $this->assertSame(1, SupplierRoutingDecision::where('order_id', $order->id)->count());
    }

    public function test_a_refusal_is_recorded_once_and_the_order_waits_for_an_admin(): void
    {
        $this->useLimblox();
        config(['services.roblox.supplier_driver' => 'topix', 'services.bakong.driver' => 'anajakpay']);
        $this->fakeLimblox(['/orders/smart' => $this->limbloxError('OrderRefused', 422)]);
        Queue::fake();
        $package = $this->robuxPackage('0.83');
        $this->verifySupplier($package, 'topix');
        $limblox = $this->verifySupplier($package, 'limblox');
        $order = $this->routableOrder($package, ['amount_usd' => '0.83', 'payment_method' => 'anajakpay']);
        $token = $this->tokenFor($this->routingOwner());

        $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $token)->assertStatus(201)
            ->assertJsonPath('data.status', 'refused')
            ->assertJsonPath('data.outcome_code', 'refused');

        $order->refresh();
        $this->assertSame([OrderStatus::ManualReview, 'supplier_failed', null, null], [
            $order->status, $order->failure_reason, $order->fulfillment_supplier, $order->fulfillment_ref,
        ]);
        $this->assertNotNull($order->fulfillment_request_ref);
        $decision = SupplierRoutingDecision::where('order_id', $order->id)->sole();
        $this->assertNull($decision->active_order_id);
        $this->assertCount(1, $this->requestsTo('/orders/smart'));

        $this->decide($order->id, [
            'supplier' => 'limblox',
            'package_supplier_mapping_id' => $limblox->id,
            'confirmed' => true,
        ], $token)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_ROUTABLE');
        $this->assertCount(1, $this->requestsTo('/orders/smart'));
    }
}
