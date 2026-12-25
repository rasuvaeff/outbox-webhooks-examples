<?php

declare(strict_types=1);

return [
    // Where the partner receives `order.placed`, and the `whsec_…` secret the
    // two sides share. A real application keeps these per partner in a table.
    'url' => env('WEBHOOK_URL', 'http://127.0.0.1:8099/'),
    'secret' => env('WEBHOOK_SECRET', 'whsec_ZGVtby1zZWNyZXQtZGVtby1zZWNyZXQ='),

    // How long a message whose delivery failed waits before the next attempt.
    'retry_delay' => (int) env('OUTBOX_RETRY_DELAY', 60),
    'max_attempts' => 5,
];
