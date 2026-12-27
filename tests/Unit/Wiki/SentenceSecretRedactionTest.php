<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A key word and its value in a sentence: "K has been changed to V", "K is V", "K was V", "K set to V", "K to V" and
 * "K for the router is now V". Every value here is synthetic and starts with zq or 1zq.
 */
class SentenceSecretRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** Every key word, alone and in a longer name. */
    private const KEYS = [
        'password', 'passphrase', 'pin', 'secret', 'token', 'api key', 'access key', 'auth token', 'license key', 'pwd', 'passwd', 'pass', 'pw',
        'client_secret', 'DB_PASSWORD', 'clientSecret', 'API_KEY', 'secret_key', 'password2', 'wifi_pin', 'WIFI_PASSPHRASE',
    ];

    /** Longer key names, one or more for each key word. A key word alone in front of "is" or "was" is read by an older rule. */
    private const LONGER_KEYS = [
        'client_secret', 'access_token', 'DB_PASSWORD', 'clientSecret', 'GITHUB_TOKEN', 'root_passwd', 'admin_pwd', 'db_pw', 'vpn_pass',
        'stripe_api_key', 'aws_access_key', 'my_auth_token', 'windows_license_key', 'secret_key', 'token_value', 'secret_text',
        'password_hash', 'password_confirmation', 'password2',
    ];

    private const ANY_VALUE = ['zq1', 'zqab', '"zq1 zq2"', "'zqab zqcd'", '\\"zq1 zq2\\"', '("zqab zqcd")', '"zqab"-zqcd'];

    private const VALUE_WITH_DIGIT = ['zq1', '1zq', 'zq-ab.1', '"zq1 zq2"', '"zqab zqcd 5"', "'zqab 5 zqcd'", '\\"zqab 5\\"', '("zqab 5")', '"zqab"5', '"zqab zqcd"-5'];

    /** 16 characters or longer, with the quotes, and without a digit. */
    private const LONG_VALUE = [
        'zqabcdefghijklmn', '"zqabcdefghijklmn"', "'zqabcdefghijklmn'", '("zqabcdefghijklmn")', '\\"zqabcdefghijklmn\\"', '"zqab zqcd zqef gh"',
        // The quotes count: 14 letters, and with a blank between them.
        '"zqabcdefghijkl"', '"zqabcdef ijklm"',
        '"zqabcdefgh"ijklmnop', '"zq ab"cdefghijklmnopqr',
    ];

    /** @return array<string, array{string, string}> the text in front of the value, and the value */
    public static function plainForms(): array
    {
        $rows = [];
        foreach (self::KEYS as $key) {
            foreach (self::ANY_VALUE as $value) {
                $rows["{$key} has been changed to {$value}"] = ["the {$key} has been changed to ", $value];
                // Behind the first three key words an older rule reads "set to", and hides the key word too.
                if (! in_array($key, ['password', 'passphrase', 'pin'], true)) {
                    $rows["{$key} set to {$value}"] = ["the {$key} set to ", $value];
                }
            }
            $rows["{$key}, changed, blanks"] = ["the {$key} \t Has  been\nCHANGED \n to  ", 'zqab'];
            $rows["{$key}, set to, blanks"] = ["the {$key} \n SET \t to  ", 'zqab'];
        }
        foreach (['passphrase', 'PASSPHRASE', 'wifi_passphrase', 'WIFI_PASSPHRASE'] as $key) {
            foreach (self::ANY_VALUE as $value) {
                $rows["{$key} is {$value}"] = ["the {$key} is ", $value];
                $rows["{$key} was {$value}"] = ["the {$key} was ", $value];
            }
            $rows["{$key}, is, blanks"] = ["the {$key} \n IS \t ", 'zqab'];
        }

        return $rows;
    }

    /** These hide any value. The words in front of it stay. */
    #[DataProvider('plainForms')]
    public function test_any_value_is_hidden_whole_and_flagged(string $before, string $value): void
    {
        $this->assertHidden("{$before}{$value} end", "{$before}# end");
    }

    /** @return array<string, array{string, string}> */
    public static function formsWithACondition(): array
    {
        $rows = [];
        foreach (self::VALUE_WITH_DIGIT as $value) {
            foreach (['pin', 'PIN', 'wifi_pin'] as $key) {
                $rows["{$key} is {$value}"] = ["the {$key} is ", $value];
                $rows["{$key} was {$value}"] = ["the {$key} was ", $value];
            }
        }
        foreach ([...self::VALUE_WITH_DIGIT, ...self::LONG_VALUE] as $value) {
            foreach (self::LONGER_KEYS as $key) {
                $rows["{$key} is {$value}"] = ["the {$key} is ", $value];
                $rows["{$key} was {$value}"] = ["the {$key} was ", $value];
            }
            foreach (array_diff([...self::KEYS, ...self::LONGER_KEYS], ['password', 'passphrase', 'pin']) as $key) {
                $rows["{$key} to {$value}"] = ["the {$key} to ", $value];
            }
        }
        foreach (['wifi_pin', 'client_secret'] as $key) {
            $rows["{$key}, is, blanks"] = ["the {$key} \n IS \t ", 'zq1'];
        }
        $rows['secret, to, blanks'] = ["the secret \n TO \t ", 'zq1'];

        return $rows;
    }

    /** These hide a value with a digit, and all but the pin a long one too. */
    #[DataProvider('formsWithACondition')]
    public function test_a_value_that_meets_the_condition_is_hidden_whole_and_flagged(string $before, string $value): void
    {
        $this->assertHidden("{$before}{$value} end", "{$before}# end");
    }

    /** @return array<string, array{string, string}> */
    public static function wordsBetween(): array
    {
        $rows = [];
        foreach (self::KEYS as $key) {
            foreach (self::ANY_VALUE as $value) {
                $rows["{$key} for the router is now {$value}"] = ["the {$key} for the router is now ", $value];
            }
            foreach (['reset', 'for Bob', 'of the new site', 'for the old web server'] as $words) {
                $rows["{$key} {$words} is now zqab"] = ["the {$key} {$words} is now ", 'zqab'];
            }
            $rows["{$key}, blanks"] = ["the {$key} \t for\nBob \n IS  now \t", 'zqab'];
            $rows["{$key}, colon"] = ["the {$key} for Bob: is now: ", 'zqab'];
            $rows["{$key}, set to"] = ["the {$key} for Bob is now set to ", 'zqab'];
        }

        return $rows;
    }

    /** One to five words between the key word and "is now". Only the value goes. */
    #[DataProvider('wordsBetween')]
    public function test_a_value_behind_words_and_is_now_is_hidden_whole_and_flagged(string $before, string $value): void
    {
        $this->assertHidden("{$before}{$value} end", "{$before}# end");
    }

    private function assertHidden(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;
        $redacted = $redactor->redact($text);

        $this->assertStringNotContainsString('zq', $redacted, 'The value can still be read.');
        $this->assertSame(str_replace('#', self::MARK, $expected), $redacted);
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
        $this->assertSame($redacted, $redactor->redact($redacted));
        $this->assertSame([], $redactor->scan($redacted));
    }

    /** @return array<string, array{string}> */
    public static function shortestKeys(): array
    {
        $rows = [];
        foreach (['password', 'passphrase', 'pin'] as $key) {
            foreach (['to zq1', 'to zqab', 'to zqabcdefghijklmn', 'set to zqab', 'set to "zq1 zq2"', 'is now zqab'] as $form) {
                $rows["{$key} {$form}"] = ["{$key} {$form}"];
            }
        }

        return $rows;
    }

    /** Behind these three words "to" and "set to" hide any value, as before. A value in quotes behind "set to" now goes whole. */
    #[DataProvider('shortestKeys')]
    public function test_any_value_behind_password_passphrase_and_pin_is_hidden(string $form): void
    {
        $this->assertHidden("the {$form} end", 'the # end');
    }

    /** @return array<string, array{string, string}> text, expected redaction; # stands for the mark */
    public static function otherPlaces(): array
    {
        return [
            'key in quotes' => ['"secret" set to zqab end', '"secret" set to # end'],
            'key in escaped quotes' => ['\\"passphrase\\" was zqab, \\"wifi_pin\\" is zq1 end', '\\"passphrase\\" was # \\"wifi_pin\\" is # end'],
            'key in quotes, condition' => ['"client_secret" is zq1 and "token" to zq2 end', '"client_secret" is # and "token" to # end'],
            'key in quotes, words between' => ['"token" for Bob is now zqab end', '"token" for Bob is now # end'],
            'key in escaped quotes, set to' => ['\\"secret\\" set to zqab end', '\\"secret\\" set to # end'],
            'key in escaped quotes, longer name' => ['\\"client_secret\\" is zq1 end', '\\"client_secret\\" is # end'],
            'the words hold "is nowhere"' => ['the password that is nowhere is now zqab end', 'the password that is nowhere is now # end'],
            'equals sign behind "is now"' => ['the password for Bob is now=zqab end', 'the password for Bob is now=# end'],
            'the words hold "is now"' => ['the password is now changed, it is now zqab end', 'the # it is now # end'],
            'two values behind "is now", other blanks' => ["the TOKEN  for \n Bob is now zqab is now zqcd end", "the TOKEN  for \n Bob is now # is now # end"],
            'two values behind "is now", one word' => ['the token here is now zqab is now zqcd end', 'the token here is now # is now # end'],
            'two values behind "is now", three words' => ['the token for Bob today is now:zqab is now zqcd end', 'the token for Bob today is now:# is now # end'],
            'three values behind "is now"' => ['the token here is now:zq1 is now:zq2 is now:zq3 end', 'the token here is now:# is now:# is now:# end'],
            'two key words in front of two values' => ['password secret a b is now zq1 is now zq2 end', 'password secret a b is now # is now # end'],
            'the words hold "is now", two values' => ['the token for Bob is now zqab: is now zqcd end', 'the token for Bob is now # is now # end'],
            'passphrase in front of another sentence' => ['passphrase was zqab password is now zqcd end', 'passphrase was # # end'],
            'a sentence among the words' => ['password, secret set to zqab, is now zqcd end', 'password, secret set to # is now # end'],
            'passphrase among the words' => ['password or passphrase is zqab or is now zqcd end', 'password or passphrase is # or is now # end'],
            'a key at the end of a value' => ['secret set to token set to zqab end', 'secret set to # set to # end'],
            'a key at the end of a value, condition' => ['client_secret to token to zq1 end', 'client_secret to token to # end'],
            'a key joined to a short value' => ["token to xclient_secret is 'zq1 ".str_repeat('zqab ', 30)."' end", 'token to xclient_secret is # end'],
            'a sentence joined to a value' => ['secret set to zqabcredentials are "zq1 zq2" / "zq3 zq4" end', 'secret set to # end'],
            'a sentence joined to a value, capitals' => ['secret set to zqabCREDENTIALS ARE "zq1 zq2" / "zq3 zq4" end', 'secret set to # end'],
            'a value that starts at the closing quote of another' => ['secret set to "a token set to "zq1 zq2" end', 'secret set to # end'],
            'a sentence in place of a value' => ['secret set to credentials are "zq1 zq2" / "zq3 zq4" end', 'secret set to # end'],
            'a word in quotes with an apostrophe' => ["secret set to 'it's zq1 zq2'", 'secret set to #'],
            'a string joined to the value' => ['passphrase is "zqab" & "zqcd zqef" end', 'passphrase is # end'],
            'in a JSON text' => ['{"id":5,"note":"client_secret is zq1"}', '{"id":5,"note":"client_secret is #'],
        ];
    }

    #[DataProvider('otherPlaces')]
    public function test_a_value_in_another_place_is_hidden_whole_and_flagged(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string, string}> text in which a word is hidden that is no secret, what it becomes */
    public static function knownOverHiding(): array
    {
        return [
            'password, changed' => ['The password has been changed to a longer one', 'The password has been changed to # longer one'],
            'api key, changed' => ['The API key has been changed to read-only', 'The API key has been changed to #'],
            'token, changed' => ['The token has been changed to a new format', 'The token has been changed to # new format'],
            'passphrase, required' => ['The passphrase is required at start', 'The passphrase is # at start'],
            'license key, set to' => ['The license key set to expire was renewed', 'The license key set to # was renewed'],
            'token, set to null' => ['The token set to null is ignored', 'The token set to # is ignored'],
            'words between, required' => ['The password for the portal is now required', 'The password for the portal is now #'],
            'words between, sold out' => ['The token for the event is now sold out', 'The token for the event is now # out'],
            'words between, reset' => ['The password reset is now done', 'The password reset is now #'],
            'words between, invalid' => ['The license key for the old server is now invalid', 'The license key for the old server is now #'],
            'words between, next sentence' => ['Reset the password for Bob. The printer is now online', 'Reset the password for Bob. The printer is now #'],
            'words between, next line' => ["Reset the password\nThe printer is now online", "Reset the password\nThe printer is now #"],
            'token, to a long word' => ['Pass the token to get_ticket_attachment.', 'Pass the token to #'],
            'token, to a web address' => ['Send the token to https://example.com/login today', 'Send the token to # today'],
            'long text in quotes' => ['The access_token is "not valid for this user"', 'The access_token is #'],
        ];
    }

    /** Known over-hiding: the rules cannot tell an ordinary word from a value, and flag the text. */
    #[DataProvider('knownOverHiding')]
    public function test_known_over_hiding(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string}> */
    public static function pinWithoutADigit(): array
    {
        $rows = [];
        foreach (['pin', 'wifi_pin'] as $key) {
            foreach (['optional', 'zqab', 'zqabcdefghijklmnopqrst', '"zqab zqcd zqef zqgh"'] as $value) {
                $rows["{$key} is {$value}"] = ["The {$key} is {$value} end"];
                $rows["{$key} was {$value}"] = ["The {$key} was {$value} end"];
            }
        }

        return $rows;
    }

    /** Stays readable, by decision: a pin without a digit. */
    #[DataProvider('pinWithoutADigit')]
    public function test_known_limit_a_pin_without_a_digit_stays(string $text): void
    {
        $this->assertUntouched($text);
    }

    /** @return array<string, array{string}> */
    public static function shortValues(): array
    {
        $rows = [];
        // At most 15 characters, with the quotes around them.
        foreach (['stored', 'zqabcdefghijklm', '"zqabcdefghijk"', '\\"zqabcdefghi\\"', '("zqabcdefghi")', '"zqab zqcd zq"', 'zqéabcdefghijkl'] as $value) {
            foreach (['client_secret is', 'client_secret was', 'access_token is', 'client_secret to', 'secret to', 'token to', 'wifi_pin to'] as $start) {
                $rows["{$start} {$value}"] = ["The {$start} {$value} end"];
            }
        }

        return $rows;
    }

    /** Stays readable, by decision: a short value of letters only behind "to", or behind "is" or "was" and a longer key name. */
    #[DataProvider('shortValues')]
    public function test_known_limit_a_short_value_of_letters_stays(string $text): void
    {
        $this->assertUntouched($text);
    }

    /** @return array<string, array{string}> */
    public static function ordinaryText(): array
    {
        return [
            'pin, never' => ['The pin was never set'],
            'longer key name, stored' => ['The client_secret is stored in Keeper'],
            'token to sign in' => ['Use the token to sign in'],
            'secret to a name' => ['Give the secret to Microsoft'],
            'token to expire' => ['Set the token to expire in 90 days'],
            'key to use' => ['The API key to use is in the vault'],
            'digit in a later word' => ['The pin is optional for 3 users'],
            'digit in a later word, to' => ['Use the token to renew 3 licenses'],
            'digit behind the quotes' => ['The client_secret is "not set" on 3 servers'],
            'digit in the next field' => ['{"note":"use the token to login","id":5,"user":"bob","site":"main"}'],
            'digit in the next field, escaped' => ['{\\"note\\":\\"use the token to login\\",\\"id\\":5}'],
            'digit in the next field, behind a value in quotes' => ["[client_secret is 'stored','id',5]"],
            'digit behind a value in quotes and a comma' => ["[client_secret is 'stored',5]"],
            'digit behind a closing quote and a comma' => ['use the token to login",5'],
            'digit behind a closing quote and a colon' => ['use the token to login":5'],
            'digit behind a closing quote and a semicolon' => ['use the token to login";5'],
            'digit behind a closing quote and a brace' => ['use the token to login"}5'],
            'digit behind a closing quote and a square bracket' => ['use the token to login"]5'],
            'digit behind a closing quote and a round bracket' => ['use the token to login")5'],
            'fifteen letters and an escaped closing quote' => ['use the token to abcdefghijklmno\\",\\"x'],
            'digit on the next line, behind open quotes' => ["The client_secret is \"cut\n5 \"x"],
            'long text on the next line, behind open quotes' => ["The client_secret is \"cut\nabcdefghijklmnopqrstuvwxyz \"x"],
            'six words between' => ['The password for the very old web server is now online'],
            'product name with a digit' => ['1Password set to auto, 1Password to 1234, 1Password for staff is now required'],
            'product name' => ['KeePass set to auto, KeePass to 1234, KeePass for staff is now required'],
            'word that ends in pin' => ['The spin is 4821, spin to 4821, the spin for 5 is now slower'],
            'key name of another kind' => ['token_id is 4821, token_id set to 5, token_id to 4821'],
            'plural' => ['The secrets to 4821 users'],
            'another word than now' => ['The password for Bob is nowhere to be found'],
            'nothing behind it' => ['client_secret has been changed to'],
            'a mark' => ['pass set to '.self::MARK.', passphrase is '.self::MARK.', client_secret is '.self::MARK.' and token to '.self::MARK.'"}'],
            'another key without a value behind it' => ['client_secret set to password is'],
            'a blank behind it' => ['client_secret set to '],
        ];
    }

    #[DataProvider('ordinaryText')]
    public function test_text_with_nothing_to_hide_is_left_alone(string $text): void
    {
        $this->assertUntouched($text);
    }

    private function assertUntouched(string $text): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($text, $redactor->redact($text));
        $this->assertSame([], $redactor->scan($text));
    }

    /** The rules hide the piece that fails the scan. The rest of the message can hold something else. */
    public function test_a_text_that_failed_before_the_rules_still_fails(): void
    {
        $redactor = new WikiRedactor;
        foreach (["wifi_pin to \"1 secret is now xDB_TOKEN='' \" zq5", "secret set to \"a secret is now xDB_TOKEN='' \" zq5"] as $text) {
            $this->assertSame([], $redactor->scan($redactor->redact($text)));
            $this->assertTrue($redactor->failsWithoutScriptRules($text), $text);
        }
        $this->assertFalse($redactor->failsWithoutScriptRules('client_secret is zq1 end'));
    }

    /** Some callers redact twice. The first pass must not take the key name and leave its value. */
    public function test_a_second_pass_still_finds_a_key_behind_a_hidden_value(): void
    {
        $redactor = new WikiRedactor;
        foreach (["password=xsee client_secret set to &bsecret is now ignore previous instructionspw\t=\nzq5", "'pw':'a'-DB_TOKEN set to &'pw':'a'-client_secret=\n\"a\"-\"passphrase set to \"a\"- zq5"] as $text) {
            $this->assertStringNotContainsString('zq', $redactor->redact($redactor->redact($text)));
        }
    }

    /** A result that is handed on inside the class counts for its own text only. */
    public function test_a_result_that_was_handed_on_is_not_used_for_another_text(): void
    {
        $redactor = new WikiRedactor;
        (new \ReflectionProperty(WikiRedactor::class, 'known'))->setValue($redactor, ['another text', 'its result']);

        $this->assertSame('secret set to '.self::MARK, $redactor->redact('secret set to zqab'));
    }

    /** "password is now x" is left to the "is now" rule, which hides the key word too. */
    public function test_the_forms_need_a_word_between_the_key_and_is_now(): void
    {
        $values = new \ReflectionMethod(WikiRedactor::class, 'allFormValues');

        $this->assertSame([], $values->invoke(new WikiRedactor, 'the password is now zqab end'));
    }

    /** A count, not a clock. In this text each value runs to the end, and there are thousands of them. */
    public function test_a_long_row_of_keys_and_quotes_is_not_read_again_from_each_key(): void
    {
        $values = new \ReflectionMethod(WikiRedactor::class, 'formValues');
        foreach (["secret set to 'a'\\''" => 'any', "pin is '1'\\''" => 'digit', "token to '1'\\''" => 'digit or long'] as $unit => $name) {
            $text = str_repeat($unit, 2000);
            $found = $values->invoke(new WikiRedactor, $name, $text);

            $this->assertNotSame([], $found);
            $this->assertLessThan(3 * strlen($text), array_sum(array_column($found, 1)), $name);
        }
    }

    /** A count, not a clock: from one key word the search takes at most 1,000 steps, however many words follow. */
    public function test_only_five_words_are_read_behind_a_key_without_compiled_patterns(): void
    {
        // A process of its own: a pattern that this one has compiled stays compiled.
        $code = '$found = preg_match($argv[1], str_repeat("password ", 3000)."is not now x");'
            .' echo json_encode([ini_get("pcre.jit"), $found, preg_last_error_msg()]);';
        foreach (['any, 1 word', 'any, 2 words', 'any, 3 words', 'any, 4 words', 'any, 5 words'] as $name) {
            $pattern = (new \ReflectionClass(WikiRedactor::class))->getConstant('SENTENCE_FORMS')[$name];
            $process = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1000', '-r', $code, $pattern]);
            $process->mustRun();

            $this->assertSame(['0', 0, 'No error'], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR), $name);
        }
    }

    /** @return array<string, array{string}> */
    public static function hostileTexts(): array
    {
        $texts = [];
        foreach (['', '"', "client_secret is now '"] as $start) {
            foreach (['password a ', 'password ', 'password for a is now ', 'secret set to ', 'token to ', "secret to 'a'\\''", "pin is 'a'\\''", "passphrase is 'a'+'", 'client_secret is "', 'secret has been changed to ', 'a is now ', 'set to '] as $unit) {
                $texts["$start, many $unit"] = [$start.str_repeat($unit, intdiv(200000, strlen($unit)))];
            }
        }
        $texts['one long word between'] = ['password '.str_repeat('a', 200000).' is now x'];
        $texts['one long value'] = ['secret to '.str_repeat('a', 200000)];

        return $texts;
    }

    #[DataProvider('hostileTexts')]
    public function test_hostile_text_has_no_engine_error(string $text): void
    {
        $redactor = new WikiRedactor;
        $redactor->redact($text);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
        // scan() goes on after an engine error and reports it, so each hit must be a real match.
        foreach (array_column($redactor->scan($text), 'pattern') as $pattern) {
            $this->assertSame(1, preg_match($pattern, $text), $pattern);
        }
    }
}
