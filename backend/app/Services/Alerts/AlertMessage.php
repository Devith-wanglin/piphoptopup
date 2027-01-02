<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Enums\AlertType;
use App\Models\InventoryAlert;
use App\Services\Suppliers\GameCoreService;

/**
 * The text of the Telegram message of an alert. Every value goes through e(), because Telegram reads HTML.
 */
class AlertMessage
{
    /**
     * @var array<string, string>
     */
    private const array LABELS = [
        'supplier' => 'Supplier',
        'product_code' => 'Product',
        'package' => 'Package',
        'status' => 'Stock',
        'previous_status' => 'Before',
        'reason' => 'Reason',
        'quantity' => 'Quantity',
        'is_shared_pool' => 'Shared pool',
        'health' => 'Health',
        'previous_health' => 'Before',
        'last_error' => 'Last error',
        'scope' => 'Price list',
        'error_category' => 'Problem',
        'consecutive_failures' => 'Failed checks in a row',
        'order_number' => 'Order',
        'order_status' => 'Order status',
        'paid_at' => 'Paid at',
        'age_minutes' => 'Waiting (minutes)',
    ];

    /**
     * What customers cannot buy without money at this supplier.
     *
     * @var array<string, string>
     */
    private const array GAMES = ['topix' => 'MLBB / Free Fire', 'limblox' => 'Roblox', 'gamecore' => 'Roblox'];

    public static function text(InventoryAlert $alert): string
    {
        $context = $alert->context ?? [];

        if ($alert->type->isBalance()) {
            return self::balance($alert, $context);
        }

        $lines = [
            '<b>'.e('🔔 ['.config('app.name').'] '.$alert->type->title()).'</b>',
            'Severity: <code>'.e($alert->severity->value).'</code>',
        ];

        $values = [
            'supplier' => $context['supplier'] ?? $alert->supplier?->code,
            'product_code' => $context['product_code'] ?? $alert->supplierProduct?->product_code,
            'package' => $context['package'] ?? $alert->package?->name,
            ...$context,
        ];

        foreach (self::LABELS as $key => $label) {
            $value = $values[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }

            $lines[] = "{$label}: <code>".e($value === GameCoreService::SUPPLIER ? GameCoreService::NAME : (string) $value).'</code>';
        }

        return implode("\n", $lines);
    }

    /**
     * In Khmer and English, because the owner reads it on the phone and has to act on it.
     *
     * @param  array<string, mixed>  $context
     */
    private static function balance(InventoryAlert $alert, array $context): string
    {
        $isLow = $alert->type === AlertType::LowBalance;
        $supplier = $alert->supplier?->name ?? (string) ($context['supplier'] ?? '');
        $lines = [
            '<b>'.e(($isLow ? '🔴' : '🟢').' ['.config('app.name').'] '.$alert->type->title()).'</b>',
            'អ្នកផ្គត់ផ្គង់ / Supplier: <code>'.e($supplier).'</code>',
            'សមតុល្យ / Balance: <code>$'.e((string) $context['balance_usd']).'</code>',
            'កម្រិតជូនដំណឹង / Alert limit: <code>$'.e((string) $context['limit_usd']).'</code>',
            'ហ្គេម / Games: <code>'.e(self::GAMES[$context['supplier'] ?? ''] ?? '-').'</code>',
        ];

        if ($isLow) {
            $lines[] = e("សូមបញ្ចូលលុយទៅ wallet របស់ {$supplier} ឥឡូវនេះ ដើម្បីកុំឱ្យការលក់ឈប់។");
            $lines[] = e("Please top up the {$supplier} wallet now, so that the sale does not stop.");
        }

        return implode("\n", $lines);
    }
}
