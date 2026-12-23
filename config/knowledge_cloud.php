<?php

$base = rtrim((string) env('APP_URL'), '/').'/auth/knowledge/';
$viewers = json_decode((string) env('KNOWLEDGE_DRIVE_VIEWERS', '{}'), true);

return [
    'google' => ['viewers' => is_array($viewers) ? $viewers : []],
    'onedrive' => [
        'client_id' => env('KNOWLEDGE_ONEDRIVE_CLIENT_ID'),
        'client_secret' => env('KNOWLEDGE_ONEDRIVE_CLIENT_SECRET'),
        'redirect_uri' => $base.'onedrive/callback',
    ],
    'notion' => [
        'client_id' => env('KNOWLEDGE_NOTION_CLIENT_ID'),
        'client_secret' => env('KNOWLEDGE_NOTION_CLIENT_SECRET'),
        'redirect_uri' => $base.'notion/callback',
    ],
];
