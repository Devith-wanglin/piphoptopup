<?php

declare(strict_types=1);

return [

    // Whether the scheduler checks the stock of the suppliers. The button in the admin panel works without it.
    'sync_enabled' => (bool) env('INVENTORY_SYNC_ENABLED', false),

    // Before the QR of an order and before an order is sent to a supplier: off does nothing, log only writes
    // inventory.guard to the log, enforce blocks. Start with log and look at the log before enforce.
    'guard' => env('INVENTORY_GUARD', 'off'),

    // Every number is in minutes. After a failure, the wait starts at `retry` and doubles up to `max_retry`.
    // The data is old after `fresh`, which leaves room for at least one missed check.
    'suppliers' => [
        // New prices come three times a day. Each of the four price lists is a request of its own.
        'topix' => ['every' => 30, 'fresh' => 90, 'retry' => 5, 'max_retry' => 30],
        'limblox' => ['every' => 1, 'fresh' => 5, 'retry' => 1, 'max_retry' => 15],
    ],

    // In Robux, of the pool that all customers of LimbLox share. This is our largest package.
    'limblox_low_stock' => 5000,

    // Of the 20 questions per minute that Topix allows, these stay for open orders and for customers who are ordering.
    'topix_reserved_questions' => 12,

];
