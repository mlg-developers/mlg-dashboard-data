<?php

return [
    'api_key'    => env('SMS_API_KEY', ''),
    'api_secret' => env('SMS_API_SECRET', ''),
    'sender_id'  => env('SMS_SENDER_ID', 'MLOGANZILA'),
    // A number that already received an SMS in the last N hours is skipped (0 = switch the check off)
    'recent_hours' => (int) env('SMS_RECENT_HOURS', 24),
    'base_url'   => env('SMS_BASE_URL', 'https://messaging.kilakona.co.tz/api/v1/vendor/message'),
];
