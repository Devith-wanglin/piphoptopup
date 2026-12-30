<?php

declare(strict_types=1);

namespace App\Enums;

enum AlertType: string
{
    case LowStock = 'low_stock';
    case OutOfStock = 'out_of_stock';
    case StockRestored = 'stock_restored';
    case SupplierDegraded = 'supplier_degraded';
    case SupplierUnavailable = 'supplier_unavailable';
    case SupplierRecovered = 'supplier_recovered';
    case SyncFailure = 'sync_failure';
    case OrderStuck = 'order_stuck';
    case LowBalance = 'low_balance';
    case BalanceRestored = 'balance_restored';

    public function severity(): AlertSeverity
    {
        return match ($this) {
            self::LowStock, self::SyncFailure => AlertSeverity::Medium,
            self::OutOfStock, self::SupplierDegraded, self::LowBalance => AlertSeverity::High,
            self::StockRestored, self::SupplierRecovered, self::BalanceRestored => AlertSeverity::Low,
            self::SupplierUnavailable, self::OrderStuck => AlertSeverity::Critical,
        };
    }

    /**
     * The title of the Telegram message.
     */
    public function title(): string
    {
        return match ($this) {
            self::LowStock => 'Stock is low',
            self::OutOfStock => 'Out of stock',
            self::StockRestored => 'Stock is back',
            self::SupplierDegraded => 'Supplier API has problems',
            self::SupplierUnavailable => 'Supplier API is unavailable',
            self::SupplierRecovered => 'Supplier API works again',
            self::SyncFailure => 'Stock check failed',
            self::OrderStuck => 'Paid order is stuck',
            self::LowBalance => 'សមតុល្យអ្នកផ្គត់ផ្គង់ជិតអស់ / Low supplier balance',
            self::BalanceRestored => 'សមតុល្យត្រូវបានបញ្ចូលឡើងវិញ / Balance Restored',
        };
    }

    public function isStock(): bool
    {
        return in_array($this, [self::LowStock, self::OutOfStock, self::StockRestored], true);
    }

    public function isBalance(): bool
    {
        return in_array($this, [self::LowBalance, self::BalanceRestored], true);
    }

    /**
     * Good news. It is sent once and never repeated.
     */
    public function isRecovery(): bool
    {
        return in_array($this, [self::StockRestored, self::SupplierRecovered, self::BalanceRestored], true);
    }

    public function isSupplierHealth(): bool
    {
        return in_array($this, [self::SupplierDegraded, self::SupplierUnavailable, self::SupplierRecovered], true);
    }
}
