<?php

// Policy values the product owner must confirm (spec §20.1). Override through the environment.
return [
    'commission_due_days' => (int) env('NEXIS_COMMISSION_DUE_DAYS', 7),
    'commission_timezone' => env('NEXIS_COMMISSION_TIMEZONE', 'Asia/Kathmandu'),
    'renewal_lead_days' => (int) env('NEXIS_RENEWAL_LEAD_DAYS', 7),
    'reminder_days' => (int) env('NEXIS_REMINDER_DAYS', 7),
];
