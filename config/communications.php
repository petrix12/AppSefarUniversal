<?php

return [
    'reply_to' => env('COMMUNICATIONS_REPLY_TO', 'app@sefaruniversal.eu'),
    'imap' => [
        'host' => env('COMMUNICATIONS_IMAP_HOST'), 'port' => (int) env('COMMUNICATIONS_IMAP_PORT', 993),
        'username' => env('COMMUNICATIONS_IMAP_USERNAME', 'app@sefaruniversal.eu'),
        'password' => env('COMMUNICATIONS_IMAP_PASSWORD'), 'folder' => env('COMMUNICATIONS_IMAP_FOLDER', 'INBOX'),
        'lookback_days' => 7, 'limit' => 50,
    ],
    'channels' => ['email' => 'Correo', 'instagram' => 'Instagram', 'whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'telegram' => 'Telegram'],
    'negative_alert_recipients' => [
        'atejeda@sefarvzla.com', 'admin.sefar@sefarvzla.com', 'admin.presidencia@sefarvzla.com',
        'crisantoantonio@gmail.com', 'crisantoantonio@sefarvzla.com', 'presupuestossefar@sefarvzla.com',
    ],
    'ai_min_confidence' => 85,
    'max_ai_replies_per_day' => 5,
    'followup_interested' => [
        'crisantoantonio@sefarvzla.com','crisantoantonio@gmail.com','atejeda@sefarvzla.com','aux.rrhh@sefarvzla.com',
        'admin.presidencia@sefarvzla.com','gflorez@sefarvzla.com','admin.sefar@sefarvzla.com','presupuestossefar@sefarvzla.com',
        'sistemasccs@sefarvzla.com','automatizacion@sefaruniversal.com',
    ],
];
