<?php

namespace App\Services\Ai;

/**
 * An AI answer that gave no JSON object or array: what may be said about it, never its text.
 */
class AiJsonException extends \RuntimeException
{
    public function __construct(
        public readonly string $stopReason,
        public readonly string $jsonError,
        /** In bytes, after trimming. */
        public readonly int $answerLength,
    ) {
        parent::__construct('Failed to parse JSON from AI response');
    }
}
