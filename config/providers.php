<?php

// External providers. A feature listed under "requires" is unavailable until that config value is set.
$ai = 'providers.ai.key';
$aiBase = env('AI_BASE_URL', 'https://api.openai.com/v1');
$aiModel = env('AI_MODEL');
$aiVision = env('AI_VISION_MODEL');
$openAi = str_contains((string) $aiBase, 'api.openai.com');
// OpenAI: GPT-5.5 is the strongest chat model on this account for drafts and meal-photo calories.
if (($aiModel === null || $aiModel === '') && $openAi) {
    $aiModel = 'gpt-5.5';
}
if (($aiVision === null || $aiVision === '') && $openAi) {
    $aiVision = 'gpt-5.5';
}
if ($aiVision === null || $aiVision === '') {
    $aiVision = $aiModel;
}

return [
    'ai' => [
        'base_url' => $aiBase,
        'key' => env('AI_API_KEY'),
        'model' => $aiModel,
        'vision_model' => $aiVision,
    ],
    'sms' => ['url' => env('SMS_API_URL'), 'token' => env('SMS_API_TOKEN'), 'sender' => env('SMS_SENDER', 'Nexis')],
    'google' => ['client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET')],
    'push' => ['public_key' => env('VAPID_PUBLIC_KEY'), 'private_key' => env('VAPID_PRIVATE_KEY'), 'subject' => env('VAPID_SUBJECT', 'mailto:support@nexis.local')],
    // In-app calls work without any account. A TURN server is needed for networks that block direct connections.
    'calls' => [
        'stun_url' => env('STUN_URL', 'stun:stun.l.google.com:19302'),
        'turn_url' => env('TURN_URL'), 'turn_username' => env('TURN_USERNAME'), 'turn_credential' => env('TURN_CREDENTIAL'),
    ],

    'requires' => [
        'ai.workout_assistant' => $ai, 'ai.food_recognition' => $ai, 'ai.progress_summary' => $ai, 'ai.smart_rescheduling' => $ai,
        'ai.performance_suggestions' => $ai, 'ai.voice_to_workout' => $ai, 'ai.smart_client_alerts' => $ai, 'ai.template_recommendations' => $ai,
        'ai.personalized_reminders' => $ai, 'ai.automated_reports' => $ai, 'ai.equipment_filtering' => $ai,
        'notifications.sms' => 'providers.sms.url',
        'notifications.push' => 'providers.push.public_key',
    ],
];
