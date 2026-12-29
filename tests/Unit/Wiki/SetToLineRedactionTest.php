<?php

namespace Tests\Unit\Wiki;

use App\Services\Technician\PromptFence;
use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * "K is now set to V": the value runs to the end of the line, or to the quote that closes the field it stands in.
 * Every value here is synthetic.
 */
class SetToLineRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    private const SET = 'password is now set to ';

    private function assertHidden(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;
        $redacted = $redactor->redact($text);

        $this->assertSame(str_replace('#', self::MARK, $expected), $redacted);
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
        $this->assertContains('credential', array_column($redactor->scan((new PromptFence)->normalizeUntrusted($text)), 'class'));
        $this->assertSame($redacted, $redactor->redact($redacted));
    }

    /** @return array<string, array{string, string}> text, expected redaction; # stands for the mark */
    public static function wholeLines(): array
    {
        $rows = [
            'another key and ??= behind the value' => ['secret is now set to x DB_PASSWORD ??= zq3x', '#'],
            'another key and "here:" behind the value' => ['secret is now set to x password here: zq3x', '#'],
            'three words' => [self::SET.'Winter 2026 blue', '#'],
            'text in front' => ['Hi Bob. The '.self::SET.'Winter 2026 blue', 'Hi Bob. The #'],
            'ordinary sentence' => ['The password is now set to expire in 90 days', 'The #'],
            'a second sentence on the line' => ['The token is now set to renew every hour. Bob asked for a reminder on Friday.', 'The #'],
            'the next line stays' => [self::SET."Winter 2026 blue\nnext line", "#\nnext line"],
            'the next line stays, CRLF' => [self::SET."Winter 2026 blue\r\nnext line", "#\r\nnext line"],
            'the next line stays, CR' => [self::SET."Winter 2026 blue\rnext line", "#\rnext line"],
            'two lines' => [self::SET."Winter 2026\nsecret is now set to Sum mer\nend", "#\n#\nend"],
            'value on the next line' => ["password is now set to\nWinter 2026 blue\nend", "#\nend"],
            'line breaks in the wording' => ["password\nis\nnow\nset\nto\nWinter 2026 blue\nend", "#\nend"],
            'several blanks' => ["password  is \t now  set \t to  Winter 2026 blue", '#'],
            'capitals' => ['PASSWORD Is Now SET To Winter 2026 blue', '#'],
            'colon in front' => ['password: is now set to Winter 2026 blue', '#'],
            'blanks round the colon in front' => ['password  :  is now set to Winter 2026 blue', '#'],
            'colon behind' => ['password is now set to: Winter 2026 blue', '#'],
            'colon behind, no blank' => ['password is now set to:Winter 2026 blue', '#'],
            'blanks round the colon behind' => ['password is now set to  :  Winter 2026 blue', '#'],
            'equals sign behind' => ['password is now set to = Winter 2026 blue', '#'],
            'key in quotes' => ['"password" is now set to Winter 2026 blue', '"#'],
            'key in escaped quotes' => ['\\"password\\" is now set to Winter 2026 blue', '\\"#'],
            'letters in front of the key' => ['see my+DB/client-secret is now set to Winter 2026 blue', 'see #'],
            'value in quotes, comma' => [self::SET.'"Winter 2026", blue', '#'],
            'two values in quotes' => [self::SET.'"Winter", "2026 blue"', '#'],
            'value in brackets and quotes' => [self::SET.'("Winter 2026") blue 7', '#'],
            'value in single quotes' => [self::SET."'Winter 2026' blue", '#'],
            'capitals, a quote and a comma in the value' => ["PASSWORD IS NOW SET TO 5' 11\", blue", '#'],
            // The first value is read as the "is now" rule reads it, over a line end inside a joined text.
            'joined text over a line end' => [self::SET."\"a\" +\n\"b c\" blue 5' 11\", red\nend", "#\nend"],
            'joined text over a line end, blank in front of the colon' => [self::SET." : \"a\" +\n\"b c\" blue\nend", "#\nend"],
        ];
        foreach (['passphrase', 'pin', 'wifi_pin', 'pwd', 'pw', 'api key', 'client_secret', 'token2'] as $key) {
            $rows[$key] = ["the {$key} is now set to Winter 2026 blue", 'the #'];
        }

        return $rows;
    }

    #[DataProvider('wholeLines')]
    public function test_the_value_is_hidden_to_the_end_of_the_line(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string}> */
    public static function plainTextWithQuotes(): array
    {
        $rows = [];
        foreach (['"', "'", '\\"', '\\\\\\"'] as $quote) {
            foreach ([',', ';', ':', '}', ']', ')', ', "blue": ', '},', '"},', ','."\t"] as $sign) {
                $rows[] = [self::SET."5' 11{$quote}{$sign} blue"];
                $rows[] = ['He said "'.self::SET."5' 11{$quote}{$sign} blue\""];
                $rows[] = ['Note: "'.self::SET."5' 11{$quote}{$sign} blue\""];
                $rows[] = ['{"a":"b"} '.self::SET."5' 11{$quote}{$sign} blue"];
                $rows[] = ["Bob's ".self::SET."5' 11{$quote}{$sign} blue"];
            }
        }

        return $rows;
    }

    /** A quote in a value outside a field with a name in quotes never ends it, whatever sign follows. */
    #[DataProvider('plainTextWithQuotes')]
    public function test_a_quote_in_plain_text_does_not_end_the_value(string $text): void
    {
        $this->assertHidden($text, substr($text, 0, strpos($text, self::SET)).'#');
    }

    /** @return array<string, array{string, string}> */
    public static function fields(): array
    {
        $v = self::SET.'Winter 2026 blue';

        return [
            'JSON, next field' => ['{"note":"'.$v.'","id":5}', '{"note":"#","id":5}'],
            'JSON, blanks' => ["{\"note\" \t: \t\"{$v}\" , \"id\": 5}", "{\"note\" \t: \t\"#"],
            'JSON, blank behind the comma' => ['{"note" : "'.$v.'", "id": 5}', '{"note" : "#", "id": 5}'],
            'JSON, last field' => ['{"id":5,"note":"'.$v.'"}', '{"id":5,"note":"#"}'],
            'JSON, last field, line break' => ["{\"note\":\"{$v}\"}\nend", "{\"note\":\"#\"}\nend"],
            'JSON, last field in a list' => ['[{"note":"'.$v.'"}]', '[{"note":"#"}]'],
            'JSON, next object' => ['[{"note":"'.$v.'"}, {"id":5}]', '[{"note":"#"}, {"id":5}]'],
            'JSON, next field behind a brace' => ['{"a":{"note":"'.$v.'"},"id":5}', '{"a":{"note":"#"},"id":5}'],
            'JSON, one field on each line' => ["  \"note\": \"{$v}\",\n  \"id\": 5", "  \"note\": \"#\",\n  \"id\": 5"],
            'JSON, one field on each line, blank at the end' => ["  \"note\": \"{$v}\", \n  \"id\": 5", "  \"note\": \"#\", \n  \"id\": 5"],
            'JSON, later in the field' => ['{"note":"Hi Bob. The '.$v.'","id":5}', '{"note":"Hi Bob. The #","id":5}'],
            'JSON, second field' => ['{"a":"b","note":"'.$v.'","id":5}', '{"a":"b","note":"#","id":5}'],
            'JSON, escaped quotes in the value' => ['{"note":"'.self::SET.'Win \\"ter\\", 2026 blue","id":5}', '{"note":"#","id":5}'],
            'JSON, two fields' => ['{"a":"'.$v.'","b":"token is now set to Sum mer 2","id":5}', '{"a":"#","b":"#","id":5}'],
            'escaped JSON' => ['{\\"note\\":\\"'.$v.'\\",\\"id\\":5}', '{\\"note\\":\\"#\\",\\"id\\":5}'],
            'JSON escaped twice' => ['{\\\\\\"note\\\\\\":\\\\\\"'.$v.'\\\\\\",\\\\\\"id\\\\\\":5}', '{\\\\\\"note\\\\\\":\\\\\\"#\\\\\\",\\\\\\"id\\\\\\":5}'],
            'JSON in a JSON field' => ['{"body":"{\\"note\\":\\"'.$v.'\\"}","n":7}', '{"body":"{\\"note\\":\\"#\\"}","n":7}'],
            'JSON in the last JSON field' => ['{"body":"{\\"note\\":\\"'.$v.'\\"}"}', '{"body":"{\\"note\\":\\"#\\"}"}'],
            'PHP array' => ["['note' => '{$v}', 'id' => 5]", "['note' => '#', 'id' => 5]"],
            'PHP array, no blanks' => ["['note'=>'{$v}','id'=>5]", "['note'=>'#','id'=>5]"],
            'PHP array, last field' => ["\$x = ['note' => '{$v}'];", "\$x = ['note' => '#'];"],
            'PHP array, the other quote in the value' => ["['note' => '".self::SET."Win\", \"2026 blue', 'id' => 5]", "['note' => '#', 'id' => 5]"],
            'single quotes, colon' => ["{'note': '{$v}', 'id': 5}", "{'note': '#', 'id': 5}"],
            'tabs round the colon' => ["{\"note\"\t:\t\"{$v}\",\"id\":5}", "{\"note\"\t:\t\"#\",\"id\":5}"],
            'tab in front of the next name' => ["{\"note\":\"{$v}\",\t\"id\":5}", "{\"note\":\"#\",\t\"id\":5}"],
            'blank between the brackets' => ['[{"note":"'.$v.'"} ]', '[{"note":"#"} ]'],
            'tab between the brackets' => ["[{\"note\":\"{$v}\"}\t]", "[{\"note\":\"#\"}\t]"],
            'tab in front of the line end' => ["\"note\": \"{$v}\",\t\nend", "\"note\": \"#\",\t\nend"],
            'CRLF behind the comma' => ["\"note\": \"{$v}\",\r\n\"id\": 5", "\"note\": \"#\",\r\n\"id\": 5"],
            'semicolon at the end of the line' => ['"note": "'.$v.'";', '"note": "#";'],
            'JSON in single quotes' => ["'{\"note\":\"{$v}\"}'", "'{\"note\":\"#\"}'"],
            'JSON escaped twice in an escaped JSON field' => ['{\\"body\\":\\"{\\\\\\"note\\\\\\":\\\\\\"'.$v.'\\\\\\"}\\"}', '{\\"body\\":\\"{\\\\\\"note\\\\\\":\\\\\\"#\\\\\\"}\\"}'],
            'a list behind the comma' => ["['note' => '{$v}', ['id' => 5]]", "['note' => '#', ['id' => 5]]"],
            'next name of 64 characters' => ['{"note":"'.$v.'","'.str_repeat('n', 64).'":5}', '{"note":"#","'.str_repeat('n', 64).'":5}'],
            'escaped quotes in front of the sentence' => ['{"note":"He said \\"Hi\\". The '.$v.'","id":5}', '{"note":"He said \\"Hi\\". The #","id":5}'],
        ];
    }

    #[DataProvider('fields')]
    public function test_the_quote_that_closes_the_field_ends_the_value(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string, string}> */
    public static function fieldsHiddenToTheEnd(): array
    {
        $v = self::SET.'Winter 2026 blue';

        return [
            // The closing quote is joined to the first word, which is read as the "is now" rule reads it.
            'one word' => ['{"note":"'.self::SET.'Winter","id":5}', '{"note":"#'],
            'text behind the object' => ['{"note":"'.$v.'"} next', '{"note":"#'],
            'round bracket' => ["array('note' => '{$v}') next", "array('note' => '#"],
            'list without names' => ['["'.$v.'","id 5"]', '["#'],
            'name without quotes' => ['{note: "'.$v.'", id: 5}', '{note: "#'],
            'next name longer than 64 characters' => ['{"note":"'.$v.'","'.str_repeat('n', 65).'":5}', '{"note":"#'],
            'next field without a colon' => ['"note": "'.self::SET.'5\' 11", "blue"', '"note": "#'],
            'next field with a line break in its name' => ["\"note\": \"{$v}\", \"b\nc\": 5", "\"note\": \"#\nc\": 5"],
            'two commas' => ['"note": "'.$v.'",, ', '"note": "#'],
            'other number of backslashes' => ['{"note":"'.$v.'\\",\\"id\\":5', '{"note":"#'],
            'fewer backslashes' => ['{\\"note\\":\\"'.$v.'","id":5', '{\\"note\\":\\"#'],
            'other quote' => ['{"note":"'.$v."','id':5", '{"note":"#'],
            'backslash in the next name' => ['"note": "'.$v.'", "a\\b": 5', '"note": "#'],
            'other quote in the next name' => ['"note": "'.$v.'", "a\'b": 5', '"note": "#'],
            'next name empty' => ['"note": "'.$v.'", "": 5', '"note": "#'],
            'next field with a CR in its name' => ["\"note\": \"{$v}\", \"b\rc\": 5", "\"note\": \"#\rc\": 5"],
            'next field without a comma' => ['{"note":"'.$v.'"}""b": 5', '{"note":"#'],
            'one word, tab in front of the next name' => ['{"note":"'.self::SET."Winter\",\t\"id\":5}", '{"note":"#'],
            'CR in the field' => ["\"note\": \"{$v}\rnext", "\"note\": \"#\rnext"],
            // The sentence does not stand on the line on which the field opens.
            'line end in front of the sentence' => ["\"note\": \"Hi\n{$v}\", \"id\": 5", "\"note\": \"Hi\n#"],
            'CR in front of the sentence' => ["\"note\": \"Hi\r{$v}\", \"id\": 5", "\"note\": \"Hi\r#"],
        ];
    }

    /** Where the end of the field is not certain, the rest of the line is hidden. */
    #[DataProvider('fieldsHiddenToTheEnd')]
    public function test_the_rest_of_the_line_is_hidden_where_the_end_of_the_field_is_not_certain(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** @return array<string, array{string, string}> */
    public static function readableBehindTheStop(): array
    {
        return [
            // In these the quote does not close the field: a quote in the value was not escaped.
            'a name and a colon' => ['He wrote "note": "'.self::SET.'5\' 11", "blue": red', 'He wrote "note": "#", "blue": red'],
            'an apostrophe' => ["'note': '".self::SET."the dogs 2026', 'blue': red", "'note': '#', 'blue': red"],
            // The value itself holds the next lines.
            'the next line' => ['"note": "'.self::SET."Winter 2026\",\nblue", "\"note\": \"#\",\nblue"],
        ];
    }

    /** Known limit: in a text that looks like a field with a name in quotes, a quote that looks like its end stops the rule. */
    #[DataProvider('readableBehindTheStop')]
    public function test_known_limit_text_behind_a_quote_that_looks_like_the_end_of_the_field_stays(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** The first pattern takes the key word of the second sentence with it. The second value stands on the next line. */
    public function test_a_second_sentence_on_the_line_is_read_from_its_own_start(): void
    {
        $this->assertHidden("password is now set to a b', secret is now set to\nWinter 2026\nend", "#\nend");
        $this->assertHidden("password is now set to a b') secret is now set to\nWinter 2026\nend", "#\nend");
        $this->assertHidden("password is now set to a b': secret is now set to\nWinter 2026\nend", "#\nend");
        $this->assertHidden("password is now set to a b'; secret is now set to\nWinter 2026\nend", "#\nend");
        $this->assertHidden("password is now set to a b', SECRET IS NOW SET TO\nWinter 2026\nend", "#\nend");
        $this->assertHidden("password is now set to a b', secret is now set to \"x\" +\n\"y z\" blue\nend", "#\nend");
    }

    /** @return array<string, array{string, string}> */
    public static function leftByTheSecondReading(): array
    {
        $token = "\u{ff54}\u{ff4f}\u{ff4b}\u{ff45}\u{ff4e}";

        return [
            // An address with an @ is left, and with it all other words behind the first one.
            'an address with an @' => [self::SET.'Winter 2026 https://bob@pc.example/x blue', '# 2026 https://bob@pc.example/x blue'],
            // A caller that folds the text and redacts again hides this value.
            'a key name in other characters' => [self::SET."Winter 2026 {$token}: blue", "#{$token}: blue"],
            'a key name in other characters on the next line' => ["see my-pass is now set to _PASS=\n]{$token}: blue", "see #\n]{$token}: blue"],
        ];
    }

    /** Known limit: the second reading in withAdded() leaves these, as it does for the other added rules. */
    #[DataProvider('leftByTheSecondReading')]
    public function test_known_limit_an_address_and_a_key_name_in_other_characters_stay(string $text, string $expected): void
    {
        $this->assertHidden($text, $expected);
    }

    /** Letters, digits and signs joined to the front of the key word go with it, also where only this rule reads the text. */
    public function test_what_is_joined_to_the_front_of_the_key_word_goes_with_it(): void
    {
        $token = "\u{ff54}\u{ff4f}\u{ff4b}\u{ff45}\u{ff4e}";
        foreach (['t-', 't/', 't+', '-', '/', '+', "\u{e9}", 't_9-'] as $front) {
            $this->assertHidden("see {$front}pass is now set to _PASS=\n]{$token}: blue", "see #\n]{$token}: blue");
        }
    }

    /** The second reading is made with all rules before this one, the "is now" rule and the sentence forms among them. */
    public function test_the_second_reading_uses_the_is_now_rule_and_the_sentence_forms(): void
    {
        $this->assertHidden('pw to ;secret is now set to Winter 2026', 'pw to #');
        $this->assertSame('pw to '.self::MARK, (new WikiRedactor)->redact("pw to pin is now set to\n\u{ff54}\u{ff4f}\u{ff4b}\u{ff45}\u{ff4e}=zq1"));
    }

    /** What the rules before this one leave is known by a reader without it. */
    public function test_a_reader_without_the_rule_hides_the_first_word_only(): void
    {
        $this->assertSame(self::MARK.' 2026 blue', (new WikiRedactor(readsSetTo: false))->redact(self::SET.'Winter 2026 blue'));
    }

    /** Without the rule the result fails the scan, so a caller that asks must be told. */
    public function test_a_text_that_fails_only_without_the_rule_is_reported(): void
    {
        foreach (['://@_secret is now set to Winter 2026', 'https://@h_secret is now set to Winter 2026'] as $text) {
            $this->assertTrue((new WikiRedactor)->failsWithoutScriptRules($text), $text);
        }
        $this->assertFalse((new WikiRedactor)->failsWithoutScriptRules(self::SET.'Winter 2026 blue'));
    }

    /** @return array<string, array{string, array{bool, bool, bool}}> text; folded result passes with all rules, without the forms, without this rule */
    public static function passesWithOneReaderAfterTheFold(): array
    {
        return [
            'all rules' => ["://@token is now set to pa\u{200b}ssis@", [true, false, false]],
            'without the forms' => ["pass is now a \u{ff30}AS\u{ff33} to 1://@toke\u{200b}n==", [false, true, false]],
            'without this rule' => ["pass o @ pass is now set to _\u{ff34}\u{ff2f}\u{ff2b}\u{ff25}\u{ff2e} is now://@", [false, false, true]],
        ];
    }

    /** Only one of the three folded results passes the scan here. Each one alone is enough for the older check to count. */
    #[DataProvider('passesWithOneReaderAfterTheFold')]
    public function test_one_folded_result_that_passes_is_enough_to_report_the_text(string $text, array $passes): void
    {
        $folded = new \ReflectionMethod(WikiRedactor::class, 'passesWhenFolded');
        $this->assertSame($passes, array_map(
            fn (WikiRedactor $reader): bool => $folded->invoke($reader, $text),
            [new WikiRedactor, new WikiRedactor(readsForms: false), new WikiRedactor(readsSetTo: false)],
        ));

        $this->assertTrue((new WikiRedactor)->failsWithoutScriptRules($text));
    }

    /** Where PHP does not compile patterns, a long word in front of "is now set to" must not be read again from each letter. */
    public function test_a_long_word_is_not_read_again_from_inside_without_compiled_patterns(): void
    {
        // A process of its own: a pattern that this one has compiled stays compiled.
        // It tries one place, inside the word, and may take 1,000 steps there. A count, not a clock: a busy machine changes nothing.
        $code = '$found = preg_match($argv[1]."A", str_repeat("b", 5000)." is now set to x", $match, 0, 2500);'
            .' echo json_encode([ini_get("pcre.jit"), $found, preg_last_error_msg()]);';
        foreach ((new \ReflectionClass(WikiRedactor::class))->getConstant('SET_TO_PATTERNS') as $name => $pattern) {
            $process = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1000', '-r', $code, $pattern]);
            $process->mustRun();

            $this->assertSame(['0', 0, 'No error'], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR), $name);
        }
    }

    /** @return array<string, array{string}> */
    public static function untouched(): array
    {
        return [
            'no key word' => ['The mode is now set to dark 2026 blue'],
            'word that ends in pin' => ['The spin is now set to 5 turns'],
            'product name' => ['1Password is now set to auto for all'],
            'key name of another kind' => ['token_id is now set to 5 for all'],
            'field without a key word' => ['{"note":"The mode is now set to dark 2026","id":5}'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_a_text_without_a_key_word_or_a_value_is_left_alone(string $text): void
    {
        $this->assertSame($text, (new WikiRedactor)->redact($text));
        $this->assertSame([], (new WikiRedactor)->scan($text));
    }

    /** With no value behind "set to", only the "is now" rule reads the text, and it takes "set" as the value. */
    public function test_nothing_behind_set_to_is_left_to_the_is_now_rule(): void
    {
        $this->assertHidden('password is now set to', '# to');
        $this->assertHidden("password is now set to  \n", "# to  \n");
    }

    /** Other words than "set to" are left to the "is now" rule, which hides one word. */
    public function test_is_now_alone_still_hides_one_word(): void
    {
        $this->assertHidden('The token is now valid until Friday', 'The # until Friday');
    }

    /** One search after another fails, in a process of its own. A part of the text is never given back as the result. */
    public function test_a_failed_search_withholds_the_whole_text(): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/set-to-engine-error.php']);
        $process->mustRun();
        $row = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertStringEndsWith("\nend", $row['normal']);
        $this->assertNotSame(self::MARK, $row['normal']);
        $this->assertGreaterThan(20, $row['calls']);
        $this->assertSame(array_fill(1, $row['calls'], self::MARK), $row['failed']);
    }
}
