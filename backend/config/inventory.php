<?php

declare(strict_types=1);

return [

    // Whether the scheduler checks the stock of the suppliers. The button in the admin panel works without it.
    'sync_enabled' => (bool) env('INVENTORY_SYNC_ENABLED', false),

    // Manual-first supplier routing (D3, D4, D5). Keep false until the owner has verified 2FA in production.
    'routing' => [
        'enabled' => (bool) env('INVENTORY_ROUTING_ENABLED', false),
    ],

    // Before the QR of an order and before an order is sent to a supplier: off does nothing, log only writes
    // inventory.guard to the log, enforce blocks. Start with log and look at the log before enforce.
    'guard' => env('INVENTORY_GUARD', 'off'),

    // Every number is in minutes. After a failure, the wait starts at `retry` and doubles up to `max_retry`.
    // The data is old after `fresh`, which leaves room for at least one missed check.
    'suppliers' => [
        // New prices come three times a day. Each of the four price lists is a request of its own.
        'topix' => ['every' => 30, 'fresh' => 90, 'retry' => 5, 'max_retry' => 30],
        'limblox' => ['every' => 1, 'fresh' => 5, 'retry' => 1, 'max_retry' => 15],
        'gamecore' => ['every' => 1, 'fresh' => 5, 'retry' => 1, 'max_retry' => 15],
    ],

    // In Robux, of the pool that all customers of LimbLox share. This is our largest package.
    'limblox_low_stock' => 5000,

    // In USD. When our balance at a supplier is lower, the admin gets an alert. The admin panel can change both.
    'low_balance_usd' => [
        'topix' => (float) env('TOPIX_LOW_BALANCE_THRESHOLD', 5),
        'limblox' => (float) env('LIMBLOX_LOW_BALANCE_THRESHOLD', 5),
        'gamecore' => (float) env('GAMECORE_LOW_BALANCE_THRESHOLD', 5),
    ],

    // Of the 20 questions per minute that Topix allows, these stay for open orders and for customers who are ordering.
    'topix_reserved_questions' => 12,

    'alerts' => [
        // An open alert that is seen again does not send another message before this many minutes have passed.
        'cooldown_minutes' => (int) env('INVENTORY_ALERT_COOLDOWN_MINUTES', 60),
        // A paid order that waits longer than this for its supplier opens a stuck-order alert.
        'stuck_order_minutes' => (int) env('INVENTORY_STUCK_ORDER_MINUTES', 25),
        // A failed Telegram delivery is tried again after 1, 2, 4 ... minutes, at most every 60 minutes.
        'retry_base_minutes' => 1,
        'retry_max_minutes' => 60,
    ],

];
