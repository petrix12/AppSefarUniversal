<?php

return [
    // Uses the existing COS database queue and the selected application mailer.
    'enabled' => (bool) env('COS_STATUS_NOTIFICATIONS_ENABLED', true),
    'queue_connection' => 'cos',
    'queue' => 'cos-refresh',
];
