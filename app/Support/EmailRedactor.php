<?php

namespace App\Support;

class EmailRedactor
{
    public const PLACEHOLDER = '[external address withheld]';

    public const PATTERN = '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i';

    public static function redact(string $text): string
    {
        return preg_replace(self::PATTERN, self::PLACEHOLDER, $text) ?? $text;
    }
}
