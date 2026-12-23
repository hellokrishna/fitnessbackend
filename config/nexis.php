<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    // Read by SuperAdminSeeder only.
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
        'name' => env('SUPERADMIN_NAME', 'Administrator'),
    ],
    // Policy values the product owner must confirm (spec §20.1). Override through the environment.
    'missed_grace_days' => (int) env('NEXIS_MISSED_GRACE_DAYS', 1),
    'workout_reminder_hour' => (int) env('NEXIS_WORKOUT_REMINDER_HOUR', 7), // client's local time
    'session_reminder_minutes' => (int) env('NEXIS_SESSION_REMINDER_MINUTES', 60),
    'invite_ttl_days' => (int) env('NEXIS_INVITE_TTL_DAYS', 14),
    // Reward points. value_minor is what one point takes off a price (100 = Rs 1).
    'points' => [
        'value_minor' => (int) env('NEXIS_POINT_VALUE_MINOR', 100),
        'max_percent' => (int) env('NEXIS_POINT_MAX_PERCENT', 50), // the most of one invoice that points can cover
        'trainer_referral' => (int) env('NEXIS_POINTS_TRAINER_REFERRAL', 500),
        'trainer_welcome' => (int) env('NEXIS_POINTS_TRAINER_WELCOME', 200),
    ],
];
