<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\CapabilityStatus;
use App\Enums\SupplierCapability;
use App\Services\Suppliers\GameCoreService;
use App\Services\Suppliers\LimbloxService;
use App\Services\Suppliers\TopixService;

/**
 * What each supplier can tell us, and how we know it. Change it only with new evidence: a newer documentation or a real
 * answer. Docs/SMART_INVENTORY_AUDIT_REPORT.md, Sections 3 and 4, has the details.
 */
class SupplierCapabilities
{
    private const array EVIDENCE = [
        TopixService::SUPPLIER => [
            'authentication' => [CapabilityStatus::Verified, 'Key in the JSON body, registered domain and IP address'],
            'balance' => [CapabilityStatus::Verified, '/topix_api_balance, in USD'],
            'catalogue' => [CapabilityStatus::Verified, '/topix_api_denominations'],
            'stock_quantity' => [CapabilityStatus::NotSupported, 'No endpoint has a quantity'],
            'availability' => [CapabilityStatus::Unknown, 'A product in the price list is listed, but nothing says that it is in stock'],
            'pricing' => [CapabilityStatus::Verified, 'USD, new prices at 08:00, 14:00 and 20:00 (GMT+8)'],
            'order_submission' => [CapabilityStatus::Verified, 'One real order on 26 December 2026'],
            'order_status' => [CapabilityStatus::Verified, '/track_order settled that order'],
            'webhooks' => [CapabilityStatus::NotTested, 'Documented. The real order was settled by polling'],
            'rate_limits' => [CapabilityStatus::Verified, '20 questions per minute, with Retry-After. Orders and player checks are free'],
            'errors' => [CapabilityStatus::Verified, 'Documented. No error means "out of stock"'],
            'sandbox' => [CapabilityStatus::NotSupported, 'Production only'],
        ],
        LimbloxService::SUPPLIER => [
            'authentication' => [CapabilityStatus::Verified, 'Bearer key'],
            'balance' => [CapabilityStatus::Verified, 'GET /balance, with the rest of the daily limit'],
            'catalogue' => [CapabilityStatus::NotSupported, 'No products. Every amount of Robux comes from one pool'],
            'stock_quantity' => [CapabilityStatus::Verified, 'GET /instant/stock, a pool that all customers share. Documentation only, no real answer yet'],
            'availability' => [CapabilityStatus::Verified, 'GET /instant/quote for one recipient'],
            'pricing' => [CapabilityStatus::Verified, 'USD, in the quote'],
            'order_submission' => [CapabilityStatus::Verified, 'One real order on 27 December 2026'],
            'order_status' => [CapabilityStatus::Verified, 'GET /orders/{id}'],
            'webhooks' => [CapabilityStatus::NotTested, 'Documented'],
            'rate_limits' => [CapabilityStatus::Verified, '120 reads and 10 writes per minute, with retryAfterMs'],
            'errors' => [CapabilityStatus::Verified, 'Every error has a tag. Only no_stock was seen for real'],
            'sandbox' => [CapabilityStatus::NotTested, 'Test keys give invented answers'],
        ],
        // From https://gamecore-api.tech/en/docs, read on 31 December 2026.
        GameCoreService::SUPPLIER => [
            'authentication' => [CapabilityStatus::NotTested, 'Header X-Api-Key'],
            'balance' => [CapabilityStatus::NotSupported, 'No endpoint is documented. Error 402 names the balance'],
            'catalogue' => [CapabilityStatus::NotTested, 'GET /b2b/catalog/games/roblox/products'],
            'stock_quantity' => [CapabilityStatus::NotSupported, 'No endpoint has a quantity'],
            'availability' => [CapabilityStatus::NotTested, 'Only products that can be ordered now are listed'],
            'pricing' => [CapabilityStatus::NotTested, 'USD, with the 5 % of GameCore already in it'],
            'order_submission' => [CapabilityStatus::NotTested, 'POST /b2b/orders with X-Idempotency-Key'],
            'order_status' => [CapabilityStatus::NotTested, 'GET /b2b/orders/{code}'],
            'webhooks' => [CapabilityStatus::NotTested, 'order.completed and order.failed, with a signature'],
            'rate_limits' => [CapabilityStatus::NotTested, '500 requests per minute and IP address, with Retry-After'],
            'errors' => [CapabilityStatus::NotTested, 'Documented, with a token at the start of the text'],
            'sandbox' => [CapabilityStatus::NotTested, 'Only accounts that were registered with Telegram have test orders'],
        ],
    ];

    /**
     * @return list<array{name: string, status: string, evidence: string}>
     */
    public static function of(string $supplier): array
    {
        return array_map(function (SupplierCapability $capability) use ($supplier): array {
            [$status, $evidence] = self::EVIDENCE[$supplier][$capability->value];

            return ['name' => $capability->value, 'status' => $status->value, 'evidence' => $evidence];
        }, SupplierCapability::cases());
    }
}
