<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            /*
             * URL RELATIF, bukan APP_URL.'/storage'.
             *
             * Seluruh pemakainya adalah <img src> di halaman yang disajikan
             * aplikasi ini sendiri (logo desa, foto perangkat, sampul berita),
             * jadi lintasan relatif selalu menunjuk tempat yang benar. URL
             * absolut dari APP_URL tidak: begitu APP_URL tidak sama persis
             * dengan host yang sedang dibuka — porta berbeda saat
             * pengembangan, `www.` yang hilang, http vs https — gambarnya
             * menjadi lintas-asal dan DIBLOKIR oleh `img-src 'self'` pada
             * Content-Security-Policy (App\Http\Middleware\SecurityHeaders).
             *
             * Bentuk kegagalannya mahal: berkas tersimpan dengan benar, tidak
             * ada galat di log aplikasi, tidak ada pesan di layar — hanya
             * gambar yang tidak muncul, dan satu-satunya petunjuk ada di
             * konsol peramban. Ditemui persis begitu saat menguji unggahan
             * logo desa.
             */
            'url' => '/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
