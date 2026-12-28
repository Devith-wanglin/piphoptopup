<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\InventoryAlert;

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

    public static function text(InventoryAlert $alert): string
    {
        $context = $alert->context ?? [];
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

            $lines[] = "{$label}: <code>".e((string) $value).'</code>';
        }

        return implode("\n", $lines);
    }
}
