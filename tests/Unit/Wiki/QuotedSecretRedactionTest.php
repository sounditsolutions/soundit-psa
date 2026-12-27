<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Every value here is synthetic. Some texts are joined from two parts, so that a credential scan of the source passes them. */
class QuotedSecretRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** @return array<string, array{string, string}> text, expected redaction */
    public static function hiddenForms(): array
    {
        return [
            'json compact' => ['{"user":"bob","password":"zq1","host":"pc"}', '{"user":"bob",'.self::MARK.',"host":"pc"}'],
            'json spaced, two words' => ['{"password" : "zq1 zq2", "host":"pc"}', '{'.self::MARK.', "host":"pc"}'],
            'json api_key' => ['{"api_key":"zq1"}', '{'.self::MARK.'}'],
            'json access key' => ['{"Access-Key":"zq1"}', '{'.self::MARK.'}'],
            'json auth_token' => ['{"auth_token":"zq1"}', '{'.self::MARK.'}'],
            'php array' => ["['password' => 'zq1 zq2', 'host' => 'pc']", '['.self::MARK.", 'host' => 'pc']"],
            'quoted key, equals sign' => ["@{'password'='zq1 zq2'}", '@{'.self::MARK.'}'],
            'other quote inside' => ['{"password":"zq1\'s zq2"}', '{'.self::MARK.'}'],
            'escaped quote inside' => ['{"password":"zq1\\" zq2","host":"pc"}', '{'.self::MARK.',"host":"pc"}'],
            'value ends in a backslash' => ['{"password":"zq1\\\\","host":"pc"}', '{'.self::MARK.',"host":"pc"}'],
            'doubled quote inside' => ["@{'password'='zq1'' zq2'; 'host'='pc'}", '@{'.self::MARK."; 'host'='pc'}"],
            'one level of escaping' => ['{"log":"{\\"password\\":\\"zq1 zq2\\",\\"host\\":\\"pc\\"}"}', '{"log":"{'.self::MARK.',\\"host\\":\\"pc\\"}"}'],
            'bare number' => ['{"password": 90210, "host":"pc"}', '{'.self::MARK.', "host":"pc"}'],
            'bare word' => ["'password' => zq1", self::MARK],
            'bare word that starts like null' => ['{"password": nullzq1 }', '{'.self::MARK.' }'],
            'bare number before a second key' => ['{"token":90210,"password":"zq1 zq2"}', '{'.self::MARK.','.self::MARK.'}'],
            'cut in the middle' => ["{\"password\":\"zq1 zq2, zq3\nnext line", '{'.self::MARK."\nnext line"],
            'cut in the middle, escaped' => ["{\\\"password\\\":\\\"zq1 zq2\nnext line", '{'.self::MARK."\nnext line"],
            'plain key, double quotes' => ['set password='.'"zq1 zq2" now', 'set '.self::MARK.' now'],
            'plain key, single quotes' => ['password: '."'zq1 zq2' now", self::MARK.' now'],
            'plain key, arrow' => ["password => 'zq1 zq2' now", self::MARK.' now'],
            'plain key, escaped quotes' => ['set password=\\"zq1 zq2\\" now', 'set '.self::MARK.' now'],
            'plain key, cut in the middle' => ["password=\"zq1 zq2 zq3\nnext line", self::MARK."\nnext line"],
            // The plain-key rule has always run to the next space; it must not hide less now.
            'plain key, text joined to the quote' => ['password='."'zq1'zq2 now", self::MARK.' now'],
            'plain key, then a quoted key' => ['password=zq1,"secret":"zq2 zq3"', self::MARK],
            'plain key, then a quoted key with a list' => ['password=zq1,"secret":["zq2"]', self::MARK],
            'connection string, then a quoted key' => ['{"url":"mysql://bob:zq1@db.example.test/x","password":"zq2 zq3"}', '{"url":"'.self::MARK.'}'],
            'plain key, value over two lines' => ["password=\"zq1\nzq2\"\nnext line", self::MARK."\nnext line"],

            // Letters, digits and underscores in front of the key word.
            'snake_case' => ['use client_secret=zq1 now', 'use '.self::MARK.' now'],
            'snake_case, db' => ['db_password=zq1', self::MARK],
            'snake_case, short word' => ['db_pass=zq1', self::MARK],
            'env name, two words' => ['DB_PASSWORD='.'"zq1 zq2" next', self::MARK.' next'],
            'env name, nothing between' => ['PGPASSWORD=zq1 psql', self::MARK.' psql'],
            'camelCase' => ['clientSecret: zq1', self::MARK],
            'digit in front' => ['oauth2_token=zq1', self::MARK],
            // In a web address the next & starts another field, which is not part of the value.
            'web address, field after the value' => ['/users?access_token=zq1&note=read me', '/users?'.self::MARK.'&note=read me'],
            'web address, two values' => ['?a=1&client_secret=zq1%26zq2&b=2&refresh_token=zq3&c=3', '?a=1&'.self::MARK.'&b=2&'.self::MARK.'&c=3'],
            'web address, last field' => ['?a=1&client_secret=zq1 now', '?a=1&'.self::MARK.' now'],
            'web address, quoted value' => ['?client_secret='.'"zq1&zq2 zq3"&b=2', '?'.self::MARK.'&b=2'],
            'web address, text joined to a quoted value' => ['?client_secret='.'"zq1&zq2"zq3&b=2', '?'.self::MARK.'&b=2'],
            'web address, last field, a second key name before the value' => ['?a=1&client_secret=a_token= zq1 now', '?a=1&'.self::MARK.' now'],
            'web address, quote inside the value' => ['?client_secret=zq1"zq2&b=2', '?'.self::MARK.'&b=2'],
            'web address, a second key name as the value' => ['?client_secret=a_token=zq1&b=2', '?'.self::MARK.'&b=2'],
            'not a web address' => ['use client_secret=zq1&zq2 now', 'use '.self::MARK.' now'],
            'empty quotes, then a value' => ['client_secret=""zq1', self::MARK],
            'quoted snake_case' => ['{"client_secret":"zq1"}', '{'.self::MARK.'}'],
            'quoted camelCase' => ['{"clientSecret":"zq1"}', '{'.self::MARK.'}'],
            'quoted kebab-case' => ['{"x-api-key":"zq1"}', '{'.self::MARK.'}'],
            'quoted dotted' => ['{"spring.password":"zq1"}', '{'.self::MARK.'}'],
            'quoted with a space' => ['{"WiFi Password":"zq1 zq2"}', '{'.self::MARK.'}'],
            'quoted, escaped, in front' => ['{\\"client_secret\\":\\"zq1 zq2\\"}', '{'.self::MARK.'}'],
            'quoted, start of the key cut off' => ['ent_secret":"zq1 zq2"}', 'ent_'.self::MARK.'}'],

            // What may stand behind the key word.
            'suffix key' => ['secret_key=zq1', self::MARK],
            'suffix hash' => ['password_hash=zq1', self::MARK],
            'suffix value' => ['{"secretValue":"zq1"}', '{'.self::MARK.'}'],
            'suffix text' => ['{"secretText":"zq1"}', '{'.self::MARK.'}'],
            'suffix confirmation' => ['{"password_confirmation":"zq1"}', '{'.self::MARK.'}'],
            'suffix number' => ['password2=zq1', self::MARK],

            'plain key, colon and equals' => ['password := zq1', self::MARK],
            'prefixed key, colon and equals' => ['client_secret := zq1', self::MARK],
            'plain key, then a quoted key on the next line' => ["password:\n\"secret\":\"zq1 zq2\"", self::MARK],
            'cut in the middle, quotes on a later line' => ["password=\"zq1 zq2\nsay \"hi\" now", self::MARK."\nsay \"hi\" now"],
            'three quotes' => ['"password":"""zq1 zq2"""', self::MARK],
            'bare value with a comma inside' => ['{"token":zq1,zq2 }', '{'.self::MARK.' }'],
            'passwd' => ['db_passwd=zq1', self::MARK],
            'pwd' => ['{"db_pwd":"zq1"}', '{'.self::MARK.'}'],
            'license key' => ['{"license_key":"zq1"}', '{'.self::MARK.'}'],

            // Two key words in a row, and other mixed text where the first draft of this rule left a
            // value that the rule before it had hidden.
            'two keys, arrow first' => ['password => token: zq1 now', self::MARK.' now'],
            'two keys, colon and equals first' => ['password := token is zq1 now', self::MARK.' now'],
            'two keys, second of two words' => ['pw => api key = zq1 now', self::MARK.' now'],
            'two keys, second on the next line' => ["pw:=\napi key=zq1 now", self::MARK.' now'],
            'quoted key, then a plain key' => ['"token":password is zq1 now', self::MARK.' now'],
            'quoted key with spaces, then a plain key' => ['{"secret" : pass was zq1 now', '{'.self::MARK.' now'],
            'quoted key, escaped, then a plain key' => ['\\"token\\":pw = zq1 now', self::MARK.' now'],
            'quoted key, then a plain key of two words' => ['"token" => api key : zq1 now', self::MARK.' now'],
            'quoted key with a value, then a plain key' => ['"pw"=5;secret is zq1 now', self::MARK.' now'],
            'quoted key with a value, then a plain key, comma' => ['"token":90210,password is zq1 now', self::MARK.' now'],
            'quoted key, then a plain key joined to more text' => ['"secret":pass="zq1"}zq2 now', self::MARK.' now'],
            'plain key, then a quoted key and empty quotes' => ['token=pw"=>""zq1 now', self::MARK.' now'],
            'quoted key, then a sentence' => ['"password":pin is now zq1 now', self::MARK.' now'],
            'quoted key, then credentials are' => ['"pw":credentials are zq1 now', self::MARK.' now'],
            'web address, then a quoted key and a plain key' => ['https://u:"token":password is zq1 now', 'https://u:'.self::MARK.' now'],
            'connection string, then a quoted key and empty quotes' => ['mysql://bob:zq1@h"token":""zq2 now', self::MARK.' now'],
            // The rule before this one refused these; here only the earlier rules match.
            'connection string, then a quoted key and a bracket' => ['mysql://bob:zq1@"token":) now', self::MARK.' now'],
            'connection string, then a quoted key and a comma' => ['redis://bob:zq1@"pw":, next', self::MARK.' next'],
            'connection string, then a quoted key and a brace' => ['x://bob:zq1@"pw": } now', self::MARK.' } now'],
            'connection string, then an escaped quoted key' => ['mysql://bob:zq1@\\"token\\":; now', self::MARK.' now'],
            'quoted key, empty quotes, then text' => ['{"client_secret":""zq1}', '{'.self::MARK.'}'],
            'quoted key, text joined to the quote' => ["{'password':'zq1'zq2, 'host':'pc'}", '{'.self::MARK.", 'host':'pc'}"],
            'quoted key, a prefixed key joined to the quote' => ['"password":"zq1"client_secret= '.'"zq2 zq3" now', self::MARK.' now'],
            'quoted key, a cut-off quoted key joined to the quote' => ['"pw":"zq1"token":zq2 now', self::MARK.' now'],
            'quoted key, a sentence joined to the quote' => ['"pw":"zq1"password to zq2 now', self::MARK.' now'],
            'quoted key, a pin joined to the quote' => ['"pw":"zq1"pin is now zq2 now', self::MARK.' now'],
            'quoted key, credentials joined to the quote' => ['"pw":"zq1"credentials are zq2 now', self::MARK.' now'],
            'quoted key, a sentence later in the joined text' => ['"pw":""a=pin is now zq2 now', self::MARK.' now'],
            'quoted key, a short key word joined to the quote' => ['"pw":"zq1"pass => zq2 now', self::MARK.' now'],
            'connection string, then a quoted key and joined credentials' => ['x://u:zq1@"token":""a=credentials are zq2 now', self::MARK.' now'],
            'quoted key, markup after the quote' => ['"password":"zq1"<br>next', self::MARK.'<br>next'],
            'quoted key, the next key without quotes' => ['{"password":"zq1",host:"pc"}', '{'.self::MARK.',host:"pc"}'],
            'prefixed key, then a sentence' => ['client_secret: pin is now zq1 now', self::MARK.' now'],
            // Both rules left these two before.
            'two keys, colon first' => ['token: password is zq1 now', self::MARK.' now'],
            'two keys, is first' => ['password is token => zq1 now', self::MARK.' now'],
            'two keys, nothing behind the second' => ["token=\nDB_PASSWORD=\nDB_HOST=pc", self::MARK."\nDB_HOST=pc"],
            'three keys' => ['password => token => secret => zq1 now', self::MARK.' now'],
            'prefixed key, then a quoted key with a list' => ['client_secret=zq1,"secret":["zq2"] now', self::MARK.' now'],
            'long path in front of a prefixed key' => [str_repeat('Zq3x', 9).'/zq1token: zq2 now', self::MARK.' now'],
            'key block inside a connection string' => ['x://-----BEGIN KEY-----zq1-----END KEY-----"@zq2 now', self::MARK.' now'],
            // A value that runs on through ; or , into the next key name takes the value behind that name too.
            'quoted key, then a joined prefixed key' => ["@{'refresh_token'=\$rt;client_secret = "."'zq1 zq2'}", '@{'.self::MARK.'}'],
            'quoted key with a number, then a joined key' => ['{"token":5,clientSecret: '.'"zq1"}', '{'.self::MARK.'}'],
            'plain key, then a joined prefixed key' => ['token=$rt;client_secret = zq1 now', self::MARK.' now'],
            'plain key, then a joined plain key' => ['password=abc,secret = zq1 now', self::MARK.' now'],
            'plain key, then a joined key with two words' => ['password=abc;db_password='.'"zq1 zq2" now', self::MARK.' now'],
            'prefixed key, then a joined key with two words' => ['a_token=abc;client_secret='.'"zq1 zq2" now', self::MARK.' now'],
            'connection string, then a joined key' => ['mysql://bob:zq1@h;password = zq2 now', self::MARK.' now'],
            'quoted value, then a joined key' => ['password='.'"abc";client_secret = zq1 now', self::MARK.' now'],
            'joined key, then a quoted key' => ['password=abc;token='.'"secret":"zq1 zq2" now', self::MARK.' now'],
            'joined key, then a sentence' => ['"token":5;secret = pin is now zq1 now', self::MARK.' now'],
            // The same quote inside a value that was not escaped.
            'apostrophe in a value' => ["['password' => 'Bob's_zq1', 'host' => 'pc']", '['.self::MARK.", 'host' => 'pc']"],
            'apostrophe and spaces in a value' => ["{'pw': 'it's zq1 zq2', 'host': 'pc'}", '{'.self::MARK.", 'host': 'pc'}"],
            'apostrophe, then a sign' => ["['password' => 'it'!zq1', 'host' => 'pc']", '['.self::MARK.", 'host' => 'pc']"],
            'apostrophe, then a key word that is no key' => ["['token' => 'a'mypinzq1', 'host' => 'pc']", '['.self::MARK.", 'host' => 'pc']"],
            'double quote in a value' => ['{"password":"ab"cd zq1"}', '{'.self::MARK.'}'],
            'joined text, then a longer key with an ending' => ['"password":"a"client_secret_key = zq1 now', self::MARK.' now'],
            'joined key, then a further key word' => ['"token":;secret = token was zq1 now', self::MARK.' now'],
            'joined text with a key word that is no key' => ["'pw':'zq1'mypinzq2 now", self::MARK.' now'],
            'joined text, then a quoted word' => ["'pw':'zq1'b 'host' is up", self::MARK." 'host' is up"],
            'joined text, then a comma and a plural' => ["'pw':'zq1'b, the pcs', ok", self::MARK.", the pcs', ok"],
            'joined text, then a plural on the next line' => ["'pw':'zq1'b
the pcs', ok", self::MARK."
the pcs', ok"],
            'joined text, then a longer key' => ["'secret'=>'a'b_token = zq1 now", self::MARK.' now'],
            'joined text that is no key: a word glued on' => ["{'pw':'zq1'passwordzq2 = x}", '{'.self::MARK.' = x}'],
            'joined text that is no key: pin' => ['{"password":"zq1"pin=zq2}', '{'.self::MARK.'}'],
            'joined text that is no key: credentials' => ['"pw":"zq1"credentials:zq2 now', self::MARK.' now'],
            'joined text that is no key: another ending' => ['"pw":"zq1"tokenzq2=zq3 now', self::MARK.' now'],
            'joined text, then a plain key in words' => ["'pw':'zq1'!token is zq2 now", self::MARK.' now'],
            'joined text, then a pin in words' => ["'pw':'zq1'b-pin is now zq2 now", self::MARK.' now'],
            'joined text, then a plain key and two words' => ["'pw':'a'password is 'zq1 zq2' now", self::MARK.' now'],
            'plain key, then text and a plural' => ['password='."'zq1' for the users', ok", self::MARK." for the users', ok"],
            'joined text that touches a pin in words' => ["'pw':'a'zq1pin is now zq2 now", self::MARK.' now'],
            'joined text that touches credentials in words' => ["'pw':'a'zq1credentials are zq2 now", self::MARK.' now'],
            'joined text, then credentials in words' => ["'pw':'zq1'b-credentials are zq2 now", self::MARK.' now'],
            'joined key, then a longer key' => ['token=a;client_secret=db_password: zq1 now', self::MARK.' now'],
            'joined key, then two longer keys' => ['token=a;client_secret = DB_PASSWORD = api_token = zq1 now', self::MARK.' now'],
            'quoted key, bare value, joined key, then a longer key' => ['{"token":5,clientSecret: db_password: zq1}', '{'.self::MARK.'}'],
            'plain key, apostrophe and spaces in a value' => ['password: '."'it's zq1 zq2'", self::MARK],
            'prefixed key, apostrophe and spaces in a value' => ['DB_PASSWORD='."'it's zq1 zq2'; run", self::MARK.' run'],
            'joined key, apostrophe and spaces in a value' => ['token=a;db_password='."'it's zq1 zq2', ok", self::MARK.' ok'],
            'plain key, then text and a quoted word' => ['password='."'zq1' and 'pcs'", self::MARK." and 'pcs'"],
            'the byte used while hiding' => ["password=zq1\x01\x01zq2 now", self::MARK.' now'],

            // One row for each way to loosen a rule that no other row notices.
            'ending _2' => ['password_2=zq1 now', self::MARK.' now'],
            'ending of two digits' => ['password10=zq1 now', self::MARK.' now'],
            'ending with a hyphen' => ['{"secret-key":'.'"zq1"}', '{'.self::MARK.'}'],
            'quoted key, separator on the next line' => ["\"password\"\n: \"zq1 zq2\" now", self::MARK.' now'],
            'double quote inside single quotes' => ["['password' => "."'zq1\"zq2 zq3']", '['.self::MARK.']'],
            'lone backslash in a quoted value' => ['password='.'"C:\\zq1 zq2" now', self::MARK.' now'],
            'value over two lines, CRLF' => ['"private_token": '."\"zq1\r\nzq2\",\r\nnext", self::MARK.",\r\nnext"],
            'value over two lines, then a space and a comma' => ['password='."\"zq1\nzq2\" , next", self::MARK.' , next'],
            'value over two lines, then a semicolon' => ['password='."\"zq1\nzq2\"; next", self::MARK.' next'],
            'value over two lines, then a brace' => ['{"password":'."\"zq1\nzq2\"} next", '{'.self::MARK.'} next'],
            'value over two lines, then a square bracket' => ['["password"=>'."\"zq1\nzq2\"] next", '['.self::MARK.'] next'],
            'value over two lines, then a round bracket' => ['(password='."\"zq1\nzq2\") next", '('.self::MARK.' next'],
            'value over two lines, then the end' => ['"password":'."\"zq1\nzq2\"", self::MARK],
            'later quote, then a space and a comma' => ["'pw': 'it's zq1 zq2' , next", self::MARK.' , next'],
            'later quote, then a square bracket' => ["['pw' => 'it's zq1 zq2'] next", '['.self::MARK.'] next'],
            'later quote, then a line end' => ["'pw': 'it's zq1 zq2'\nnext", self::MARK."\nnext"],
            'joined key, then credentials in words' => ['"token":a;secret= credentials are zq1 now', self::MARK.' now'],
            'joined key, quotes escaped twice' => ['token=a;client_secret='.'\\\\\\"zq1 zq2\\\\\\" now', self::MARK.' now'],
            'joined text, then credential in words' => ["'pw':'a'xcredential is zq1 now", self::MARK.' now'],
            'joined text that starts with a digit' => ["'pw':'a'1zq1 now", self::MARK.' now'],
            'joined quoted key with a space before its value' => ['token=abc,"password": '.'"zq1 zq2" now', self::MARK.' now'],
            'backslash in a bare value' => ['db_password=DOM\\zq1 now', self::MARK.' now'],
            'plain key, colon on the next line' => ["password\n: \"zq1 zq2\" now", self::MARK.' now'],
            'plain key, equals sign on the next line' => ["password\n= \"zq1 zq2\" now", self::MARK.' now'],
        ];
    }

    #[DataProvider('hiddenForms')]
    public function test_redact_hides_the_whole_value(string $text, string $expected): void
    {
        $this->assertSame($expected, (new WikiRedactor)->redact($text));
    }

    #[DataProvider('hiddenForms')]
    public function test_scan_flags_the_text(string $text, string $expected): void
    {
        $this->assertContains('credential', array_column((new WikiRedactor)->scan($text), 'class'));
    }

    /** A caller scans its own redacted output and withholds it on any hit. */
    #[DataProvider('hiddenForms')]
    public function test_redacted_output_is_stable_and_clean(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;
        $once = $redactor->redact($text);

        $this->assertSame($once, $redactor->redact($once));
        $this->assertSame([], $redactor->scan($once));
    }

    public function test_repeated_json_encoding_is_hidden_at_each_depth(): void
    {
        $redactor = new WikiRedactor;
        $text = json_encode(['password' => 'zq1 "zq2" zq3\\', 'host' => 'pc 7']);
        for ($depth = 0; $depth <= 5; $depth++) {
            $once = $redactor->redact($text);
            $this->assertStringNotContainsString('zq', $once, "depth {$depth}");
            $this->assertStringContainsString('pc 7', $once, "depth {$depth}");
            $this->assertSame([], $redactor->scan($once), "depth {$depth}");
            $this->assertSame($once, $redactor->redact($once), "depth {$depth}");
            $text = json_encode(['log' => $text]);
        }
    }

    /**
     * Each pair of key words, first key plain or quoted, with the separators listed below. "is" and "was" are
     * tried only as the second separator, and not behind client_secret.
     */
    public function test_a_value_behind_two_key_words_is_hidden(): void
    {
        $redactor = new WikiRedactor;
        $words = ['password', 'passwd', 'pass', 'pwd', 'pw', 'secret', 'api key', 'access_key', 'auth-token', 'token', 'license key', 'client_secret'];
        foreach ($words as $first) {
            foreach ([$first, '"'.$first.'"', '\\"'.$first.'\\"'] as $key) {
                foreach ([':', '=', ' => ', ' := '] as $one) {
                    foreach ($words as $second) {
                        foreach ([': ', '=', ' => ', ' := ', ...($second === 'client_secret' ? [] : [' is ', ' was '])] as $two) {
                            $text = 'note '.$key.$one.$second.$two.'zq1 end';
                            $this->assertStringNotContainsString('zq1', $redactor->redact($text), $text);
                            $this->assertStringEndsWith(' end', $redactor->redact($text), $text);
                            $this->assertContains('credential', array_column($redactor->scan($text), 'class'), $text);
                        }
                    }
                }
            }
        }
    }

    /** Hidden before this rule was widened, and still hidden. */
    public function test_the_plain_key_rule_keeps_what_it_hid(): void
    {
        $redactor = new WikiRedactor;
        foreach (['password=null', 'password: true', 'password=""', 'token is expired', 'auth_token is zq1', "password:\nzq1", 'client-secret=zq1'] as $text) {
            $this->assertStringContainsString(self::MARK, $redactor->redact($text), $text);
            $this->assertNotSame([], $redactor->scan($text), $text);
        }
    }

    /** @return array<string, array{string}> */
    public static function untouchedForms(): array
    {
        return [
            'empty string' => ['{"password":"","host":"pc"}'],
            'empty string, single quotes' => ["['password' => '', 'host' => 'pc']"],
            'empty string, escaped' => ['{\\"password\\":\\"\\",\\"host\\":\\"pc\\"}'],
            'null' => ['{"password":null,"host":"pc"}'],
            'null with a space, any case' => ["['password' => NULL]"],
            'true' => ['{"password": true}'],
            'false' => ['{"password":false}'],
            'null at the end' => ['"password": null'],
            'null at the end of a sentence' => ['it sent "password": null.'],
            'schema (a list or an object is not read)' => ['{"password":{"type":"string"},"token":["a"]}'],
            'prose' => ['the "password" field is empty'],
            'prose, escaped' => ['the \\"password\\" field is empty'],
            'form markup' => ['<input type="password" name="password" value="">'],
            'another key' => ['{"passenger":"bob","host":"pc"}'],
            'prefixed key, empty' => ['client_secret="" next'],
            'web address, empty value' => ['?client_secret=&b=2'],
            'prefixed key, null' => ['client_secret: null'],
            'prefixed key, false' => ['{"client_secret":false}'],
            'prefixed key, nothing on this line' => ["DB_PASSWORD=\nDB_HOST=pc"],
            'prefixed key named in prose' => ['the client_secret is stored in the vault'],
            'count' => ['token_count=5 and {"tokens_used":7,"max_tokens":9}'],
            'id, date and label' => ['{"token_id":7,"password_changed_at":"monday","token_label":"desk"}'],
            'comparison' => ['if client_secret === other'],
            'class constant' => ['ClientSecret::make'],
            // Ordinary text with a key word inside a longer word.
            'ticket note' => ['Moved the user to passwordless sign-in: works on both laptops, passkey: enrolled.'],
            'ticket note, products' => ['1Password: vault shared with the team. LastPass: retired. KeePass: file archived.'],
            'wiki line' => ['Card tokenization: handled by the payment vendor, nothing is stored on site.'],
            'operator message' => ['The secretary: out until Monday. New keyboard: ordered, bypass: approved.'],
        ];
    }

    #[DataProvider('untouchedForms')]
    public function test_text_with_nothing_to_hide_is_left_alone(string $text): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($text, $redactor->redact($text));
        $this->assertSame([], $redactor->scan($text));
    }

    /** @return array<string, array{string, string}> text without a secret, what it becomes */
    public static function knownOverHiding(): array
    {
        return [
            '#9402 quoted label before a colon' => ['Clicked "Forgot password": nothing happens.', 'Clicked '.self::MARK.' happens.'],
            '#9403 mask as the value' => ['{"password":"***"}', '{'.self::MARK.'}'],
            '#9403 flag as the value' => ['{"has_password":1}', '{'.self::MARK.'}'],
            '#9403 policy flag as the value' => ['ClearTextPassword = 0', self::MARK],
            '#9404 script variable filled from a call' => ['$adminPassword = Read-Host -AsSecureString', '$'.self::MARK.' -AsSecureString'],
            '#9431 cmdlet name before a colon' => ['Set-ADAccountPassword : Access is denied', 'Set-'.self::MARK.' is denied'],
            '#9431 tool name before a colon' => ['chpasswd: cannot open the file', self::MARK.' open the file'],
            '#9431 error name before a colon' => ['ERROR_WRONG_PASSWORD: the value is not correct', self::MARK.' value is not correct'],
            '#9432 previous directory' => ['OLDPWD=/srv/app', self::MARK],
            '#9432 working directory as a quoted key' => ['{"pwd":"/srv/app"}', '{'.self::MARK.'}'],
            '#9432 count of passed tests' => ['{"pass": 12, "fail": 0}', '{'.self::MARK.', "fail": 0}'],
            '#9432 pass that is a ticket' => ['{"boarding_pass":"A12","gate":"B4"}', '{'.self::MARK.',"gate":"B4"}'],
            '#9450 bare value, then a key with no quotes' => ['{"token":5,host:"pc"}', '{'.self::MARK.'"}'],
            '#9451 quote that never closes in a sentence' => ['The token is "invalid, user retried and it worked', 'The '.self::MARK],
            '#9451 quote that closes on a later line' => ["The token is 'stale\nAll the users', laptops were reimaged.", 'The '.self::MARK.' laptops were reimaged.'],
            '#9468 status word as the value' => ['API replied {"token":"expired"}', 'API replied {'.self::MARK.'}'],
            '#9468 message as the value' => ['{"errors":{"password":"Must be at least 12 characters."}}', '{"errors":{'.self::MARK.'}}'],
            '#9405 quoted label with the colon inside' => ['Typed it in the "Password:" box and got "Access denied".', 'Typed it in the "'.self::MARK.' denied".'],
        ];
    }

    /**
     * Known over-hiding: no secret here, yet the rule hides and flags it. This pins what it does today,
     * so that narrowing it is a deliberate change. Each case names its issue.
     */
    #[DataProvider('knownOverHiding')]
    public function test_known_over_hiding_is_unchanged(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($expected, $redactor->redact($text));
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
    }

    /** @return array<string, array{string}> */
    public static function hostileTexts(): array
    {
        $n = 100000;

        return [
            'long value' => ['"password":"'.str_repeat('a ', $n / 2).'"'],
            'long value, never closed' => ['"password":"'.str_repeat('a ', $n / 2)],
            'long value of escaped quotes' => ['"password":"'.str_repeat('\\"', $n / 2)],
            'long bare value' => ['"password":'.str_repeat('a', $n)],
            'long bare value of quotes' => ['password=x'.str_repeat('"', $n)],
            'many keys' => [str_repeat('"password":"', $n / 12)],
            'many key words' => [str_repeat('"password', $n / 9)],
            'many keys on a plain value' => ['password=x'.str_repeat('"password"', $n / 10)],
            'backslashes only' => [str_repeat('\\', $n)],
            'backslashes after the key word' => ['"password'.str_repeat('\\', $n)],
            'backslashes before the value' => ['"password":'.str_repeat('\\', $n).'"a'],
            'backslashes in an escaped value' => ['"password":'.str_repeat('\\', 31).'"'.str_repeat('\\', $n)],
            'long text joined to the quote' => ['"password":""'.str_repeat('a', $n)],
            'many quoted keys with joined text' => [str_repeat('"pw":""a', $n / 8)],
            'spaces after the key' => ['"password"'.str_repeat(' ', $n)],
            'spaces after a prefixed key' => ['client_secret'.str_repeat(' ', $n)],
            'one long word' => [str_repeat('a', $n)],
            'one long word of key words' => [str_repeat('client_secret', $n / 13)],
            'two key words, over and over' => [str_repeat('password: ', $n / 10)],
            'two key words, over and over, then no value' => ['"token":'.str_repeat('a_token= ', $n / 9).'['],
            'prefixed key names, over and over, then null' => [str_repeat('a_token= ', $n / 9).'null'],
            'two key words, over and over, then null' => ['client_secret='.str_repeat('token: ', $n / 7).'null'],
            'many web address fields' => [str_repeat('?a_token=x&', $n / 11)],
            'many web address keys on one value' => [str_repeat('?a_token=x', $n / 10)],
            'many web address keys on one open quote' => [str_repeat('?a_token="', $n / 10)],
            'many joined keys' => ['password=x'.str_repeat(';a_token= ', $n / 10)],
            'many joined keys, no separator' => ['password=x'.str_repeat(';a_token', $n / 8)],
            'many key words joined to a quoted value' => ['"password":"a"x'.str_repeat('pass', $n / 4)],
            'many key names in a row after a joined key' => ['password=x;'.str_repeat('a_token= ', $n / 9).'['],
            'many joined keys, each with a value that is left to the other rules' => ['password=x'.str_repeat(';a_token= token was x', $n / 21)],
            'long text after a quote inside a value' => ['password='."'it's ".str_repeat('a ', $n / 2)],
            'many quotes inside values' => [str_repeat('password='."'it's a, ", $n / 18)],
            'many quotes inside joined values' => ['password=x'.str_repeat(';a_token='."'it's a", $n / 16)],
            'many quotes' => [str_repeat('"a ', $n / 3)],
            'many values never closed' => [str_repeat("password='\npassword=\"\n", $n / 22)],
        ];
    }

    #[DataProvider('hostileTexts')]
    public function test_hostile_text_has_no_engine_error(string $text): void
    {
        $redactor = new WikiRedactor;
        $redactor->redact($text);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
        $violations = $redactor->scan($text);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
        // scan() goes on after an engine error and reports it, so each hit must be a real match.
        foreach (array_column($violations, 'pattern') as $pattern) {
            $this->assertSame(1, preg_match($pattern, $text), $pattern);
        }
    }

    /** @return array<string, array{string, int}> a text with a secret behind or in a run, a place inside that run */
    public static function placesInsideARun(): array
    {
        return [
            'backslashes in front of a quoted key' => [str_repeat('\\', 6).'"password":"zq1"', 2],
            'long word with padding' => [str_repeat('zq1a', 12).'==', 4],
            'letters in front of a key word' => ['aaaa_password=zq1', 2],
        ];
    }

    /**
     * In these texts the secret is found from the start of the run and from no place inside it. A rule that also finds
     * it from inside can start again at each place of a longer run, and its work then grows with the square of the length.
     */
    #[DataProvider('placesInsideARun')]
    public function test_no_rule_finds_the_secret_from_inside_the_run(string $text, int $inside): void
    {
        $class = new \ReflectionClass(WikiRedactor::class);
        $foundFrom = [0 => [], $inside => []];
        foreach (['SECRET_PATTERNS', 'EARLIER_PATTERNS', 'SCRIPT_PATTERNS', 'JOINED_PATTERNS', 'IS_NOW_PATTERNS'] as $set) {
            foreach ($class->getConstant($set) as $key => $pattern) {
                foreach ($foundFrom as $place => $found) {
                    // With "A" the pattern is tried at this one place only.
                    $result = preg_match($pattern.'A', $text, $match, 0, $place);
                    $this->assertNotFalse($result, $set.' '.$key);
                    if ($result === 1) {
                        $foundFrom[$place][] = $set.' '.$key;
                    }
                }
            }
        }

        $this->assertNotSame([], $foundFrom[0]);
        $this->assertSame([], $foundFrom[$inside]);
    }

    /** The value of a field in a web address ends at the next &. The rule must not read the text behind it for that. */
    public function test_a_web_address_field_is_not_read_past_its_end(): void
    {
        // A process of its own: a pattern that this one has compiled stays compiled.
        // One start place and at most 1,000 steps there. A count, not a clock: a busy machine changes nothing.
        $code = '$found = preg_match($argv[1]."A", "?a_token=x&".str_repeat(" b", 2500), $match, 0, 1);'
            .' echo json_encode([ini_get("pcre.jit"), $found, $match[0] ?? null, preg_last_error_msg()]);';
        $pattern = (new \ReflectionClass(WikiRedactor::class))->getConstant('SECRET_PATTERNS')['prefixed key'];
        $process = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1000', '-r', $code, $pattern]);
        $process->mustRun();

        $this->assertSame(['0', 1, 'a_token=x', 'No error'], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_an_engine_error_withholds_the_whole_text(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '5');
        try {
            $redactor = new WikiRedactor;
            $this->assertSame(self::MARK, $redactor->redact('ordinary words {"password":"zq1 zq2"}'));
            // Nothing to hide here: only an engine error can flag it.
            $this->assertContains('credential', array_column($redactor->scan('ordinary words only'), 'class'));
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }
}
