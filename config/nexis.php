<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    // Policy values the product owner must confirm (spec §20.1). Override through the environment.
    'missed_grace_days' => (int) env('NEXIS_MISSED_GRACE_DAYS', 1),
    'invite_ttl_days' => (int) env('NEXIS_INVITE_TTL_DAYS', 14),
];
