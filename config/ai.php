<?php

// AI module behaviour. Provider credentials live in config/providers.php (server side only).
return [
    'timeout' => (int) env('AI_TIMEOUT', 90),
    'connect_timeout' => 10,
    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 4000),
    // Some OpenAI models need "max_completion_tokens"; most compatible servers use "max_tokens".
    'max_tokens_field' => env('AI_MAX_TOKENS_FIELD', 'max_tokens'),
    // Requests per trainer per calendar month (UTC) when the admin set no plan or trainer limit.
    'default_monthly_quota' => (int) env('AI_DEFAULT_MONTHLY_QUOTA', 50),
    // "sync" answers within the web request. Use "database" together with `php artisan queue:work`.
    'queue_connection' => env('AI_QUEUE_CONNECTION', 'sync'),
];
