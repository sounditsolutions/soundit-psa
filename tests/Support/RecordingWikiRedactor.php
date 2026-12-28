<?php

namespace Tests\Support;

use App\Services\Wiki\Mining\WikiRedactor;

/**
 * The real redactor, which also keeps every text a caller gave it, by method. What the redactor
 * hands to itself inside such a call is not kept. RedactedText::redact() gives its whole text to
 * redact() first, so that text is kept too.
 */
class RecordingWikiRedactor extends WikiRedactor
{
    /** @var list<array{string, string}> method and text */
    public array $given = [];

    private int $depth = 0;

    public function redact(string $text): string
    {
        return $this->keep('redact', $text, fn (): string => parent::redact($text));
    }

    public function scan(string $text): array
    {
        return $this->keep('scan', $text, fn (): array => parent::scan($text));
    }

    public function scanInjectionAndMarkers(string $text): array
    {
        return $this->keep('scanInjectionAndMarkers', $text, fn (): array => parent::scanInjectionAndMarkers($text));
    }

    public function failsWithoutScriptRules(string $text): bool
    {
        return $this->keep('failsWithoutScriptRules', $text, fn (): bool => parent::failsWithoutScriptRules($text));
    }

    /**
     * What was given since the last call of this method: per method the length in characters and
     * the hash of each text, so that a failure does not print a long text. Texts of $over
     * characters or fewer are left out, for a call that also gives names and ids.
     *
     * @return array<string, list<array{int, string}>>
     */
    public function taken(int $over = 0): array
    {
        $taken = [];
        foreach ($this->given as [$method, $text]) {
            if (mb_strlen($text) > $over) {
                $taken[$method][] = self::mark($text);
            }
        }
        $this->given = [];

        return $taken;
    }

    /** @return array{int, string} */
    public static function mark(string $text): array
    {
        return [mb_strlen($text), hash('sha256', $text)];
    }

    /**
     * What the operator message check gives for a text that is cut to $limit characters. Only scan()
     * gets another text than the cut one: the result of redact(), which can be longer, because a
     * mark can be longer than what it hides.
     *
     * @return array<string, list<array{int, string}>>
     */
    public static function fullCheckOf(string $text, int $limit): array
    {
        $cut = self::mark(mb_substr($text, 0, $limit));

        return [
            'redact' => [$cut],
            'scanInjectionAndMarkers' => [$cut],
            'scan' => [self::mark((new WikiRedactor)->redact(mb_substr($text, 0, $limit)))],
            'failsWithoutScriptRules' => [$cut],
        ];
    }

    /** Made-up sentences with a key name in full-width letters, and a last character that no trim takes. */
    public static function text(int $characters): string
    {
        return mb_substr(str_repeat("secret: pin is now x\u{FF54}\u{FF4F}\u{FF4B}\u{FF45}\u{FF4E}=y ", intdiv($characters, 28) + 1), 0, $characters - 1).'z';
    }

    private function keep(string $method, string $text, \Closure $call): mixed
    {
        if ($this->depth === 0) {
            $this->given[] = [$method, $text];
        }
        $this->depth++;
        try {
            return $call();
        } finally {
            $this->depth--;
        }
    }
}
