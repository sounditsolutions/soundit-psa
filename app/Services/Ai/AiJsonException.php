<?php

namespace App\Services\Ai;

/**
 * AiClient read no JSON object or array from an AI answer, which can still hold one in a
 * form it does not look for. This is what may be said about the answer, never its text.
 */
class AiJsonException extends \RuntimeException
{
    public function __construct(
        /** One word from the service, or 'unknown' if it sent none or something else. */
        public readonly string $stopReason,
        public readonly string $jsonError,
        /** In bytes, after trimming. */
        public readonly int $answerLength,
    ) {
        parent::__construct('Failed to parse JSON from AI response');
    }
}
