<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    */

    'disks' => [

        /*
        |--------------------------------------------------------------------------
        | LOCAL
        |--------------------------------------------------------------------------
        |
        | Internal application storage.
        |
        */

        'local' => [

            'driver' => 'local',

            /*
             | SECURITY: serve MUST remain false.
             | Root points to private portfolio storage — serve:true would
             | expose these files via the public storage/{path} route
             | with NO authentication. Downloads go through
             | FileController (auth middleware) only.
             */

            'root' => storage_path('app/private'),

            'serve' => false,

            'throw' => false,

            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | PRIVATE PORTFOLIO STORAGE
        |--------------------------------------------------------------------------
        |
        | Secure storage for uploaded financial files.
        | NEVER publicly exposed.
        |
        */

        'portfolios' => [

            'driver' => 'local',

            'root' => storage_path('app/private/portfolios'),

            'throw' => false,

            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | QUARANTINE
        |--------------------------------------------------------------------------
        |
        | Files storage:quarantine-orphans moved out of the disks above, kept
        | for 7 days. Outside app/private, so that the orphan audit does not
        | find them again, and outside app/public, which is the only storage
        | folder linked into the web root. Folders are created owner-only.
        |
        */

        'quarantine' => [

            'driver' => 'local',

            'root' => storage_path('app/quarantine'),

            'serve' => false,

            'throw' => false,

            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | PUBLIC STORAGE
        |--------------------------------------------------------------------------
        */

        'public' => [

            'driver' => 'local',

            'root' => storage_path('app/public'),

            'url' => rtrim(
                env('APP_URL', 'http://localhost'),
                '/'
            ).'/storage',

            'visibility' => 'public',

            'throw' => false,

            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | AMAZON S3
        |--------------------------------------------------------------------------
        */

        's3' => [

            'driver' => 's3',

            'key' => env('AWS_ACCESS_KEY_ID'),

            'secret' => env('AWS_SECRET_ACCESS_KEY'),

            'region' => env('AWS_DEFAULT_REGION'),

            'bucket' => env('AWS_BUCKET'),

            'url' => env('AWS_URL'),

            'endpoint' => env('AWS_ENDPOINT'),

            'use_path_style_endpoint' => env(
                'AWS_USE_PATH_STYLE_ENDPOINT',
                false
            ),

            'throw' => false,

            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    */

    'links' => [

        public_path('storage') => storage_path('app/public'),
    ],

];
