<?php

declare(strict_types=1);

namespace App\Enums;

enum SupplierCapability: string
{
    case Authentication = 'authentication';
    case Balance = 'balance';
    case Catalogue = 'catalogue';
    case StockQuantity = 'stock_quantity';
    case Availability = 'availability';
    case Pricing = 'pricing';
    case OrderSubmission = 'order_submission';
    case OrderStatus = 'order_status';
    case Webhooks = 'webhooks';
    case RateLimits = 'rate_limits';
    case Errors = 'errors';
    case Sandbox = 'sandbox';
}
