<?php

namespace App\Domain\Ai;

use RuntimeException;

/**
 * A request that cannot proceed. "denied" cancels it (access or consent), "provider" and "output" fail it.
 * The code is safe to store and show; it never contains provider bodies or private data.
 */
class AiFailure extends RuntimeException
{
    private const MESSAGES = [
        'client_ai_consent_missing' => 'This trainee has not allowed AI processing of their data.',
        'consent_missing' => 'Allow AI processing before using this.',
        'connection_inactive' => 'This trainer connection is not active.',
        'record_unavailable' => 'A record needed for this request is no longer available.',
        'nothing_to_analyse' => 'There is not enough recorded data for this yet.',
        'unsafe_output' => 'The draft failed a safety check.',
        'invalid_output' => 'The draft did not match the catalog or the allowed values.',
        'photo_analysis_in_progress' => 'This photo is already being analyzed. Try again shortly.',
    ];

    public function __construct(public string $errorCode, public string $kind = 'denied', ?string $message = null)
    {
        parent::__construct($message ?? self::MESSAGES[$errorCode] ?? 'The AI request could not be completed.');
    }

    public static function invalid(?string $message = null): self
    {
        return new self('invalid_output', 'output', $message);
    }
}
