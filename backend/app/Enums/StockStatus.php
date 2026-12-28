<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the last check says about a product of a supplier. The health of the supplier is something else, see SupplierHealth.
 *
 * `Unknown` and `ApiError` say nothing about the stock, so they must never be read as sold out.
 */
enum StockStatus: string
{
    case InStock = 'IN_STOCK';
    case LowStock = 'LOW_STOCK';
    case OutOfStock = 'OUT_OF_STOCK';
    case Unknown = 'UNKNOWN';
    case ApiError = 'API_ERROR';
}
