<?php

return [
    'name' => 'NoCustPay Crypto',
    'description' => 'Pay with crypto through NoCustPay.',
    'invoice-name' => 'Crypto (USDT, USDC, ETH, BTC)',
    'option-name' => 'Crypto (USDT, USDC, ETH, BTC)',
    'pay-button' => 'Pay with NoCustPay',
    'pay-label' => 'Pay button label',
    'pay-label-desc' => 'The text on the payment button. Leave blank to use the default.',
    'api-key' => 'API key',
    'api-key-desc' => 'Needs the payments:write and payments:read permissions.',
    'webhook-secret' => 'Webhook signing secret',
    'webhook-secret-desc' => 'Copy it from the Webhooks page of the NoCustPay dashboard.',
    'sandbox' => 'Sandbox mode',
    'sandbox-desc' => 'Use your NoCustPay sandbox API key and webhook secret. Payments are simulated and no real money moves.',
    'webhook-url' => 'Webhook URL',
    'debug' => 'Debug log',
    'debug-desc' => 'Write request ids and payment statuses to the PHP error log. Errors are always logged.',
    'unavailable' => 'Crypto payment is unavailable right now, please choose another method.',
];
