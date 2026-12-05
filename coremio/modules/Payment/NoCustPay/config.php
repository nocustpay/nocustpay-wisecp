<?php

return [
    'meta' => [
        'name' => 'NoCustPay Crypto',
        'version' => '1.0.0',
        'logo' => 'logo.png',
        'card-storage-supported' => false,
        'auto-payment-supported' => false,
        'standard-card-form' => false,
        'embedded-pane' => true,
    ],
    'settings' => [
        'api_key' => '',
        'webhook_secret' => '',
        'sandbox' => 0,
        'pay_label' => '',
        'debug' => 0,
        'commission_rate' => 0,
        'force_convert_to' => 0,
        'accepted_countries' => [],
        'unaccepted_countries' => [],
    ],
];
