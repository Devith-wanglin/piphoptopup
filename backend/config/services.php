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

    // mock | live, see App\Support\ServiceMode. Outside production, a missing value means mock.
    'mode' => env('SERVICE_MODE'),

    'mlbb' => [
        'lookup_driver' => env('MLBB_LOOKUP_DRIVER', 'mock'),
    ],

    'freefire' => [
        'lookup_driver' => env('FREE_FIRE_LOOKUP_DRIVER', 'mock'),
    ],

    'roblox' => [
        'lookup_driver' => env('ROBLOX_LOOKUP_DRIVER', 'mock'),
        'pin_driver' => env('ROBLOX_PIN_DRIVER', 'mock'),
        'pin_supplier' => env('ROBLOX_PIN_SUPPLIER', 'stock'),
        'stock_group_url' => env('ROBLOX_STOCK_GROUP_URL'),
        // Who sends Robux Send. Empty means the same as SUPPLIER_DRIVER. Gift cards always come from Topix.
        'supplier_driver' => env('ROBLOX_SUPPLIER_DRIVER', ''),
    ],

    'supplier' => [
        'driver' => env('SUPPLIER_DRIVER', 'mock'),
        'markup_percent' => (float) env('SUPPLIER_MARKUP_PERCENT', 10),
    ],

    // The suppliers. SupplierClient knows which of these settings each of them needs.
    'fazercards' => [
        'base_url' => env('FAZERCARDS_BASE_URL') ?: 'https://api.fzr.cards/api/v2',
        'api_key' => env('FAZERCARDS_API_KEY'),
    ],

    'nexus' => [
        'base_url' => env('NEXUS_BASE_URL') ?: 'https://thenexus.store/api/reseller/v1',
        'api_key' => env('NEXUS_API_KEY'),
    ],

    'smileone' => [
        // No default: the address decides the region, and the product ids are different in every region.
        'base_url' => env('SMILE_ONE_BASE_URL'),
        'uid' => env('SMILE_ONE_UID'),
        'email' => env('SMILE_ONE_EMAIL'),
        'api_key' => env('SMILE_ONE_API_KEY'),
    ],

    'topix' => [
        'base_url' => env('TOPIX_BASE_URL') ?: 'https://api.topix.one',
        'api_key' => env('TOPIX_API_KEY'),
        'webhook_secret' => env('TOPIX_WEBHOOK_SECRET'),
        // Topix refuses every request from a domain that is not registered in our account there.
        'origin' => env('TOPIX_ORIGIN') ?: 'https://piphoptopup.com.de',
        'prefix' => env('TOPIX_PREFIX') ?: 'TOPUKH',
        'allow_mock_payments' => env('TOPIX_ALLOW_MOCK_PAYMENTS', false),
    ],

    'limblox' => [
        'base_url' => env('LIMBLOX_BASE_URL') ?: 'https://limblox.com/api/v1',
        'api_key' => env('LIMBLOX_API_KEY'),
        'webhook_secret' => env('LIMBLOX_WEBHOOK_SECRET'),
    ],

    // The Nexus Shop API of Amadeus Tech: Roblox gift cards, and Robux by username while Limblox cannot send them. See
    // Docs/integrations/gamecore.md. `nexus` is another company.
    'gamecore' => [
        'enabled' => (bool) env('GAMECORE_ENABLED', false),
        'base_url' => env('GAMECORE_BASE_URL') ?: 'https://nexus.amadeustech.dev',
        'api_key' => env('GAMECORE_API_KEY'),
    ],

    'telegram' => [
        // Without TG_DRIVER, alerts are sent as soon as there is a bot and a chat. Production never only writes them to a log.
        'driver' => env('TG_DRIVER') ?: (env('APP_ENV') === 'production' || (env('TELEGRAM_BOT_TOKEN') && env('TELEGRAM_ADMIN_CHAT_ID'))
            ? 'real'
            : 'log'),
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'admin_chat_id' => env('TELEGRAM_ADMIN_CHAT_ID'),
        // Messages about paid and delivered orders. A failed delivery is always reported.
        'order_alerts' => (bool) env('TELEGRAM_ORDER_ALERTS_ENABLED', true),
    ],

    'bakong' => [
        'driver' => env('BAKONG_DRIVER', 'mock'),
        'mock_paid' => env('BAKONG_MOCK_PAID', false),
        'api_url' => env('BAKONG_API_URL', 'https://api-bakong.nbc.gov.kh'),
        'token' => env('BAKONG_TOKEN'),
        'account_id' => env('BAKONG_ACCOUNT_ID'),
        'merchant_name' => env('BAKONG_MERCHANT_NAME'),
        'merchant_city' => env('BAKONG_MERCHANT_CITY', 'Phnom Penh'),
        'exchange_rate' => (float) env('BAKONG_EXCHANGE_RATE', 4000),
    ],

    // Who takes the payments with ABA Pay: payway, or empty to turn it off.
    'aba' => [
        'driver' => env('ABA_DRIVER', 'payway'),
    ],

    // ABA PayWay. The money goes to the account of this merchant profile.
    'payway' => [
        'base_url' => env('PAYWAY_BASE_URL') ?: 'https://checkout-sandbox.payway.com.kh',
        'merchant_id' => env('PAYWAY_MERCHANT_ID'),
        // Signs every request. PayWay calls it the public key, but it is a secret.
        'api_key' => env('PAYWAY_API_KEY'),
        'callback_url' => env('PAYWAY_CALLBACK_URL'),
        'success_url' => env('PAYWAY_SUCCESS_URL'),
    ],

    // Used with BAKONG_DRIVER=anajakpay. Its QR must pay into BAKONG_ACCOUNT_ID.
    'anajakpay' => [
        'base_url' => env('ANAJAKPAY_BASE_URL') ?: 'https://anajakpay.com',
        // The "Profile ID" in the portal. It is a part of every address, so never write an address to the log.
        'api_key' => env('ANAJAKPAY_API_KEY'),
        'secret_key' => env('ANAJAKPAY_SECRET_KEY'),
        'timeout' => (int) (env('ANAJAKPAY_TIMEOUT') ?: 10),
    ],

];
