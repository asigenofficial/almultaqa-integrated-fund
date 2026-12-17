<?php

return [
    'database' => env('SHARED_DATABASE', true),
    'auth_url' => env('SHARED_AUTH_URL'),
    'portal_url' => env('SHARED_PORTAL_URL', 'http://localhost:4000'),
    'session_hours' => (int) env('SHARED_SESSION_HOURS', 8),
];
