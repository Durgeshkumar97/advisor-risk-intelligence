<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | The app registers no API routes (the trial-start API was removed), so
    | nothing currently matches these paths. Restricting origins still
    | matters: the framework default of '*' also covers sanctum/csrf-cookie,
    | and a wildcard would let any site script requests against any API path
    | added later from a visitor's browser.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', 'https://risksignal.in,https://www.risksignal.in'))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
