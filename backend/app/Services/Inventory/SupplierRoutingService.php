<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\MappingState;
use App\Enums\OrderStatus;
use App\Enums\RoutingDecisionStatus;
use App\Enums\StockStatus;
use App\Enums\SupplierHealth;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\OrderNotFoundException;
use App\Exceptions\OrderNotRoutableException;
use App\Exceptions\RoutingCandidateInvalidException;
use App\Exceptions\RoutingConsentRequiredException;
use App\Exceptions\RoutingDecisionExistsException;
use App\Exceptions\RoutingRevalidationFailedException;
use App\Jobs\FulfillOrderJob;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\PackageSupplierMapping;
use App\Models\SupplierRoutingDecision;
use App\Models\User;
use App\Services\Alerts\SupplierHealthEvaluator;
use App\Services\Orders\FulfillmentService;
use App\Services\Supplier\SmileOneService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixCatalog;
use App\Services\Suppliers\TopixService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Manual-first supplier routing (decision D3 and D4, SMART_INVENTORY_SYSTEM_SPEC.md section 11).
 *
 * - Only paid orders that were never sent or bound to a supplier are eligible.
 * - Only verified, active mappings of Topix or Limblox are compared, using the saved stock, health and cost.
 * - The owner approves one supplier; the mapping and availability are revalidated outside the transaction before one
 *   supplier order is submitted through the existing safe driver flow.
 * - A timeout after a claim is never retried blindly: the decision asks for reconciliation and the order waits for an
 *   admin, while the webhook or a status poll can still settle it.
 */
class SupplierRoutingService
{
    public const string TOPIX = TopixService::SUPPLIER;

    public const string LIMBLOX = LimbloxService::SUPPLIER;

    /**
     * @var list<string>
     */
    private const array SUPPLIERS = [self::TOPIX, self::LIMBLOX];

    public function __construct(
        private readonly SmileOneService $suppliers,
        private readonly SupplierHealthEvaluator $health,
        private readonly FulfillmentService $fulfillment,
        private readonly TopixCatalog $catalog,
        private readonly LimbloxService $limblox,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws OrderNotFoundException
     */
    public function candidates(string|int $orderId): array
    {
        $order = $this->findOrder($orderId);
        $preferred = $order->package === null ? null : $this->suppliers->supplierNameFor($order->package);
        $active = SupplierRoutingDecision::with(['supplier', 'approver', 'order'])
            ->where('order_id', $order->id)
            ->whereNotNull('active_order_id')
            ->first();

        return [
            'enabled' => true,
            'order' => $order->package === null ? null : [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'package_name' => $order->package->name,
                'primary_sku' => $order->package->primary_sku,
                'game' => $order->package->game?->slug,
                'amount_usd' => $order->amount_usd,
                'preferred_supplier' => $preferred,
            ],
            'eligibility' => $this->eligibility($order),
            'active_decision' => $active === null ? null : $this->presentDecision($active),
            'candidates' => $this->buildCandidates($order, $preferred),
        ];
    }

    /**
     * Approve one supplier for one order (D3, D4). External revalidation runs before any database lock is taken.
     *
     * @param  array<string, mixed>  $input  validated: supplier, package_supplier_mapping_id, confirmed, customer_consent_note
     * @return array<string, mixed>
     *
     * @throws OrderNotFoundException
     * @throws OrderNotRoutableException
     * @throws RoutingCandidateInvalidException
     * @throws RoutingConsentRequiredException
     * @throws RoutingDecisionExistsException
     * @throws RoutingRevalidationFailedException
     */
    public function decide(string|int $orderId, array $input, User $admin): array
    {
        $order = $this->findOrder($orderId);
        $supplierCode = (string) ($input['supplier'] ?? '');
        $mappingId = (int) ($input['package_supplier_mapping_id'] ?? 0);

        if (! in_array($supplierCode, self::SUPPLIERS, true) || $order->package === null) {
            throw new RoutingCandidateInvalidException;
        }

        $mapping = PackageSupplierMapping::with(['supplier', 'product'])
            ->whereKey($mappingId)
            ->where('package_id', $order->package_id)
            ->where('state', MappingState::Verified)
            ->whereRelation('supplier', 'code', $supplierCode)
            ->first();

        if ($mapping === null) {
            throw new RoutingCandidateInvalidException;
        }

        $preferred = $this->suppliers->supplierNameFor($order->package);

        if ($supplierCode === $preferred) {
            throw new RoutingCandidateInvalidException('The preferred supplier cannot be chosen as an alternative.');
        }

        $allCandidates = $this->buildCandidates($order, $preferred);
        $candidate = null;
        foreach ($allCandidates as $item) {
            if ($item['mapping_id'] === $mapping->id) {
                $candidate = $item;
                break;
            }
        }

        if ($candidate === null) {
            throw new RoutingCandidateInvalidException;
        }
        if (! $candidate['eligible']) {
            throw new RoutingRevalidationFailedException(implode(', ', $candidate['ineligible_reasons']));
        }

        $eligibility = $this->eligibility($order);

        if (! $eligibility['eligible']) {
            if (in_array('routing_exists', $eligibility['reasons'], true)) {
                throw new RoutingDecisionExistsException;
            }

            throw new OrderNotRoutableException((string) ($eligibility['code'] ?? ''));
        }

        $note = trim((string) ($input['customer_consent_note'] ?? ''));
        if ($candidate['delivery']['requires_customer_consent'] && $note === '') {
            throw new RoutingConsentRequiredException;
        }
        $note = $note === '' ? null : $note;

        // D4 and section 11: revalidate mapping and supplier availability before taking the lock or sending anything.
        try {
            $this->revalidate($order, $mapping, $candidate);
        } catch (RoutingRevalidationFailedException $e) {
            AdminAuditLog::record('routing.revalidation_failed', $order, [
                'order_status' => $order->status->value,
                'failure_reason' => $order->failure_reason,
            ], [
                'supplier' => $supplierCode,
                'package_supplier_mapping_id' => $mapping->id,
                'supplier_sku' => $candidate['supplier_sku'],
                'reason' => $e->getMessage(),
            ], $admin->id);

            throw $e;
        }

        try {
            $decision = DB::transaction(function () use ($order, $mapping, $supplierCode, $candidate, $allCandidates, $preferred, $note, $admin): SupplierRoutingDecision {
                $fresh = Order::with(['package.game', 'fulfillmentAttempts'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $freshEligibility = $this->eligibility($fresh);

                if (! $freshEligibility['eligible']) {
                    if (in_array('routing_exists', $freshEligibility['reasons'], true)) {
                        throw new RoutingDecisionExistsException;
                    }

                    throw new OrderNotRoutableException((string) ($freshEligibility['code'] ?? ''));
                }

                $lockedMapping = PackageSupplierMapping::with(['supplier', 'product'])->whereKey($mapping->id)->lockForUpdate()->first();
                if ($lockedMapping === null
                    || $lockedMapping->state !== MappingState::Verified
                    || $lockedMapping->package_id !== $fresh->package_id
                    || $lockedMapping->supplier?->code !== $supplierCode) {
                    throw new RoutingCandidateInvalidException;
                }

                $evidence = [
                    'preferred_supplier' => $preferred,
                    'chosen' => $candidate,
                    'candidates' => $allCandidates,
                    'eligibility' => $freshEligibility,
                    'revalidated_at' => now()->toIso8601ZuluString(),
                    'live_revalidation' => [
                        'supplier_configured' => true,
                        'availability_checked' => true,
                        'balance_checked' => true,
                        'recipient_checked' => $fresh->roblox_user_id !== null,
                        'cost_currency' => 'USD',
                    ],
                ];
                $before = [
                    'order_status' => $fresh->status->value,
                    'failure_reason' => $fresh->failure_reason,
                    'fulfillment_supplier' => $fresh->fulfillment_supplier,
                    'fulfillment_ref' => $fresh->fulfillment_ref,
                    'fulfillment_request_ref' => $fresh->fulfillment_request_ref,
                ];

                $decision = SupplierRoutingDecision::create([
                    'order_id' => $fresh->id,
                    'package_supplier_mapping_id' => $mapping->id,
                    'supplier_id' => $mapping->supplier_id,
                    'approved_by' => $admin->id,
                    'supplier_sku' => $candidate['supplier_sku'],
                    'cost_usd' => $candidate['cost_usd'],
                    'currency' => 'USD',
                    'expected_margin_usd' => $candidate['expected_margin_usd'],
                    'evidence' => $evidence,
                    'customer_consent_note' => $note,
                    'status' => RoutingDecisionStatus::Approved,
                    'active_order_id' => $fresh->id,
                ]);

                // A manual_review order can only be claimed by a supplier in processing. The original reason is kept in
                // the audit row; clearing it lets a clear refusal release the claim again.
                $fresh->update(['status' => OrderStatus::Processing, 'failure_reason' => null]);

                AdminAuditLog::record('routing.approved', $fresh, $before, [
                    'order_status' => OrderStatus::Processing->value,
                    'failure_reason' => null,
                    'decision_id' => $decision->id,
                    'status' => RoutingDecisionStatus::Approved->value,
                    'supplier' => $supplierCode,
                    'supplier_sku' => $decision->supplier_sku,
                    'package_supplier_mapping_id' => $decision->package_supplier_mapping_id,
                    'cost_usd' => $decision->cost_usd,
                    'currency' => $decision->currency,
                    'expected_margin_usd' => $decision->expected_margin_usd,
                    'customer_consent_note' => $note,
                    'evidence' => $evidence,
                ], $admin->id);

                return $decision;
            }, 3);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new RoutingDecisionExistsException;
            }

            throw $e;
        }

        // One supplier submission, outside the database transaction. The decision row and its unique active order key
        // already stop another admin from sending this order anywhere.
        $this->submit($decision, $order->fresh(['package.game']), $supplierCode, $admin);

        return $this->presentDecision($decision->fresh(['supplier', 'approver', 'order']));
    }

    /**
     * D3 eligibility. Read-only.
     *
     * @return array{eligible: bool, code: string|null, reasons: list<string>, message: string|null}
     */
    public function eligibility(Order $order): array
    {
        $reasons = [];

        if ($order->paid_at === null) {
            $reasons[] = 'not_paid';
        }
        if (! in_array($order->status, [OrderStatus::Processing, OrderStatus::ManualReview], true)) {
            $reasons[] = 'status_not_eligible';
        }
        if ($order->package === null) {
            $reasons[] = 'package_missing';
        }

        $hasSupplierReference = $order->boundSupplier() !== null
            || $order->fulfillment_supplier !== null
            || $order->fulfillment_request_ref !== null
            || $order->fulfillment_ref !== null
            || $order->supplier_ref !== null
            || $order->fulfillment_method !== null;

        if ($hasSupplierReference) {
            $reasons[] = 'already_sent_or_bound';
        }
        if ($order->fulfillmentAttempts()->exists()) {
            $reasons[] = 'attempt_exists';
        }
        if ($order->payment_mismatch_flag) {
            $reasons[] = 'payment_mismatch';
        }
        if ($order->failure_reason === FulfillmentService::REASON_DELIVERY_UNCLEAR) {
            $reasons[] = 'delivery_unclear';
        }
        if (SupplierRoutingDecision::where('active_order_id', $order->id)->exists()) {
            $reasons[] = 'routing_exists';
        }

        $reasons = array_values(array_unique($reasons));
        $code = $reasons[0] ?? null;

        return [
            'eligible' => $reasons === [],
            'code' => $code,
            'reasons' => $reasons,
            'message' => $code === null ? null : 'This order cannot be routed manually ('.$code.').',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildCandidates(Order $order, ?string $preferred): array
    {
        if ($order->package === null) {
            return [];
        }

        $mappings = PackageSupplierMapping::with(['supplier', 'product'])
            ->where('package_id', $order->package_id)
            ->where('state', MappingState::Verified)
            ->whereHas('supplier', fn ($query) => $query->whereIn('code', self::SUPPLIERS))
            ->orderBy('id')
            ->get();

        $candidates = $mappings
            ->filter(fn (PackageSupplierMapping $mapping): bool => in_array($mapping->supplier?->code, self::SUPPLIERS, true))
            ->map(fn (PackageSupplierMapping $mapping): array => $this->buildCandidate($order, $mapping, $preferred))
            ->values()
            ->all();

        usort($candidates, fn (array $a, array $b): int => [
            $a['eligible'] ? 0 : 1,
            $a['is_preferred'] ? 1 : 0,
            $a['cost_usd'] === null ? 1 : 0,
            $a['cost_usd'] === null ? 0.0 : (float) $a['cost_usd'],
            $a['supplier']['code'],
        ] <=> [
            $b['eligible'] ? 0 : 1,
            $b['is_preferred'] ? 1 : 0,
            $b['cost_usd'] === null ? 1 : 0,
            $b['cost_usd'] === null ? 0.0 : (float) $b['cost_usd'],
            $b['supplier']['code'],
        ]);

        return $candidates;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCandidate(Order $order, PackageSupplierMapping $mapping, ?string $preferred): array
    {
        $supplier = $mapping->supplier;
        $code = (string) $supplier?->code;
        $product = $mapping->product;
        $health = $this->health->evaluate($code);
        $freshMinutes = (int) config("inventory.suppliers.{$code}.fresh", 5);
        $isFresh = $product?->observed_at !== null && $product->observed_at->gte(now()->subMinutes($freshMinutes));
        $units = $mapping->pool_units;
        $reasons = [];

        if ($code === $preferred) {
            $reasons[] = 'preferred_supplier';
        }

        if ($health === SupplierHealth::Degraded) {
            $reasons[] = 'health_degraded';
        } elseif ($health === SupplierHealth::Unavailable) {
            $reasons[] = 'health_unavailable';
        } elseif ($health === SupplierHealth::Unknown) {
            $reasons[] = 'health_unknown';
        }

        if ($product === null) {
            $reasons[] = 'stock_stale';
        } else {
            $status = $product->stock_status;

            if ($status === StockStatus::ApiError) {
                $reasons[] = 'api_error';
            } elseif (! $isFresh) {
                $reasons[] = 'stock_stale';
            } elseif ($code === self::TOPIX) {
                if ($status === StockStatus::OutOfStock) {
                    $reasons[] = 'out_of_stock';
                } elseif ($status !== StockStatus::Unknown) {
                    $reasons[] = 'stock_stale';
                }
            } else {
                if ($status === StockStatus::OutOfStock) {
                    $reasons[] = 'out_of_stock';
                } elseif (! in_array($status, [StockStatus::InStock, StockStatus::LowStock], true)) {
                    $reasons[] = 'stock_stale';
                } elseif ($units === null
                    || $product->quantity === null
                    || $product->quantity < $units
                    || ($product->max_per_order !== null && $product->max_per_order < $units)) {
                    $reasons[] = 'pool_too_small';
                }
            }
        }

        $cost = null;

        if ($product?->cost_usd !== null && $product !== null) {
            if ($code === self::TOPIX) {
                $cost = (float) $product->cost_usd;
            } elseif ($units !== null && $units > 0) {
                // LimbLox quotes one shared pool per 1000 Robux.
                $cost = (float) $product->cost_usd * $units / 1000.0;
            }
        }

        $margin = null;
        if ($cost === null) {
            $reasons[] = 'cost_unknown';
        } else {
            $cost = round($cost, 4);
            $margin = round((float) $order->amount_usd - $cost, 2);

            if ($cost > (float) $order->amount_usd + 0.00005) {
                $reasons[] = 'margin_negative';
            }
        }

        $reasons = array_values(array_unique($reasons));
        $isRobux = TopixCatalog::isRobux($order->package->primary_sku);
        $notice = match (true) {
            $isRobux && $code === self::LIMBLOX => '5_60_seconds',
            $isRobux && $code === self::TOPIX => 'up_to_7_days',
            default => 'variable',
        };

        return [
            'mapping_id' => $mapping->id,
            'supplier' => ['code' => $code, 'name' => (string) $supplier?->name],
            'supplier_sku' => (string) ($product?->product_code ?? ''),
            'region' => $mapping->region,
            'is_preferred' => $code === $preferred,
            'eligible' => $reasons === [],
            'ineligible_reasons' => $reasons,
            'health' => $health->value,
            'availability' => [
                'status' => $product?->stock_status?->value,
                'quantity' => $product?->quantity,
                'max_per_order' => $product?->max_per_order,
                'observed_at' => $product?->observed_at?->toIso8601ZuluString(),
                'is_fresh' => $isFresh,
                'fresh_minutes' => $freshMinutes,
            ],
            'cost_usd' => $cost === null ? null : number_format($cost, 4, '.', ''),
            'currency' => 'USD',
            'expected_margin_usd' => $margin === null ? null : number_format($margin, 2, '.', ''),
            'delivery' => [
                'notice_code' => $notice,
                'requires_customer_consent' => $isRobux && $code === self::TOPIX,
            ],
            'mapping' => [
                'verified_at' => $mapping->verified_at?->toIso8601ZuluString(),
                'pool_units' => $mapping->pool_units,
            ],
        ];
    }

    /**
     * Live checks, outside any database transaction. No supplier order is sent here.
     *
     * @param  array<string, mixed>  $candidate
     *
     * @throws RoutingRevalidationFailedException
     */
    private function revalidate(Order $order, PackageSupplierMapping $mapping, array $candidate): void
    {
        $package = $order->package;
        $code = (string) $mapping->supplier?->code;
        $robloxUserId = $order->roblox_user_id !== null && $order->roblox_user_id > 0 ? (string) $order->roblox_user_id : null;

        try {
            $this->suppliers->assertSupplierCanDeliver($package, $code, $robloxUserId);
            $maxCost = (float) $order->amount_usd;

            if ($code === self::TOPIX) {
                $product = $this->catalog->productOf($package);
                $price = $this->catalog->priceOf($product['game'], $product['denom']);

                if ($price === null) {
                    throw new RoutingRevalidationFailedException('price_unavailable');
                }
                if ($price > $maxCost + 0.00005) {
                    throw new RoutingRevalidationFailedException('margin_negative');
                }
            } elseif ($code === self::LIMBLOX) {
                // The driver already checked the live quote against the current sell price. The order was paid at its
                // own amount, so a price rise since then must block routing too.
                if ((float) $package->sell_price > $maxCost + 0.00005) {
                    $units = $mapping->pool_units;
                    $userId = $order->roblox_user_id;
                    if ($units === null || $userId === null || $userId <= 0) {
                        throw new RoutingRevalidationFailedException('recipient_missing');
                    }

                    $quote = $this->limblox->instantQuote($units, (string) $userId);
                    $price = ($quote['kind'] ?? null) === 'buyable' && is_numeric($quote['priceUsd'] ?? null)
                        ? (float) $quote['priceUsd']
                        : null;

                    if ($price === null) {
                        throw new RoutingRevalidationFailedException('price_unavailable');
                    }
                    if ($price > $maxCost + 0.00005) {
                        throw new RoutingRevalidationFailedException('margin_negative');
                    }
                }
            }
        } catch (RoutingRevalidationFailedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('routing.revalidation_failed', [
                'order_number' => $order->order_number,
                'supplier' => $code,
                'supplier_sku' => $candidate['supplier_sku'],
                'error' => $this->redact($e->getMessage()),
            ]);

            throw new RoutingRevalidationFailedException('supplier_unavailable', $e);
        }
    }

    /**
     * Submit once, then record the outcome. Every supplier driver claims the order before sending, and the decision row
     * with its unique active_order_id stops a second approval before this method is reached.
     */
    private function submit(SupplierRoutingDecision $decision, Order $order, string $supplier, User $admin): void
    {
        $status = RoutingDecisionStatus::Submitted;
        $outcome = 'accepted';
        $dispatchJob = false;

        try {
            $this->fulfillment->fulfillRouted($order, $supplier);
            $order->refresh();

            if ($order->status === OrderStatus::Completed) {
                $status = RoutingDecisionStatus::Submitted;
                $outcome = 'accepted';
            } elseif ($order->status === OrderStatus::Processing
                && $order->fulfillment_supplier === $supplier
                && $order->fulfillment_ref !== null) {
                // Another worker accepted it in the meantime; ask for the status instead of sending again.
                $status = RoutingDecisionStatus::Submitted;
                $outcome = 'pending';
                $dispatchJob = true;
            } elseif ($order->status === OrderStatus::ManualReview) {
                $status = RoutingDecisionStatus::ReconciliationRequired;
                $outcome = 'reconciliation_required';
            }
        } catch (DeliveryReportedLaterException) {
            $order->refresh();
            $status = RoutingDecisionStatus::Submitted;
            $outcome = 'accepted';
        } catch (DeliveryPendingException $e) {
            $order->refresh();

            if ($order->fulfillment_ref !== null) {
                // Limblox accepted the order and gave its number. The worker asks for the status; nothing is sent again.
                $status = RoutingDecisionStatus::Submitted;
                $outcome = 'pending';
                $dispatchJob = true;
            } else {
                // Pending tag or rate limit without an order number: it may have the order. Never retry blindly.
                $status = RoutingDecisionStatus::ReconciliationRequired;
                $outcome = 'reconciliation_required';
                $this->fulfillment->markSupplierFailed($order, $e);
            }
        } catch (Throwable $e) {
            $order->refresh();
            Log::warning('routing.submission_failed', [
                'order_number' => $order->order_number,
                'supplier' => $supplier,
                'decision_id' => $decision->id,
                'error' => $this->redact($e->getMessage()),
            ]);

            if ($order->fulfillment_supplier !== null && $order->fulfillment_ref === null) {
                // Claimed, and the answer is not clear. The supplier may have the order: reconcile, never retry.
                $status = RoutingDecisionStatus::ReconciliationRequired;
                $outcome = 'reconciliation_required';
                $this->fulfillment->markSupplierFailed($order, $e);
            } elseif ($order->fulfillment_ref !== null) {
                $status = RoutingDecisionStatus::Submitted;
                $outcome = 'accepted';
                $dispatchJob = $order->status === OrderStatus::Processing;
            } elseif ($order->boundSupplier() !== null || $order->fulfillment_request_ref !== null) {
                // The supplier clearly refused the first try. It still holds the saved request reference, so this order
                // can never be routed again.
                $status = RoutingDecisionStatus::Refused;
                $outcome = 'refused';
                $this->fulfillment->markSupplierFailed($order, $e);
            } else {
                $status = RoutingDecisionStatus::Failed;
                $outcome = 'failed';
                $this->fulfillment->markSupplierFailed($order, $e);
            }
        }

        $terminal = in_array($status, [RoutingDecisionStatus::Refused, RoutingDecisionStatus::Failed], true);

        DB::transaction(function () use ($decision, $order, $supplier, $admin, $status, $outcome, $terminal): void {
            $freshDecision = SupplierRoutingDecision::whereKey($decision->id)->lockForUpdate()->firstOrFail();
            $before = [
                'status' => $freshDecision->status->value,
                'outcome_code' => $freshDecision->outcome_code,
            ];
            $freshDecision->update([
                'status' => $status,
                'outcome_code' => $outcome,
                'active_order_id' => $terminal ? null : $freshDecision->active_order_id,
            ]);

            $freshOrder = Order::with('package')->whereKey($order->id)->first() ?? $order;
            AdminAuditLog::record('routing.outcome', $freshOrder, $before, [
                'decision_id' => $freshDecision->id,
                'status' => $status->value,
                'outcome_code' => $outcome,
                'supplier' => $supplier,
                'supplier_sku' => $freshDecision->supplier_sku,
                'order_status' => $freshOrder->status?->value,
                'fulfillment_supplier' => $freshOrder->fulfillment_supplier,
                'fulfillment_ref' => $freshOrder->fulfillment_ref,
                'fulfillment_request_ref' => $freshOrder->fulfillment_request_ref,
                'failure_reason' => $freshOrder->failure_reason,
            ], $admin->id);
        });

        if ($dispatchJob) {
            $order->refresh();
            if ($order->status === OrderStatus::Processing && $order->fulfillment_ref !== null) {
                FulfillOrderJob::dispatch($order);
            }
        }

        Log::info('routing.decision.outcome', [
            'decision_id' => $decision->id,
            'order_number' => $order->order_number,
            'supplier' => $supplier,
            'status' => $status->value,
            'outcome_code' => $outcome,
            'admin_id' => $admin->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDecision(SupplierRoutingDecision $decision): array
    {
        return [
            'id' => $decision->id,
            'order_id' => $decision->order_id,
            'order_number' => $decision->order?->order_number,
            'status' => $decision->status->value,
            'outcome_code' => $decision->outcome_code,
            'supplier' => $decision->supplier?->code,
            'supplier_name' => $decision->supplier?->name,
            'supplier_sku' => $decision->supplier_sku,
            'cost_usd' => $decision->cost_usd,
            'currency' => $decision->currency,
            'expected_margin_usd' => $decision->expected_margin_usd,
            'customer_consent_note' => $decision->customer_consent_note,
            'approved_by' => $decision->approver?->name,
            'approved_at' => $decision->created_at?->toIso8601ZuluString(),
            'evidence' => $decision->evidence,
        ];
    }

    /**
     * @throws OrderNotFoundException
     */
    private function findOrder(string|int $orderId): Order
    {
        return Order::with(['package.game', 'fulfillmentAttempts'])->whereKey($orderId)->first()
            ?? throw new OrderNotFoundException;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $message = strtolower($e->getMessage());

        return (string) $e->getCode() === '23000'
            || str_contains($message, 'unique')
            || str_contains($message, 'duplicate');
    }

    /**
     * Supplier keys and tokens must never reach a log or an audit row.
     */
    private function redact(string $text): string
    {
        $secrets = array_filter([
            config('services.topix.api_key'),
            config('services.topix.webhook_secret'),
            config('services.limblox.api_key'),
            config('services.limblox.webhook_secret'),
            config('services.smileone.api_key'),
            config('services.fazercards.api_key'),
            config('services.nexus.api_key'),
            config('services.telegram.bot_token'),
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        foreach (array_unique($secrets) as $secret) {
            $text = str_replace($secret, '***', $text);
        }

        return Str::limit($text, 300);
    }
}
