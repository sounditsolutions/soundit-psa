<?php

namespace App\Services\Wiki\Mining;

/**
 * For a caller that runs a rule of its own on text from WikiRedactor::redact(). Redaction can take a part of
 * what that rule looks for, and then the rule does not match: in "access_token: Bearer x" the word Bearer is
 * hidden as the value, and a rule for "Bearer x" no longer finds the x. So the caller finds its matches in the
 * text BEFORE redaction, and hideCut() hides the rest of each one that redaction took a part of. A match that
 * redaction left whole is kept when its place in the text is certain: the caller's own rule still finds it.
 * When kept text can stand in two places, a match in either place is hidden. Matches that overlap count as one.
 *
 * A match is [offset, length] in bytes.
 */
final class RedactedText
{
    private const MARK = '[REDACTED:credential]';

    /** The override phrase as PromptFence marks it. */
    private const OVERRIDE_PHRASE = '/ignore\s+(?:all\s+|any\s+)?(?:previous|prior|above)\s+instructions/i';

    /**
     * WikiRedactor::redact(), and the rest of each instruction phrase or wiki marker that it took a part of.
     * For text that is scanned, or fenced for a prompt, after it was redacted.
     */
    public static function redact(WikiRedactor $redactor, string $text): string
    {
        $redacted = $redactor->redact($text);
        if ($redacted === $text) {
            return $redacted;
        }
        $phrases = [];
        foreach ([self::OVERRIDE_PHRASE, ...array_column($redactor->scanInjectionAndMarkers($text), 'pattern')] as $pattern) {
            $found = self::matches($pattern, $text);
            if ($found === null) {
                return self::MARK;
            }
            array_push($phrases, ...$found);
        }

        return self::hideCut($text, $redacted, $phrases);
    }

    /**
     * Every match of the pattern in the text, or null on an engine error.
     *
     * @return list<array{int, int}>|null
     */
    public static function matches(string $pattern, string $text): ?array
    {
        if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        return array_map(fn (array $match): array => [$match[1], strlen($match[0])], $found[0]);
    }

    /**
     * The same, and also the matches that start inside another one: in "Bearer x===Token y" the first match
     * ends in the word Token, and the second starts there.
     *
     * @return list<array{int, int}>|null
     */
    public static function overlappingMatches(string $pattern, string $text): ?array
    {
        $matches = [];
        for ($at = 0; ($result = preg_match($pattern, $text, $found, PREG_OFFSET_CAPTURE, $at)) === 1; $at = $found[0][1] + 1) {
            $matches[] = [$found[0][1], strlen($found[0][0])];
        }

        return $result === false ? null : $matches;
    }

    /**
     * Every place where the value stands in the text, also where two of them overlap.
     *
     * @return list<array{int, int}>
     */
    public static function occurrences(string $value, string $text): array
    {
        $found = [];
        for ($at = 0; $value !== '' && ($at = strpos($text, $value, $at)) !== false; $at++) {
            $found[] = [$at, strlen($value)];
        }

        return $found;
    }

    /**
     * The redacted text, with the rest of each match hidden that redaction took a part of. Nothing that was
     * hidden is shown again. If $redacted cannot have come from $text, one mark stands for all of it.
     *
     * @param  string  $redacted  the text with a mark in place of each hidden stretch
     * @param  list<array{int, int}>  $matches  in $text
     */
    public static function hideCut(string $text, string $redacted, array $matches): string
    {
        if ($matches === [] || $redacted === $text) {
            return $redacted;
        }
        $pieces = explode(self::MARK, $redacted);
        $places = self::places($text, $pieces);
        if ($places === null) {
            return self::MARK;
        }

        // The bytes that are surely kept. A piece that can stand in two places counts as hidden here.
        $kept = '';
        foreach ($pieces as $i => $piece) {
            if ($places[$i][0] === $places[$i][1]) {
                $kept = str_pad($kept, $places[$i][0], "\0").str_repeat("\1", strlen($piece));
            }
        }
        $kept = str_pad($kept, strlen($text), "\0");
        $mask = '';
        foreach (self::joined($matches) as [$start, $size]) {
            if (strspn($kept, "\1", $start, $size) < $size) {
                $mask = str_pad($mask, $start, "\0").str_repeat("\1", $size);
            }
        }
        $mask = str_pad($mask, strlen($text), "\0");

        $out = '';
        $open = false; // $out ends in a mark that was added here
        foreach ($pieces as $i => $piece) {
            if ($i > 0 && ! $open) {
                $out .= self::MARK;
            }
            $length = strlen($piece);
            [$first, $last] = $places[$i];
            $hidden = substr($mask, $first, $length);
            if ($first !== $last && str_contains(substr($mask, $first, $last - $first + $length), "\1")) {
                $hidden = str_repeat("\1", $length);
            }
            $open = $open && $piece === '';
            for ($at = 0; $at < $length;) {
                $shown = strspn($hidden, "\0", $at);
                $out .= substr($piece, $at, $shown);
                $at += $shown;
                $run = strspn($hidden, "\1", $at);
                // Right behind a mark, that mark stands for this stretch too.
                $out .= $run > 0 && ($at > 0 || $i === 0) ? self::MARK : '';
                $at += $run;
                $open = $run > 0;
            }
        }

        return $out;
    }

    /**
     * The first and the last place in the text where each piece between two marks can stand. The two are the
     * same unless what was hidden beside the piece holds the same text. Null if the pieces are not from this text.
     *
     * @param  list<string>  $pieces
     * @return list<array{int, int}>|null
     */
    private static function places(string $text, array $pieces): ?array
    {
        $end = count($pieces) - 1;
        $size = strlen($text);
        if ($end === 0) {
            return $pieces[0] === $text ? [[0, 0]] : null;
        }
        $lastStart = $size - strlen($pieces[$end]);
        if (! str_starts_with($text, $pieces[0]) || ! str_ends_with($text, $pieces[$end])) {
            return null;
        }
        // At least one byte is hidden between two pieces.
        $first = [0];
        for ($i = 1, $from = strlen($pieces[0]) + 1; $i < $end; $i++) {
            $at = $from > $size ? false : strpos($text, $pieces[$i], $from);
            if ($at === false) {
                return null;
            }
            $first[$i] = $at;
            $from = $at + strlen($pieces[$i]) + 1;
        }
        if ($from > $lastStart) {
            return null;
        }
        $first[$end] = $lastStart;
        $places = [$end => [$lastStart, $lastStart]];
        for ($i = $end - 1, $before = $lastStart; $i > 0; $i--) {
            $highest = $before - 1 - strlen($pieces[$i]);
            $at = $highest < 0 ? false : strrpos($text, $pieces[$i], $highest - $size);
            if ($at === false) {
                return null;
            }
            $places[$i] = [$first[$i], $at];
            $before = $at;
        }
        $places[0] = [0, 0];

        return $places;
    }

    /**
     * Matches that overlap, joined into one: hiding one of them takes a part of the other.
     *
     * @param  list<array{int, int}>  $matches
     * @return list<array{int, int}>
     */
    private static function joined(array $matches): array
    {
        usort($matches, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $joined = [];
        $last = -1;
        foreach ($matches as [$start, $size]) {
            if ($last >= 0 && $start < $joined[$last][0] + $joined[$last][1]) {
                $joined[$last][1] = max($joined[$last][1], $start + $size - $joined[$last][0]);
            } else {
                $joined[++$last] = [$start, $size];
            }
        }

        return $joined;
    }
}
