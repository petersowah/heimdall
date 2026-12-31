<?php

return [
    'path' => env('HEIMDALL_PATH', 'heimdall'),

    'middleware' => ['web', 'auth'],

    'domain' => null,

    'alert_emails' => env('HEIMDALL_ALERT_EMAILS', ''),

    'schedule' => env('HEIMDALL_SCHEDULE', true),

    'expiry_check_hours' => env('HEIMDALL_EXPIRY_CHECK_HOURS', 6),

    'uptime_failure_threshold' => env('HEIMDALL_UPTIME_FAILURE_THRESHOLD', 3),

    'alert_cooldown_hours' => env('HEIMDALL_ALERT_COOLDOWN_HOURS', 24),

    'allow_private_hosts' => env('HEIMDALL_ALLOW_PRIVATE_HOSTS', false),
];
