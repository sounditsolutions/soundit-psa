<?php

namespace App\Support;

/**
 * Finds and cuts the "Check Output:" part of an alert's text.
 *
 * The output is the last part of the text and can hold anything, its own fences and its own
 * "Check Output:" line included, so nothing after the first label is kept.
 */
class CheckOutput
{
    /** The label, in any case. Between its words and before the colon: spaces, `*`, `_`, a no-break space or a tag. */
    private const LABEL = '~check(?:[\s*_]|\xC2\xA0|&nbsp;|<[^<>]*>)*+output(?:[\s*_]|\xC2\xA0|&nbsp;|<[^<>]*>)*+:~i';

    public static function isIn(?string $text): bool
    {
        // Compared with 0, so a matching error counts as "holds output".
        return $text !== null && preg_match(self::LABEL, $text) !== 0;
    }

    /** The text before the first label, with an open code fence closed. Unchanged when there is no label. */
    public static function cut(string $text): string
    {
        if (! self::isIn($text)) {
            return $text;
        }

        preg_match(self::LABEL, $text, $match, PREG_OFFSET_CAPTURE);
        $lines = explode("\n", substr($text, 0, $match[0][1] ?? 0));

        // What is left of the label's own line is dropped when, tags aside, it has no letter a-z and no digit.
        $last = array_pop($lines);
        if (preg_match('/[^\W_]/', strip_tags($last)) === 1) {
            $lines[] = $last;
        }

        return self::closeFence(rtrim(implode("\n", $lines)));
    }

    private static function closeFence(string $text): string
    {
        $open = null;
        $openedAt = 0;
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', rtrim($line), $match) !== 1) {
                continue;
            }
            if ($open === null) {
                if ($match[1][0] === '`' && str_contains($match[2], '`')) {
                    continue; // inline code, not a fence
                }
                $open = $match[1];
                $openedAt = $i;
            } elseif (str_starts_with($match[1], $open) && trim($match[2]) === '') {
                $open = null;
            }
        }

        if ($open === null) {
            return $text;
        }

        // A fence with nothing in it is removed, not closed.
        return $openedAt === count($lines) - 1
            ? rtrim(implode("\n", array_slice($lines, 0, $openedAt)))
            : $text."\n".$open;
    }
}
