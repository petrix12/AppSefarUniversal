<?php

return [
    'enabled' => (bool) env('WHATSAPP_QR_ENABLED', false),
    'gateway_url' => env('WHATSAPP_QR_GATEWAY_URL', 'http://127.0.0.1:8791'),
    'shared_secret' => env('WHATSAPP_QR_SHARED_SECRET'),
];
