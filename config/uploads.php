<?php

return [
    // Optional ClamAV daemon. When a host is set, every upload is scanned and uploads fail closed if it is unreachable.
    'clamav_host' => env('CLAMAV_HOST'),
    'clamav_port' => (int) env('CLAMAV_PORT', 3310),
    'attachment_max_kb' => (int) env('NEXIS_ATTACHMENT_MAX_KB', 10240),
];
