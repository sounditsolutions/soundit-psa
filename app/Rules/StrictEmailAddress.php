<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * An address in its one plain spelling. The vendor address check compares spellings, not
 * mailboxes, so vendors, people and staff users share RULES: ascii and not_regex refuse the
 * accented, full-width and xn-- spellings, email:strict the quoted, commented and spaced ones.
 *
 * As a rule object it refuses with a fixed sentence that never repeats the address. $stored
 * holds what the record already has in this field: a value equal to one of those did not
 * change, and is accepted as it is.
 */
class StrictEmailAddress implements ValidationRule
{
    public const RULES = ['ascii', 'not_regex:/@([^@]*\.)?xn--[^@]*$/i', 'email:strict'];

    public const CHARACTERS_REFUSAL = 'An address here can use only unaccented English letters, digits and ordinary keyboard symbols, and no domain part can start with xn--. Check for an accent, a curly quote or a hidden character picked up when copying, and correct it if it is a copying mistake. If the real address is written that way, do not change it to fit: it cannot be saved here.';

    public const SPELLING_REFUSAL = 'Enter one plain, complete address, such as name@company.example. Quotes, brackets, spaces and comments are not accepted here, even where mail systems allow them. An address is also refused when it is too long: at most 64 characters before the @, 63 in each domain part and 254 in all.';

    /** @param array<int, string|null> $stored */
    public function __construct(private readonly array $stored = []) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (in_array($value, $this->stored, true)) {
            return;
        }

        $check = Validator::make(['address' => $value], ['address' => ['bail', 'string', ...self::RULES]]);
        if ($check->fails()) {
            $rule = array_key_first($check->failed()['address']);
            $fail(in_array($rule, ['Ascii', 'NotRegex'], true) ? self::CHARACTERS_REFUSAL : self::SPELLING_REFUSAL);
        }
    }

    /**
     * The stored value that $value was sent back from, or $value itself. Laravel trims form
     * input, so a stored address with a space around it comes back without it. $anyCase is for
     * a field that is lower-cased when it is saved.
     *
     * @param  iterable<string|null>  $stored
     */
    public static function asStored(mixed $value, iterable $stored, bool $anyCase = false): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $plain = fn (string $address): string => $anyCase ? mb_strtolower(Str::trim($address)) : Str::trim($address);
        foreach ($stored as $address) {
            if ($address !== null && $plain($address) === $plain($value)) {
                return $address;
            }
        }

        return $value;
    }
}
