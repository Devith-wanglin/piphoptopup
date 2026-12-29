<?php

declare(strict_types=1);

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Answers may use the session cookie of a customer, so a wildcard is dropped: it would let every website read them.
    // Empty means that no other origin may read them. The shop itself is on the same origin and needs no entry.
    'allowed_origins' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173'))),
        fn (string $origin): bool => $origin !== '' && ! str_contains($origin, '*'),
    )),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
