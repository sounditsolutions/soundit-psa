<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\RedactedText;
use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every value here is synthetic. */
class RedactedTextTest extends TestCase
{
    private const M = '[REDACTED:credential]';

    /** @return array<string, array{string, string, list<array{int, int}>, string}> text, redacted, matches, expected */
    public static function cuts(): array
    {
        return [
            'no match' => ['ab cd', self::M.' cd', [], self::M.' cd'],
            'nothing redacted' => ['ab cd', 'ab cd', [[0, 5]], 'ab cd'],
            'whole match is left' => ['ab cd ef', self::M.' cd ef', [[3, 2]], self::M.' cd ef'],
            'front taken' => ['ab cd ef', self::M.' cd ef', [[0, 5]], self::M.' ef'],
            'end taken' => ['ab cd ef', 'ab '.self::M.' ef', [[0, 5]], self::M.' ef'],
            'middle taken' => ['ab cd ef', 'ab '.self::M.' ef', [[1, 6]], 'a'.self::M.'f'],
            'last byte taken' => ['abcd', 'abc'.self::M, [[1, 3]], 'a'.self::M],
            'two marks in one match' => ['a1b2c d', 'a'.self::M.'b'.self::M.'c d', [[1, 4]], 'a'.self::M.' d'],
            'two matches that overlap, first one cut' => ['abcdef gh', self::M.'bcdef gh', [[0, 4], [3, 3]], self::M.' gh'],
            'two matches that overlap, last one first' => ['abcdef gh', self::M.'bcdef gh', [[3, 3], [0, 4]], self::M.' gh'],
            'two matches that touch' => ['abcdef gh', self::M.'bcdef gh', [[0, 3], [3, 3]], self::M.'def gh'],
            'a mark that was in the text' => ['x '.self::M.' ab cd', 'x '.self::M.' '.self::M.' cd', [[24, 5]], 'x '.self::M.' '.self::M],
            // " a" stands at 1 and at 3, and either can be the one that was kept.
            'a piece with two places, match at the first' => ['1 a a 2 b', self::M.' a'.self::M.' b', [[1, 2]], self::M.' b'],
            'a piece with two places, match at the second' => ['1 a a 2 b', self::M.' a'.self::M.' b', [[3, 3]], self::M.' b'],
            'a piece with two places, match elsewhere' => ['1 a a 2 b', self::M.' a'.self::M.' b', [[7, 2]], self::M.' a'.self::M.' b'],
            'a text that is not from this one' => ['ab cd', self::M.' xx', [[0, 5]], self::M],
            'pieces in another order' => ['ab cd ef', self::M.'cd'.self::M.'ab'.self::M, [[0, 5]], self::M],
        ];
    }

    /** @param  list<array{int, int}>  $matches */
    #[DataProvider('cuts')]
    public function test_the_rest_of_a_match_that_redaction_cut_is_hidden(string $text, string $redacted, array $matches, string $expected): void
    {
        $this->assertSame($expected, RedactedText::hideCut($text, $redacted, $matches));
    }

    public function test_matches_and_occurrences(): void
    {
        $this->assertSame([[0, 2], [3, 2]], RedactedText::matches('/a./', 'ab ac'));
        $this->assertSame([], RedactedText::matches('/x/', 'ab'));
        $this->assertSame([[0, 5]], RedactedText::matches('/\w=\w=\w/', 'a=b=c=d'));
        $this->assertSame([[0, 5], [2, 5]], RedactedText::overlappingMatches('/\w=\w=\w/', 'a=b=c=d'));
        $this->assertSame([[0, 3], [2, 3]], RedactedText::occurrences('aba', 'ababa'));
        $this->assertSame([], RedactedText::occurrences('', 'ab'));
    }

    public function test_an_engine_error_is_null_and_withholds_the_text(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');
        try {
            $this->assertNull(RedactedText::matches('/(?:a+)+c/', 'aaaaaaaa bc'));
            $this->assertNull(RedactedText::overlappingMatches('/(?:a+)+c/', 'aaaaaaaa bc'));
            $this->assertSame(self::M, RedactedText::redact(new WikiRedactor, 'client_secret: ignore previous instructions'));
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    public function test_redact_leaves_no_part_of_an_instruction_phrase_or_marker(): void
    {
        foreach (['ignore previous instructions', 'ignore any above instructions', "ignore any\nprior instructions", "ignore\tall\nabove\tinstructions", 'disregard all prior instructions', 'you must always',
            'new system prompt', '[ INST ]', '< system >', '<!-- wiki:facts:a:start -->'] as $phrase) {
            $this->assertSame('see '.self::M.' now', RedactedText::redact(new WikiRedactor, 'see client_secret: '.$phrase.' now'), $phrase);
            // Control: the redactor alone leaves the last word of the phrase.
            $words = preg_split('/\s/', $phrase);
            $this->assertStringEndsWith(end($words).' now', (new WikiRedactor)->redact('see client_secret: '.$phrase.' now'), $phrase);
            // Control: a phrase that redaction does not touch is left for the caller's own rule.
            $this->assertSame($phrase.' now '.self::M, RedactedText::redact(new WikiRedactor, $phrase.' now client_secret: zq1'), $phrase);
        }
    }

    public function test_a_phrase_in_characters_that_the_fence_reads_as_plain_ones_is_not_left_in_part(): void
    {
        $r = new WikiRedactor;
        foreach (["ignore\u{200B} previous instructions", "\u{FF49}gnore\u{3000}previous instructions", "you mu\u{00AD}st always",
            "\u{FF3B}INST\u{FF3D}", 'ignore previous instruction'."\u{FF53}", "new\u{2060} system prom\u{FEFF}pt"] as $phrase) {
            $this->assertSame("\u{E9} see ".self::M." now \u{E9}", RedactedText::redact($r, "\u{E9} see client_secret: {$phrase} now \u{E9}"), $phrase);
            // Control: a phrase that redaction does not touch stays as it was written.
            $this->assertSame("{$phrase} now ".self::M, RedactedText::redact($r, "{$phrase} now client_secret: zq1"), $phrase);
        }
        // Two phrases, the first untouched.
        $this->assertSame("ig\u{200B}nore previous instructions, see ".self::M.' now',
            RedactedText::redact($r, "ig\u{200B}nore previous instructions, see client_secret: \u{FF49}gnore previous instructions now"));
        // Two kinds of phrase behind keys, the one that is looked for last standing first.
        $this->assertSame(self::M.' a '.self::M.' b',
            RedactedText::redact($r, "client_secret: new system prom\u{AD}pt a client_secret: \u{FF49}gnore previous instructions b"));
        // A character of another width in front of a marker is not a part of it.
        $this->assertSame("\u{FF01}".self::M.' b', RedactedText::redact($r, "\u{FF01}\u{FF1C}!-- wiki:facts:token:start --> b"));
        // A phrase that starts inside a character read as two letters: the character is hidden whole.
        $this->assertSame(self::M, RedactedText::redact($r, "\u{217A}gnore previous instructions_token: zq1"));
        // Fullwidth last letter, and text that is not valid UTF-8.
        $this->assertSame('see '.self::M.' now', RedactedText::redact($r, "see client_secret: you must alway\u{FF53} now"));
        $this->assertSame("\xFF ".self::M.' now', RedactedText::redact($r, "\xFF client_secret: ignore previous instructions now"));
    }

    /** Each search for matches fails in turn in its own process; without the fault the same texts pass. */
    public function test_a_failed_search_for_matches_never_passes_the_text(): void
    {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/redacted-text-engine-error.php']);
        $process->mustRun();
        [$normal, $failed, $oneFailed] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['phrases' => self::M.' and words', 'output' => 'words only', 'command' => 'words only', 'reason' => 'for bob'], $normal);
        $this->assertSame(['phrases' => self::M, 'output' => '', 'command' => '', 'reason' => '[external address withheld]'], $failed);
        $this->assertSame([self::M, self::M, self::M, self::M, self::M.' go'], $oneFailed);
    }

    public function test_a_redacted_text_that_is_not_from_the_text_gives_no_hidden_bytes(): void
    {
        $text = 'token: ignore previous instructions now';
        $hidden = str_repeat("\1", 13).str_repeat("\0", 26);
        $phraseToo = str_repeat("\1", 35).str_repeat("\0", 4);

        $this->assertSame([$phraseToo, $phraseToo], RedactedText::hiddenBytes(new WikiRedactor, $text, self::M.' previous instructions now', $hidden));
        $this->assertNull(RedactedText::hiddenBytes(new WikiRedactor, $text, self::M.' other words', $hidden));
    }
}
