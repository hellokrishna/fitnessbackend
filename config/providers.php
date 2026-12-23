<?php

// External providers. A feature listed under "requires" is unavailable until that config value is set.
$ai = 'providers.ai.key';

return [
    'ai' => [
        'base_url' => env('AI_BASE_URL', 'https://api.openai.com/v1'),
        'key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL'),
    ],
    'sms' => ['url' => env('SMS_API_URL'), 'token' => env('SMS_API_TOKEN'), 'sender' => env('SMS_SENDER', 'Nexis')],
    'google' => ['client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET')],
    'push' => ['public_key' => env('VAPID_PUBLIC_KEY'), 'private_key' => env('VAPID_PRIVATE_KEY'), 'subject' => env('VAPID_SUBJECT', 'mailto:support@nexis.local')],
    'meetings' => ['base_url' => env('MEETING_BASE_URL')],

    'requires' => [
        'ai.workout_assistant' => $ai, 'ai.food_recognition' => $ai, 'ai.progress_summary' => $ai, 'ai.smart_rescheduling' => $ai,
        'ai.performance_suggestions' => $ai, 'ai.voice_to_workout' => $ai, 'ai.smart_client_alerts' => $ai, 'ai.template_recommendations' => $ai,
        'ai.personalized_reminders' => $ai, 'ai.automated_reports' => $ai, 'ai.equipment_filtering' => $ai,
        'notifications.sms' => 'providers.sms.url',
        'notifications.push' => 'providers.push.public_key',
        'communication.voice_calls' => 'providers.meetings.base_url',
        'communication.video_calls' => 'providers.meetings.base_url',
    ],
];
