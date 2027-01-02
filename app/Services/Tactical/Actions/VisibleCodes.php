<?php

namespace App\Services\Tactical\Actions;

/** Codes for characters that staff could not see, or could misread, in text on an approval card. */
final class VisibleCodes
{
    /** The words that say a text holds codes. */
    public const SHOWN = 'some characters are shown as codes';

    /**
     * What is shown as a code: control characters, format characters, other characters
     * that Unicode says to leave invisible, line and paragraph separators, every space
     * but the ordinary one, and the backslash that starts a code.
     */
    private const SHOWN_AS_CODE = '~[\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\p{Zl}\p{Zp}\\\\]|(?! )\p{Zs}~u';

    /** The longest start of a coded text that does not end inside a code. */
    private const WHOLE_CODES = '~\A(?:[^\\\\]|\\\\(?:[\\\\nrt]|u\{[0-9A-F]+\}))*+~u';

    /** The text with each character of SHOWN_AS_CODE as \n, \r, \t, \\ or \u{hex}; null when it is not valid UTF-8. */
    public static function in(string $text): ?string
    {
        return preg_replace_callback(self::SHOWN_AS_CODE, fn (array $found): string => match ($found[0]) {
            "\n" => '\n',
            "\r" => '\r',
            "\t" => '\t',
            '\\' => '\\\\',
            default => sprintf('\u{%X}', mb_ord($found[0], 'UTF-8')),
        }, $text);
    }

    /** At most $max characters from the start of a coded text, without a part of a code at the end; null when that fails. */
    public static function cut(string $coded, int $max): ?string
    {
        return preg_match(self::WHOLE_CODES, mb_substr($coded, 0, $max), $whole) === 1 ? $whole[0] : null;
    }
}
