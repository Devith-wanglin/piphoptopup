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
        // From https://nexus.amadeustech.dev/docs/api (version 1.12.3), read on 2 January 2027. Verified: real answers of 3 January 2027.
        GameCoreService::SUPPLIER => [
            'authentication' => [CapabilityStatus::Verified, 'Header Authorization: Shop, with the shop token'],
            'balance' => [CapabilityStatus::NotTested, 'GET /api/v2/shops/my/balance, in USD'],
            'catalogue' => [CapabilityStatus::Verified, 'GET /products for each category: cards in /api/v3, Robux by username only in the deprecated /api/v1'],
            'stock_quantity' => [CapabilityStatus::NotSupported, 'Only for products that are sold by quantity'],
            'availability' => [CapabilityStatus::Verified, 'Only products that can be ordered now are listed. `degraded` ones fail more often'],
            'pricing' => [CapabilityStatus::Verified, 'USD, with every fee already in it'],
            'order_submission' => [CapabilityStatus::NotTested, 'POST /orders in the version of the product, with our own number in externalId'],
            'order_status' => [CapabilityStatus::NotTested, 'GET /api/v3/orders/{id}'],
            'webhooks' => [CapabilityStatus::NotTested, 'statusChange, with a signature. Never repeated after an answer'],
            'rate_limits' => [CapabilityStatus::NotTested, 'None is documented for these questions'],
            'errors' => [CapabilityStatus::NotTested, 'Documented, with an errorCode'],
            'sandbox' => [CapabilityStatus::NotTested, 'A server of its own, nexus-sandbox.amadeustech.dev'],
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
