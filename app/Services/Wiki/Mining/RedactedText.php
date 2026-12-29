<?php

namespace App\Services\Wiki\Mining;

use App\Services\Technician\PromptFence;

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
     * For text that is scanned, or fenced for a prompt, after it was redacted. The phrases are looked for in the
     * text as it is and as PromptFence reads it, with fullwidth letters as plain ones and invisible characters left out.
     */
    public static function redact(WikiRedactor $redactor, string $text): string
    {
        $redacted = $redactor->redact($text);
        if ($redacted === $text) {
            return $redacted;
        }
        $phrases = self::phrasesAsWrittenAndFolded($redactor, $text);

        return $phrases === null ? self::MARK : self::hideCut($text, $redacted, $phrases);
    }

    /**
     * What is hidden once redact() has also hidden the rest of each cut phrase, and what is hidden once PromptFence
     * has also put its label in place of each override phrase. Each at its exact place: redact() has to look for the
     * place of each kept piece, here the caller knows it. Null on an engine error, or if a phrase is found
     * and $redacted cannot have come from $text. This searches more than RedactedText::redact() does, so it can be
     * null where that is not the mark alone.
     *
     * @param  string  $redacted  the text with a mark in place of each hidden stretch
     * @param  string  $hidden  as long as the text, with a zero byte where $redacted keeps it
     * @return array{string, string}|null both in the same form as $hidden
     */
    public static function hiddenBytes(WikiRedactor $redactor, string $text, string $redacted, string $hidden): ?array
    {
        $phrases = self::phrasesAsWrittenAndFolded($redactor, $text);
        if ($phrases === null) {
            return null;
        }
        if ($phrases === []) {
            return [$hidden, $hidden];
        }
        $pieces = explode(self::MARK, $redacted);
        $cuts = self::cuts($text, $pieces, $phrases);
        if ($cuts === null) {
            return null;
        }
        $at = 0;
        $cut = '';
        foreach ($pieces as $i => $piece) {
            if ($i > 0) {
                // A mark that stood in the text itself is kept text.
                $between = strcspn($hidden, "\0", $at) ?: strlen(self::MARK);
                $cut .= str_repeat("\0", $between);
                $at += $between;
            }
            $cut .= $cuts[$i];
            $at += strlen($piece);
        }
        $cut |= $hidden;
        $fence = new PromptFence;
        $labelled = $cut;
        foreach ($phrases as [$start, $size]) {
            $found = preg_match(self::OVERRIDE_PHRASE, $fence->normalizeUntrusted(substr($text, $start, $size)));
            if ($found === false) {
                return null;
            }
            for ($i = $start; $found === 1 && $i < $start + $size; $i++) {
                $labelled[$i] = "\1";
            }
        }

        return [$cut, $labelled];
    }

    /**
     * The phrases and markers in the text as it is, and as PromptFence reads it. Null on an engine error.
     *
     * @return list<array{int, int}>|null
     */
    private static function phrasesAsWrittenAndFolded(WikiRedactor $redactor, string $text): ?array
    {
        $phrases = self::phrases($redactor, $text);
        $fold = self::fold($text);
        if ($phrases === null || $fold === null) {
            return null;
        }
        [$folded, $pieces] = $fold;
        $foldedPhrases = $folded === $text ? [] : self::phrases($redactor, $folded);
        if ($foldedPhrases === null) {
            return null;
        }
        array_push($phrases, ...self::unfold($foldedPhrases, $pieces));

        return $phrases;
    }

    /**
     * Every instruction phrase and wiki marker in the text, in order, or null on an engine error.
     *
     * @return list<array{int, int}>|null
     */
    public static function phrases(WikiRedactor $redactor, string $text): ?array
    {
        $phrases = [];
        foreach ([self::OVERRIDE_PHRASE, ...array_column($redactor->scanInjectionAndMarkers($text), 'pattern')] as $pattern) {
            $found = self::matches($pattern, $text);
            if ($found === null) {
                return null;
            }
            array_push($phrases, ...$found);
        }
        usort($phrases, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $phrases;
    }

    /**
     * The text with each character outside ASCII replaced by what PromptFence reads for it, which may be nothing.
     * Each piece is [offset in the folded text, offset in the text, length in the text, folded]. Text that is
     * not valid UTF-8 is not folded, as in PromptFence. Null on an engine error.
     *
     * @return array{string, list<array{int, int, int, bool}>}|null
     */
    public static function fold(string $text): ?array
    {
        if (preg_match_all('/[\x00-\x7F]++|[^\x00-\x7F]/u', $text, $found) === false) {
            return preg_last_error() === PREG_BAD_UTF8_ERROR ? [$text, []] : null;
        }
        $fence = new PromptFence;
        $folds = [];
        $folded = '';
        $pieces = [];
        $at = 0;
        foreach ($found[0] as $piece) {
            $read = $piece[0] > "\x7F" ? $folds[$piece] ??= $fence->normalizeUntrusted($piece) : $piece;
            $pieces[] = [strlen($folded), $at, strlen($piece), $read !== $piece];
            $folded .= $read;
            $at += strlen($piece);
        }

        return [$folded, $pieces];
    }

    /**
     * Matches in the folded text, as matches in the text itself.
     *
     * @param  list<array{int, int}>  $matches  sorted by offset
     * @param  list<array{int, int, int, bool}>  $pieces
     * @return list<array{int, int}>
     */
    public static function unfold(array $matches, array $pieces): array
    {
        $out = [];
        $first = 0;
        foreach ($matches as [$start, $size]) {
            while (isset($pieces[$first + 1]) && $pieces[$first + 1][0] <= $start) {
                $first++;
            }
            $last = $first;
            while (isset($pieces[$last + 1]) && $pieces[$last + 1][0] < $start + $size) {
                $last++;
            }
            [$foldedAt, $at, , $isFolded] = $pieces[$first];
            $from = $isFolded ? $at : $at + $start - $foldedAt;
            [$foldedAt, $at, $length, $isFolded] = $pieces[$last];
            $out[] = [$from, ($isFolded ? $at + $length : $at + $start + $size - $foldedAt) - $from];
        }

        return $out;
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
        $cuts = self::cuts($text, $pieces, $matches);
        if ($cuts === null) {
            return self::MARK;
        }

        $out = '';
        $open = false; // $out ends in a mark that was added here
        foreach ($pieces as $i => $piece) {
            if ($i > 0 && ! $open) {
                $out .= self::MARK;
            }
            $length = strlen($piece);
            $hidden = $cuts[$i];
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
     * For each kept piece, as long as the piece, a one at each byte that hideCut() hides and a zero at the
     * others. Null if the pieces are not from this text.
     *
     * @param  list<string>  $pieces
     * @param  list<array{int, int}>  $matches  in $text
     * @return list<string>|null
     */
    private static function cuts(string $text, array $pieces, array $matches): ?array
    {
        $places = self::places($text, $pieces);
        if ($places === null) {
            return null;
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

        $cuts = [];
        foreach ($pieces as $i => $piece) {
            $length = strlen($piece);
            [$first, $last] = $places[$i];
            $cuts[$i] = substr($mask, $first, $length);
            if ($first !== $last && str_contains(substr($mask, $first, $last - $first + $length), "\1")) {
                $cuts[$i] = str_repeat("\1", $length);
            }
        }

        return $cuts;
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
