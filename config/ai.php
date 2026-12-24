<?php

// AI module behaviour. Provider credentials live in config/providers.php (server side only).
return [
    'timeout' => (int) env('AI_TIMEOUT', 90),
    'connect_timeout' => 10,
    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 4000),
    // Compact food JSON plus low GPT-5 reasoning. A lower cap keeps completion cost down.
    'food_max_output_tokens' => (int) env('AI_FOOD_MAX_OUTPUT_TOKENS', 700),
    // low = cheaper image tokens; high = more visual detail.
    'image_detail' => env('AI_IMAGE_DETAIL', 'low'),
    'image_max_px' => (int) env('AI_IMAGE_MAX_PX', 768),
    // GPT-5 meal photos spend extra completion tokens on reasoning. low is enough for a plate estimate.
    'reasoning_effort' => env('AI_REASONING_EFFORT', 'low'),
    // Encrypted exact-photo observations only; zero disables reuse. No similar-photo matching.
    'food_cache_ttl_seconds' => (int) env('AI_FOOD_CACHE_TTL_SECONDS', 3600),
    // Some OpenAI models need "max_completion_tokens"; most compatible servers use "max_tokens".
    'max_tokens_field' => env('AI_MAX_TOKENS_FIELD', 'max_tokens'),
    // Requests per trainer per calendar month (UTC) when the admin set no plan or trainer limit.
    'default_monthly_quota' => (int) env('AI_DEFAULT_MONTHLY_QUOTA', 50),
    // "sync" answers within the web request. Use "database" together with `php artisan queue:work`.
    'queue_connection' => env('AI_QUEUE_CONNECTION', 'sync'),
];
