<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    // Nexis Fitness shop. The API origin is the Laravel backend, not the Next.js site.
    'market_url' => env('NEXIS_MARKET_URL', 'https://www.nexisfitness.com'),
    'market_api' => env('NEXIS_MARKET_API', ''),
    'bridge_secret' => env('NEXIS_BRIDGE_SECRET', ''),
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
    // Reward points. These are only the starting values: the Super Admin changes them under Platform settings.
    // value_minor is what one point takes off a price (100 = Rs 1).
    'points' => [
        'value_minor' => (int) env('NEXIS_POINT_VALUE_MINOR', 100),
        'max_percent' => (int) env('NEXIS_POINT_MAX_PERCENT', 50), // the most of one invoice that points can cover
        'workout' => 10, // trainee completes a workout
        'purchase' => 50, // trainee's package is paid
        'referral' => 100, // trainee's referred friend buys a package
        'trainer_referral' => (int) env('NEXIS_POINTS_TRAINER_REFERRAL', 500),
        'trainer_welcome' => (int) env('NEXIS_POINTS_TRAINER_WELCOME', 200),
        'trainer_trainee' => (int) env('NEXIS_POINTS_TRAINER_TRAINEE', 100), // invited person joins as a trainee
    ],
];
