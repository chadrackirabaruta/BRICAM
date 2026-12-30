<?php

return [
    'gateway' => env('CARD_GATEWAY', 'pesapal'),
    'mode' => env('PESAPAL_MODE', 'test'),
    'ipn_url' => env('PESAPAL_IPN_URL'),
    'ipn_id' => env('PESAPAL_IPN_ID'),
    'test' => ['key' => env('PESAPAL_TEST_KEY'), 'secret' => env('PESAPAL_TEST_SECRET')],
    'live' => ['key' => env('PESAPAL_LIVE_KEY'), 'secret' => env('PESAPAL_LIVE_SECRET')],
];
