<?php

// Passkeys (fingerprint, face or device PIN) are tied to the address people see in the browser, which is the frontend.
$frontend = (string) env('FRONTEND_URL', 'http://localhost:3000');

return [
    // Changing this domain makes every saved passkey stop working.
    'relying_party_id' => env('PASSKEYS_RP_ID') ?: parse_url($frontend, PHP_URL_HOST),
    'allowed_origins' => [rtrim($frontend, '/')],
];
