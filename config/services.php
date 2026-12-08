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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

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

    // Google Search Console site-verification token — the string from the
    // <meta name="google-site-verification" content="..."> tag. Setting this
    // renders the meta tag from the SEO component; you can also (or instead)
    // drop the googleXXXX.html file into /public/ for file-based verification.
    'google' => [
        'site_verification' => env('GOOGLE_SITE_VERIFICATION'),
    ],

    // Gotenberg (Chromium-as-a-service) renders the participation certificate
    // PDFs. Locally: `docker run --rm -p 3000:3000 gotenberg/gotenberg:8`.
    // In the docker-compose production stack: service named "gotenberg" on
    // the internal network, so GOTENBERG_URL=http://gotenberg:3000.
    'gotenberg' => [
        'url' => env('GOTENBERG_URL', 'http://localhost:3000'),
        'timeout' => (int) env('GOTENBERG_TIMEOUT', 30),
    ],

    // Paystack (card gateway). Tune Up Precision rides on Charsley Digital's
    // Paystack merchant account and settles to Dirk's bank account via a
    // Paystack subaccount (ACCT_…) — see config/paystack.php and
    // App\Support\PaystackSettings for the subaccount code. Test keys start
    // sk_test_/pk_test_ and are safe in local .env; live keys (sk_live_/
    // pk_live_) only ever sit in the server .env. Leaving secret_key blank
    // disables the "Pay by card" button and keeps checkout on EFT.
    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        // Paystack signs webhooks with the secret key by default. Set this
        // only if a dedicated signing secret is issued; blank falls back
        // to secret_key (see PaystackClient::webhookSigningSecret()).
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'currency' => env('PAYSTACK_CURRENCY', 'ZAR'),
    ],

];
