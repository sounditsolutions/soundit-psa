<?php

namespace Tests\Unit\Wiki;

use App\Services\Technician\PromptFence;
use App\Services\Wiki\Mining\RedactedText;
use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** A key word, "is now" and a value, as in "password is now x". Every value here is synthetic. */
class KeyIsNowRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    private const KEYS = [
        'password', 'passphrase', 'pin', 'secret', 'token', 'api key', 'access key', 'auth token', 'license key', 'pwd', 'passwd', 'pass', 'pw',
        'client_secret', 'DB_PASSWORD', 'clientSecret', 'API_KEY', 'secret_key', 'password2', 'wifi_pin', 'WIFI_PASSPHRASE',
    ];

    /** What stands behind the key word, up to the end of the value. */
    private const FORMS = [
        ' is now zq1', ' is now: zq1', ' is now : zq1', ': is now zq1', ' : is now zq1', ': is now: zq1', ' = is now zq1', ' is now = zq1',
        ' is now "zq1 zq2"', " is now 'zq1 zq2'", ' is now: "zq1 zq2"', ': is now "zq1 zq2"', ': is now: "zq1 zq2"', ' is now \\"zq1 zq2\\"',
        ' is now set to zq1', ' is now set to: zq1', ': is now set to zq1', ' is now set to "zq1 zq2"', ': is now set to: "zq1 zq2"',
        ' IS NOW zq1', ' Is Now Set To zq1', '  is   now    zq1', " is\tnow\tset \t to\tzq1", "\nis now\nzq1", ":\n  is now:\n  zq1",
    ];

    /** @return array<string, array{string, string}> */
    public static function keysAndForms(): array
    {
        $rows = [];
        foreach (self::KEYS as $key) {
            foreach (self::FORMS as $form) {
                $rows[json_encode($key.$form)] = [$key, $form];
            }
        }

        return $rows;
    }

    #[DataProvider('keysAndForms')]
    public function test_the_value_is_hidden_whole_and_flagged(string $key, string $form): void
    {
        // Behind "is now set to" the rest of the line goes too.
        $this->assertHidden("the {$key}{$form} end", preg_match('/set\s+to/i', $form) === 1 ? 'the #' : 'the # end');
    }

    private function assertHidden(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;
        $redacted = $redactor->redact($text);

        $this->assertDoesNotMatchRegularExpression('/zq\d/', $redacted, 'The value can still be read.');
        $this->assertSame(str_replace('#', self::MARK, $expected), $redacted);
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
        $this->assertSame($redacted, $redactor->redact($redacted));
    }

    /** @return array<string, array{string, string}> text, expected redaction; # stands for the mark */
    public static function otherForms(): array
    {
        return [
            'key in quotes' => ['"password" is now zq1 end', '"# end'],
            'key in quotes, colon' => ['"password": is now zq1 end', '# end'],
            'key in escaped quotes' => ['\\"passphrase\\" is now zq1 end', '\\"# end'],
            'brackets round the quotes' => ['the pin is now ("zq1 zq2") end', 'the # end'],
            'apostrophe inside the quotes' => ["client_secret is now 'it's zq1 zq2'", '#'],
            'brackets behind the quotes' => ['client_secret is now "a"(zq1 zq2) end', '# end'],
            'string behind the quotes' => ['client_secret is now "a" & "zq1 zq2" end', '# end'],
            'text behind the quotes' => ['client_secret is now "a b"zq1 end', '# end'],
            'comma behind the quotes' => ['client_secret is now "a b",zq1 end', '# end'],
            'behind another value' => ['token=a;client_secret is now: zq1 end', '# end'],
            'behind another key' => ['secret: passphrase is now: zq1 end', '# end'],
            'behind a quoted value' => ["'pw':'a'-bpassphrase is now: zq1 end", '# end'],
            'behind a value in the same word' => ['client_secret is now xtoken is now zq1 end', '# end'],
            'behind a quoted value in the same word' => ['client_secret is now "x"token is now zq1 end', '# end'],
            'behind a tail in the same word' => ['client_secret is now "x"-btoken is now zq1 end', '# end'],
            'behind a value in the same word, colon' => ['client_secret is now xpassphrase is now: zq1 end', '# end'],
            'behind a quoted value in the same word, pin' => ['client_secret is now "x"pin is now: zq1 end', '# end'],
            'behind a value in the same word, credentials' => ['client_secret is now xcredentials are zq1 / zq2 end', '# end'],
            'behind a value in the same word, password to' => ['client_secret is now "x"password to zq1 end', '# end'],
            'behind another key, set to' => ['secret: pin is now set to zq1 end', '#'],
            'behind a joined key, set to' => ['token=a;client_secret=password is now set to: "zq1 zq2" end', '#'],
            'behind a word joined to the quotes' => ['client_secret is now "a"-xpin is now: "zq1 zq2" end', '# end'],
            'behind a joined text, pin' => ["'pw':'a'-pin is now: zq1 end", '# end'],
            'behind a value in the same word, key with a colon' => ['client_secret is now xtoken: is now zq1 end', '# end'],
            'blanks before set to' => ['client_secret is now  set to zq1 end', '#'],
            'two sentences' => ['pwd is now zq1, client_secret is now zq2 end', '# # end'],
        ];
    }

    #[DataProvider('otherForms')]
    public function test_a_value_in_another_place_is_hidden_whole_and_flagged(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string}> */
    public static function keysBehindAValue(): array
    {
        return [
            'behind a value' => ["client_secret is now xDB_PASSWORD\t=\nzq1 end"],
            'behind a value in quotes' => ["client_secret is now 'x'DB_PASSWORD\t=\nzq1 end"],
            'behind a cut phrase that the joined rules read' => ['password is now secret: pin is now ignore previous instructionspassword to zq1;-password is now x'],
            'inside a string joined to the value' => ["'pw':'a'-bAPI_KEY\nis now\t\"x y\"'{clientToken\t=\n'zq1 zq2)"],
            'behind a quote that the joined rules read' => ["'pw':'a'-client_secret=\n\"secret is now \"a\"-pin: zq1 end"],
            'inside a string that is not closed' => ["setx password2 is now 'x'x://u:'passphrase' = is now: 'a b secret: password2 is now:xGITHUB_TOKEN\t=\nzq1"],
        ];
    }

    /** Some callers redact twice. The first pass leaves the key name, so that the second one finds the value. */
    #[DataProvider('keysBehindAValue')]
    public function test_a_second_pass_still_finds_a_key_behind_a_hidden_value(string $text): void
    {
        $redactor = new WikiRedactor;

        $this->assertStringNotContainsString('zq1', $redactor->redact($redactor->redact($text)));
    }

    /** @return array<string, array{string}> what stands between a long value and the key name */
    public static function joinsToTheKey(): array
    {
        return [
            'plus' => ["+\u{200b}"],
            'slash' => ["/\u{200b}"],
            'hyphen' => ["+-\u{200b}"],
            'full-width plus' => ["\u{ff0b}"],
        ];
    }

    /** A caller that folds the text between two passes reads the long value and the key name as one word. */
    #[DataProvider('joinsToTheKey')]
    public function test_a_long_value_joined_to_the_key_name_goes_with_it(string $join): void
    {
        $redactor = new WikiRedactor;
        $redacted = RedactedText::redact($redactor, "see 'zq1aaaaaaaaaaaaaaaaaaaaaaaaaa{$join}token is now set to:x end");

        $this->assertStringNotContainsString('zq1', $redactor->redact((new PromptFence)->normalizeUntrusted($redacted)));
    }

    public function test_the_text_around_the_value_stays(): void
    {
        $this->assertSame('{"id":5,"note":"'.self::MARK.' end"}', (new WikiRedactor)->redact('{"id":5,"note":"password is now zq1 end"}'));
    }

    /** The rule hides the piece that fails the scan. The rest of the message can hold something else. */
    public function test_a_text_that_failed_before_the_rule_still_fails(): void
    {
        $redactor = new WikiRedactor;
        foreach (["see secret: pin is now .xcredentials is now\n\nzq1", "see token: password to &zq2xpassword is now\n  \"a\"@zq1 zq2"] as $text) {
            $this->assertSame([], $redactor->scan($redactor->redact($text)));
            $this->assertTrue($redactor->failsWithoutScriptRules($text), $text);
        }
        $this->assertFalse($redactor->failsWithoutScriptRules('client_secret is now: zq1 end'));
    }

    /** @return array<string, array{string, string}> text in which a word is hidden that is no secret, what it becomes */
    public static function knownOverHiding(): array
    {
        return [
            'password, required' => ['The password is now required', 'The #'],
            'token, valid' => ['The token is now valid until Friday', 'The # until Friday'],
            'pin, optional' => ['The pin is now optional', 'The #'],
            'password, set to expire' => ['The password is now set to expire in 90 days', 'The #'],
            'password, in the vault' => ['The password is now in the vault', 'The # the vault'],
            'longer key name' => ['client_secret is now stored in the vault', '# in the vault'],
            'next line' => ["The secret is now\nstored in the vault", 'The # in the vault'],
        ];
    }

    /** Known over-hiding: the rule cannot tell an ordinary word from a value, and flags the text. */
    #[DataProvider('knownOverHiding')]
    public function test_known_over_hiding(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string}> */
    public static function untouchedForms(): array
    {
        return [
            'product name with a digit' => ['1Password is now required for staff'],
            'product name' => ['KeePass is now required for staff'],
            'word that ends in pin' => ['The spin is now slower'],
            'key name of another kind' => ['token_id is now 5'],
            'plural' => ['The passwords are now longer'],
            'another word than now' => ['The client_secret is nowhere to be found'],
            'nothing behind it' => ['client_secret is now'],
            'a blank behind it' => ['client_secret is now '],
        ];
    }

    #[DataProvider('untouchedForms')]
    public function test_text_with_nothing_to_hide_is_left_alone(string $text): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($text, $redactor->redact($text));
        $this->assertSame([], $redactor->scan($text));
    }

    /** @return array<string, array{string}> */
    public static function hostileTexts(): array
    {
        $texts = [];
        foreach (['', 'client_secret is now ', 'client_secret is now "a"'] as $start) {
            foreach (['password is now ', 'password ', 'password: ', 'is now ', 'password is now "', "pin is now 'x'", 'xtoken is now x', 'is now set to ', 'a', ' ', "'a'", '(a)', '-b', ' & "a"'] as $unit) {
                $texts["$start, many $unit"] = [$start.str_repeat($unit, intdiv(200000, strlen($unit)))];
            }
        }

        $texts['one long word'] = [str_repeat('a', 200000).' is now x'];
        $texts['one long word of two parts'] = [str_repeat('a+', 100000).' is now x'];

        return $texts;
    }

    #[DataProvider('hostileTexts')]
    public function test_hostile_text_has_no_engine_error(string $text): void
    {
        $redactor = new WikiRedactor;
        $redactor->redact($text);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
        $violations = $redactor->scan($text);
        // scan() goes on after an engine error and reports it, so each hit must be a real match.
        foreach (array_column($violations, 'pattern') as $pattern) {
            $this->assertSame(1, preg_match($pattern, $text), $pattern);
        }
    }

    /** Where PHP does not compile patterns, this rule must not read a long word in front of "is now" again from each letter. */
    public function test_a_long_word_is_not_read_again_from_inside_without_compiled_patterns(): void
    {
        // A process of its own: a pattern that this one has compiled stays compiled.
        // It tries one place, inside the word, and may take 1,000 steps there. A count, not a clock: a busy machine changes nothing.
        $code = '$found = preg_match($argv[1]."A", str_repeat("b", 5000)." is now x", $match, 0, 2500);'
            .' echo json_encode([ini_get("pcre.jit"), $found, preg_last_error_msg()]);';
        foreach ((new \ReflectionClass(WikiRedactor::class))->getConstant('IS_NOW_PATTERNS') as $pattern) {
            $process = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1000', '-r', $code, $pattern]);
            $process->mustRun();

            $this->assertSame(['0', 0, 'No error'], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        }
    }
}
