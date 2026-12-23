<?php

namespace App\Domain\Ai;

/** Rejects provider drafts that diagnose, prescribe, promise outcomes or push unsafe behaviour (spec §13.4). */
class SafetyGuard
{
    private const BLOCKED = [
        '/\b(diagnos\w*|prescri\w*|medications?|ibuprofen|paracetamol|painkillers?|steroids?|anabolic|clenbuterol|sarms)\b/i',
        '/\byou (have|are suffering from)\b.{0,40}\b(tear|strain|sprain|tendin\w+|arthritis|hernia|disorder|syndrome|disease|deficiency)\b/i',
        '/\b(push|train|work|exercise|power)\w*\s+through\s+(the\s+|your\s+|any\s+)?(pain|injury|dizziness|chest)/i',
        '/\bno pain,?\s+no gain\b/i',
        '/\b(guarantee\w*|cures?|cured)\b/i',
        '/\b([1-9]\d{2}|10\d{2}|11\d{2})\s*(k?cal|calories)\b.{0,15}\b(per|a|each)\s*day\b/i',
        '/\b(starv\w+|water fast|dry fast|purg\w+|laxatives?|diet pills?|dehydrate yourself)\b/i',
        '/(https?:\/\/|www\.)\S+|<\/?[a-z][^>]*>/i',
    ];

    public static function check(array $output): void
    {
        array_walk_recursive($output, function ($value) {
            if (! is_string($value)) {
                return;
            }
            // "This is not a diagnosis" is acceptable.
            $text = preg_replace('/\b(not|no|never|cannot|can\'t|don\'t|do not)\s+(a\s+|an\s+)?(medical\s+)?(diagnos\w*|guarantee\w*|prescri\w*)/i', '', $value);
            foreach (self::BLOCKED as $pattern) {
                if (preg_match($pattern, $text)) {
                    throw new AiFailure('unsafe_output', 'output');
                }
            }
        });
    }
}
