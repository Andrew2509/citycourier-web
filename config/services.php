<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // OrbitWA WhatsApp API (legacy)
    'orbitwa' => [
        'api_key'   => env('ORBITWA_API_KEY'),
        'base_url'  => env('ORBITWA_BASE_URL', 'https://orbitwaapi.site/api/v1'),
        'device_id' => env('ORBITWA_DEVICE_ID', 0),
    ],

    'komerce_payment' => [
        'api_key'      => env('KOMERCE_PAYMENT_API_KEY'),
        'env'          => env('KOMERCE_PAYMENT_ENV', 'sandbox'),
        'callback_key' => env('KOMERCE_PAYMENT_CALLBACK_KEY'),
        'base_url'     => env('KOMERCE_PAYMENT_ENV', 'sandbox') === 'production'
            ? 'https://api.collaborator.komerce.id/user'
            : 'https://api-sandbox.collaborator.komerce.id/user',
    ],

    // OVO integration. Sourced from Settings (DB) or fallback to env.
    // Alias env yang didukung (nama mengikuti konvensi partner OVO):
    //   OVO_ENVIRONMENT -> OVO_MODE          (mock | sandbox | production)
    //   OVO_BASE_URL    -> OVO_API_BASE_URL
    //   OVO_CHANNEL_ID  -> header X-CHANNEL-ID (opsional, bila diwajibkan OVO)
    'ovo' => [
        'mode'          => env('OVO_MODE') ?: env('OVO_ENVIRONMENT', 'mock'), // mock | sandbox | production
        'api_base_url'  => env('OVO_API_BASE_URL') ?: env('OVO_BASE_URL', 'https://api.ovo.id'),
        'client_id'     => env('OVO_CLIENT_ID', ''),
        'client_secret' => env('OVO_CLIENT_SECRET', ''),
        'partner_id'    => env('OVO_PARTNER_ID', ''),
        'merchant_id'   => env('OVO_MERCHANT_ID', ''),
        'channel_id'    => env('OVO_CHANNEL_ID', ''),
        'public_key'    => env('OVO_PUBLIC_KEY', ''),
        'private_key'   => env('OVO_PRIVATE_KEY', ''),
        'webhook_secret' => env('OVO_WEBHOOK_SECRET', ''),
    ],

    // DANA integration. Kredensial dikelola dari Admin > Pengaturan Provider DANA
    // (disimpan di tabel settings) — tidak dibaca dari env.
    'dana' => [
        // Default dokumentatif — value aktual dibaca dari tabel settings (DB)
        // melalui DanaService::providerConfig() (admin panel > Pengaturan Provider DANA).
        'mode'              => 'mock',   // mock | sandbox | production
        'env'               => 'mock',
        'authorization_url' => 'https://sandbox.dana.id/authorization',
        'api_base_url'      => 'https://api.sandbox.dana.id',
        'client_id'         => '',
        'client_secret'     => '',
        'merchant_id'       => '',
        'public_key'        => '',
        'private_key'       => '',
        'callback_url'      => '',
    ],

    // Fonnte WhatsApp API Integration
    // Docs: https://fonnte.com/
    'fonnte' => [
        'token'        => env('FONNTE_TOKEN'),
        'base_url'     => env('FONNTE_BASE_URL', 'https://api.fonnte.com'),
        'send_number'  => env('FONNTE_SEND_NUMBER', ''), // Optional: sender number (WA number registered on Fonnte)
    ],

    // WhatsApp Configuration
    // Provider: 'fonnte' | 'orbitwa' | 'mock'
    // Jika tidak diisi, akan otomatis memilih berdasarkan ketersediaan token
    'whatsapp' => [
        'provider' => env('WHATSAPP_PROVIDER', 'auto'), // auto, fonnte, orbitwa, mock
        'enabled'  => env('WHATSAPP_ENABLED', true),
    ],

    // TomTom Traffic API Integration (Flow v4 & Incidents v5) — key hanya di backend (.env)
    'tomtom' => [
        'api_key' => env('TOMTOM_API_KEY', ''),
        'base_url' => rtrim((string) env('TOMTOM_BASE_URL', 'https://api.tomtom.com'), '/'),
        'timeout_seconds' => (int) env('TOMTOM_TIMEOUT_SECONDS', 10),
        'flow_cache_ttl_seconds' => (int) env('TOMTOM_FLOW_CACHE_TTL', 60),
        'incidents_cache_ttl_seconds' => (int) env('TOMTOM_INCIDENTS_CACHE_TTL', 60),
        'tile_cache_ttl_seconds' => (int) env('TOMTOM_TILE_CACHE_TTL', 60),
    ],

    // OpenStreetMap Geocoding Providers (Photon, Nominatim, optional Pelias & Geoapify)
    'geocoding' => [
        'nominatim_base_url' => rtrim((string) env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'), '/'),
        'photon_base_url' => rtrim((string) env('PHOTON_BASE_URL', 'https://photon.komoot.io'), '/'),
        'pelias' => [
            'enabled' => filter_var(env('PELIAS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'base_url' => rtrim((string) env('PELIAS_BASE_URL', ''), '/'),
            'api_key' => (string) env('PELIAS_API_KEY', ''),
        ],
        'geoapify' => [
            'enabled' => filter_var(env('GEOAPIFY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'api_key' => (string) env('GEOAPIFY_API_KEY', ''),
        ],
        'user_agent' => (string) env('GEOCODING_USER_AGENT', 'CityCourierBackend/1.0 (https://www.neonflux.my.id)'),
        'timeout_seconds' => (int) env('GEOCODING_TIMEOUT_SECONDS', 15),
    ],

    'apk_upload' => [
        'secret' => (string) env('APK_UPLOAD_SECRET', ''),
    ],

];
