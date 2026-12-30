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

    // The shop is on another domain than the API. It reads the time of the server and how long to wait after a 429.
    'exposed_headers' => ['Date', 'Retry-After'],

    // Seconds. Without it, the browser asks for permission again before every request of a waiting customer.
    'max_age' => 7200,

    'supports_credentials' => true,

];
