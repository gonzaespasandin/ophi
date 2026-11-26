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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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


    // Suscripción premium de la app Android (Play Console + cuenta de servicio de Google Cloud).
    'google_play' => [
        'package_name' => env('GOOGLE_PLAY_PACKAGE', 'com.ophi.app'),
        'premium_product_id' => env('GOOGLE_PLAY_PREMIUM_PRODUCT', 'ophi_premium'),
        // Id de la oferta de prueba gratis en Play Console (también vale la etiqueta "trial").
        'trial_offer_id' => env('GOOGLE_PLAY_TRIAL_OFFER', 'prueba-gratis'),
        // Id del plan base anual en Play Console (el mensual es el otro plan base del mismo producto).
        'annual_base_plan_id' => env('GOOGLE_PLAY_ANNUAL_BASE_PLAN', 'anual'),
        // Plan hogar: premium para quien paga y 3 personas de su Hogar, al precio de 2 cuentas.
        'household_base_plan_id' => env('GOOGLE_PLAY_HOUSEHOLD_BASE_PLAN', 'hogar'),
        'household_annual_base_plan_id' => env('GOOGLE_PLAY_HOUSEHOLD_ANNUAL_BASE_PLAN', 'hogar-anual'),
        'service_account' => env('GOOGLE_PLAY_SERVICE_ACCOUNT'),
    ],

    // Avisos con la app cerrada (Firebase Cloud Messaging): ruta al JSON de la
    // cuenta de servicio del proyecto de Firebase. Sin configurar, no se manda nada.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

];
