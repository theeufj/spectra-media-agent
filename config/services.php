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

    'portal_analytics' => [
        'measurement_id' => env('PORTAL_GA4_MEASUREMENT_ID'),
        'clarity_project_id' => env('PORTAL_CLARITY_PROJECT_ID'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        // Verifies inbound reply webhooks — see ResendInboundController.
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
        'key' => env('RESEND_API_KEY'),
        'inbound_api_key' => env('RESEND_INBOUND_API_KEY'),
        'real_property_ads_key' => env('RESEND_REAL_PROPERTY_ADS_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
    ],

    /*
     * Where a billing failure is emailed. A provider that stops for money is
     * fixed in two minutes by a human with a card, so the only thing that
     * matters is how fast that human hears about it — a prepaid balance ran dry
     * and took every AI path down for over a day without anyone knowing.
     */
    'billing_alert_email' => env('BILLING_ALERT_EMAIL', 'theeufj@gmail.com'),

    /*
     * xAI direct, rather than Grok resold through OpenRouter.
     *
     * One less party between us and the models we actually use. OpenRouter's
     * prepaid balance running dry returned 402 on every image call and pushed
     * the whole load onto Gemini until that rate-limited too; a direct account
     * is one fewer balance to run dry and one fewer hop to debug.
     */
    'xai' => [
        'api_key' => env('XAI_API_KEY'),
        // Admins are alerted when the prepaid credit balance drops below this.
        'low_credit_alert' => env('XAI_LOW_CREDIT_ALERT', 10),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        // Admins are alerted when the prepaid credit balance drops below this.
        'low_credit_alert' => env('OPENROUTER_LOW_CREDIT_ALERT', 10),
    ],

    'runway' => [
        'api_key' => env('RUNWAY_API_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Configure both agent clients together. Identity and tool reads use separate clients.
    'agent_google_login' => [
        'client_id' => env('AGENT_GOOGLE_LOGIN_CLIENT_ID'),
        'client_secret' => env('AGENT_GOOGLE_LOGIN_CLIENT_SECRET'),
    ],

    'agent_hubspot' => [
        'client_id' => env('AGENT_HUBSPOT_CLIENT_ID'),
        'client_secret' => env('AGENT_HUBSPOT_CLIENT_SECRET'),
    ],

    // Organic posting uses owner-granted Page tokens. The system user for advertising stays separate.
    'agent_meta_publish' => [
        'client_id' => env('AGENT_META_PUBLISH_CLIENT_ID', env('FACEBOOK_APP_ID')),
        'client_secret' => env('AGENT_META_PUBLISH_CLIENT_SECRET', env('FACEBOOK_APP_SECRET')),
    ],

    'agent_google_business' => [
        'client_id' => env('AGENT_GOOGLE_BUSINESS_CLIENT_ID'),
        'client_secret' => env('AGENT_GOOGLE_BUSINESS_CLIENT_SECRET'),
    ],

    'agent_google' => [
        'client_id' => env('AGENT_GOOGLE_CLIENT_ID'),
        'client_secret' => env('AGENT_GOOGLE_CLIENT_SECRET'),
    ],

    // Reporting has its own consent screens, separate from login and campaign management.
    'agent_ads' => [
        'google_ads' => [
            'reporting_enabled' => env('AGENT_GOOGLE_ADS_REPORTING_ENABLED'),
            'test_owner_id' => env('AGENT_GOOGLE_ADS_TEST_OWNER_ID'),
            'client_id' => env('AGENT_GOOGLE_ADS_CLIENT_ID'),
            'client_secret' => env('AGENT_GOOGLE_ADS_CLIENT_SECRET'),
        ],
        'microsoft_ads' => [
            'reporting_enabled' => env('AGENT_MICROSOFT_ADS_REPORTING_ENABLED'),
            'setup_workspace_uuid' => env('AGENT_MICROSOFT_ADS_SETUP_WORKSPACE_UUID'),
            'client_id' => env('AGENT_MICROSOFT_ADS_CLIENT_ID'),
            'client_secret' => env('AGENT_MICROSOFT_ADS_CLIENT_SECRET'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_OAUTH_CLIENT_ID'),
        'client_secret' => env('GOOGLE_OAUTH_CLIENT_SECRET'),
        'redirect' => '/auth/google/callback',
        'gemini_api_key' => env('GOOGLE_GEMINI_API_KEY', env('GEMINI_API_KEY')),
        'project_id' => env('GOOGLE_CLOUD_PROJECT'),
        'location' => env('GOOGLE_CLOUD_LOCATION', 'us-central1'),
        'credentials_path' => env('GOOGLE_APPLICATION_CREDENTIALS'),
        // Custom Search API for competitor discovery
        'search_api_key' => env('GOOGLE_SEARCH_API_KEY'),
        'search_engine_id' => env('GOOGLE_SEARCH_ENGINE_ID'),
        // Google Ads API version — update here when upgrading the SDK.
        // PHP namespaces (e.g. Google\Ads\GoogleAds\Lib\V26) must be kept in sync manually.
        // This setting documents the version; it does not select SDK namespaces.
        'ads_api_version' => env('GOOGLE_ADS_API_VERSION', 'V26'),
    ],

    // YouTube Data API v3 — used to upload generated videos before linking to PMax asset groups.
    // Requires a refresh token with scope: https://www.googleapis.com/auth/youtube.upload
    // Generate once via the Google OAuth playground and set in .env.
    'youtube' => [
        'client_id' => env('GOOGLE_YOUTUBE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_YOUTUBE_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_YOUTUBE_REFRESH_TOKEN'),
    ],

    // Platform-managed Google Tag Manager (service account — no per-user OAuth needed)
    'gtm' => [
        // Refresh token for the PLATFORM's Google account with GTM edit+publish scopes.
        // Generate once via: php artisan gtm:generate-token
        'platform_refresh_token' => env('GTM_PLATFORM_REFRESH_TOKEN'),
        // The GTM Account ID under which per-customer containers are created.
        'platform_account_id' => env('GTM_PLATFORM_ACCOUNT_ID'),
        // Google identity behind the platform token; customers grant it account
        // Administrator (permission verification) and container Publish access.
        'platform_email' => env('GTM_PLATFORM_EMAIL'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_APP_ID'),
        'client_secret' => env('FACEBOOK_APP_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI', '/auth/facebook/callback'),
        'config_id' => env('FACEBOOK_CONFIG_ID'),
        // Single source of truth for the Graph API version. Meta retires versions on a
        // ~2-year cycle; keep every FacebookAds service aligned here (v18.0 is retired).
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v22.0'),

        // Platform Business Manager (Path A — zero OAuth for new clients)
        // Create at business.facebook.com → System Users → Generate Token
        'business_manager_id' => env('FACEBOOK_BUSINESS_MANAGER_ID'),
        'system_user_token' => env('FACEBOOK_SYSTEM_USER_TOKEN'),
        // Platform Facebook Page used as the ad publisher for all customer campaigns.
        // Customers do NOT need their own Facebook Page.
        'page_id' => env('FACEBOOK_PAGE_ID'),
        // Spectra's own Meta Pixel ID for tracking own-site conversions (sitetospend.com).
        // Set this to the pixel ID from Spectra's BM that fires on sitetospend.com.
        'spectra_pixel_id' => env('FACEBOOK_SPECTRA_PIXEL_ID'),
    ],

    'stripe' => [
        'model' => App\Models\User::class,
        'key' => env('STRIPE_PUBLISHABLE_KEY', env('STRIPE_KEY')),
        'secret' => env('STRIPE_SECRET_KEY', env('STRIPE_SECRET')),
        'webhook' => [
            'secret' => env('STRIPE_WEBHOOK_SECRET'),
            'tolerance' => env('STRIPE_WEBHOOK_TOLERANCE', 300),
        ],
        'ad_spend_price_id' => env('STRIPE_AD_SPEND_PRICE_ID'),
        'starter_price_id' => env('STRIPE_STARTER_PRICE_ID', 'price_1TFYotClfeR0n0yLuE5IjLuI'),
        // One-and-done Google Ads setup: a single charge, always in USD
        // regardless of the Cashier default currency.
        'setup_fee_usd_cents' => (int) env('STRIPE_SETUP_FEE_USD_CENTS', 99900),
    ],

    'cloudflare' => [
        'turnstile_site_key' => env('CLOUDFLARE_TURNSTILE_SITE_KEY'),
        'turnstile_secret_key' => env('CLOUDFLARE_TURNSTILE_SECRET_KEY'),
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'workers_ai_token' => env('CLOUDFLARE_WORKERS_AI_TOKEN'),
    ],

    'firecrawl' => [
        'api_key' => env('FIRECRAWL_API_KEY'),
    ],

    'moz' => [
        'api_key' => env('MOZ_API_KEY'),
    ],

];
