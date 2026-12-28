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
