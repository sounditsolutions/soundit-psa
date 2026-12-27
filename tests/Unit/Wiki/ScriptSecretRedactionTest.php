<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Secrets as scripts and configuration files write them. Every value here is synthetic. */
class ScriptSecretRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** @return array<string, array{string, string}> text, expected redaction; # stands for the mark */
    public static function hiddenForms(): array
    {
        return [
            'index' => ["\$cfg['password'] = 'zq1';", '$cfg[#;'],
            'index, double quotes, no blanks, two words' => ['$cfg["password"]="zq1 zq2"; next', '$cfg[#; next'],
            'index, blanks' => ["\$cfg[ 'db_password' ]  =  'zq1 zq2';", '$cfg[ #;'],
            'index, second level' => ["\$cfg['db']['API_KEY'] = 'zq1';", "\$cfg['db'][#;"],
            'index, value on the next line' => ["\$cfg['password'] =\n    'zq1';", '$cfg[#;'],
            'index, only where nothing was set' => ["\$cfg['password'] ??= 'zq1';", '$cfg[#;'],
            'index, added to' => ["\$cfg['password'] .= 'zq1';", '$cfg[#;'],
            'index, only where it is empty' => ["cfg['password'] ||= 'zq1'", 'cfg[#'],
            'index, added to with a plus' => ["cfg['password'] += 'zq1'", 'cfg[#'],
            'index, colon and equals' => ["cfg['password'] := 'zq1'", 'cfg[#'],
            'index, in brackets' => ["\$cfg['password'] = ('zq1 zq2');", '$cfg[#);'],
            'index, joined parts' => ["\$cfg['password'] = 'zq1'.'zq2' . \"zq3 zq4\";", '$cfg[#;'],
            'index, empty first part' => ["\$cfg['password'] = '' . 'zq1';", '$cfg[#;'],
            'index, variable first' => ["\$cfg['password'] = \$a->b . 'zq1';", '$cfg[#;'],
            'index, name between the parts' => ['cfg["password"] = "zq1" + salt + "zq2"', 'cfg[#'],
            'index, empty string between the parts' => ["\$cfg['password'] = 'zq1' . '' . 'zq2';", '$cfg[#;'],
            'index, two names between the parts' => ["\$cfg['password'] = 'zq1' . \$a->b . \$c . 'zq2 zq3';", '$cfg[#;'],
            'index, two empty parts' => ["\$cfg['password'] = '' . '' . 'zq1';", '$cfg[#;'],
            'index, a call behind the string' => ["\$cfg['password'] = 'zq1' . trim(\$b);", '$cfg[# . trim($b);'],
            'index, JSON-encoded' => ['{"log":"$cfg[\\"password\\"] = \\"zq1 zq2\\";"}', '{"log":"$cfg[#;"}'],
            'index, quote inside the value' => ["\$cfg['password'] = 'it's zq1 zq2';", '$cfg[#;'],
            'index, start of the key cut off' => ["word'] = 'x'; ssword password'] = 'zq1';", "word'] = 'x'; ssword #;"],
            'index, two on one line' => ["\$a['password']='zq1';\$a['token']='zq2';", '$a[#;$a[#;'],
            'environment index' => ["os.environ['DB_PASSWORD'] = 'zq1'", 'os.environ[#'],
            'environment index, letter in front of the quote' => ["os.environ['DB_PASSWORD'] = b'zq1 zq2'", 'os.environ[#'],
            'environment index, two letters in front of the quote' => ["os.environ['DB_PASSWORD'] = rb'zq1 zq2'", 'os.environ[#'],
            'environment index, two signs in front of the quote' => ['env["API_KEY"] = $@"zq1 zq2"', 'env[#'],
            'environment index, sign in front of the quote' => ['env["API_KEY"] = @"zq1 zq2"', 'env[#'],
            'index, name with two colons first' => ["\$cfg['password'] = \$a::\$b . 'zq1 zq2';", '$cfg[#;'],
            'index, name with two colons between the parts' => ["\$cfg['password'] = 'zq1' . \$a::\$b . 'zq2 zq3';", '$cfg[#;'],
            'environment index, f in front of the quote' => ["os.environ['DB_PASSWORD'] = f'zq1 zq2'", 'os.environ[#'],
            'environment index, u in front of the quote' => ["os.environ['DB_PASSWORD'] = u'zq1 zq2'", 'os.environ[#'],
            'index, N in front of the quote' => ["cfg['password'] = N'zq1 zq2'", 'cfg[#'],
            'index, parts on two lines, sign first' => ["\$cfg['password'] = 'zq1'\n    . 'zq2 zq3';", '$cfg[#;'],
            'index, parts on two lines, sign last' => ["\$cfg['password'] = 'zq1' .\n    'zq2 zq3';", '$cfg[#;'],
            'index, JSON-encoded, empty first part' => ['{"log":"$cfg[\\"password\\"] = \\"\\" . \\"zq1 zq2\\";"}', '{"log":"$cfg[#;"}'],
            'index, JSON-encoded, empty string between the parts' => ['{"log":"$cfg[\\"password\\"] = \\"zq1\\" . \\"\\" . \\"zq2 zq3\\";"}', '{"log":"$cfg[#;"}'],
            'define' => ["define('DB_PASSWORD', 'zq1 zq2');", 'define(#);'],
            'define, double quotes and blanks' => ['define ( "API_KEY" , "zq1 zq2" );', 'define ( # );'],
            'define, dot, hyphen and blank in the name' => ["define('db.main-app password', 'zq1 zq2');", 'define(#);'],
            'define, 64 characters in front of the key word' => ["define('".str_repeat('A', 63)."_PASSWORD', 'zq1 zq2');", 'define(#);'],
            'define, joined parts, third argument' => ["DEFINE('DB_PASSWORD','' . 'zq1'.'zq2', true);", 'DEFINE(#, true);'],
            'setx' => ['setx DB_PASSWORD "zq1 zq2"', 'setx #'],
            'setx, single quotes, switch behind' => ["SETX.EXE API_KEY 'zq1 zq2' /M", 'SETX.EXE # /M'],
            'setx, no quotes' => ['setx DB_PASSWORD zq1 & next', 'setx # & next'],
            'setx, switch in front' => ['setx /M DB_PASSWORD zq1', 'setx /M #'],
            'setx, switch between' => ['setx DB_PASSWORD /m "zq1 zq2"', 'setx #'],
            'setx, name in quotes' => ['setx "DB_PASSWORD" "zq1 zq2"', 'setx #'],
            'setx, blank in the name' => ['setx "Main Admin Password" "zq1 zq2"', 'setx #'],
            'setx, text joined to the quote' => ['setx DB_PASSWORD "zq1"zq2 /M', 'setx # /M'],
            'setx, letters joined in front' => ["'pw':'a'bsetx pw 'zq1x' zq2x", '# # zq2x'],
            'setx, JSON-encoded' => ['{"cmd":"setx DB_PASSWORD \\"zq1 zq2\\""}', '{"cmd":"setx #"}'],
            'array, empty first part' => ["['password' => '' . 'zq1 zq2', 'host' => 'pc']", "[#, 'host' => 'pc']"],
            'array, two empty parts' => ["'password' => '' . \"\" . 'zq1',", '#,'],
            'array, joined parts' => ["'db_password' => 'zq1' . 'zq2 zq3',", '#,'],
            'array, empty first part, then two' => ["'password' => '' . 'zq1' . 'zq2 zq3',", '#,'],
            'array, three parts' => ["'password' => 'zq1' . 'zq2' . 'zq3 zq4',", '#,'],
            'variable, joined parts, then a longer key joined to the quote' => ['password='."'zq1'.'zq2'xtoken="."'zq3 zq4'.'zq5 zq6' now", '# now'],
            'array, parts joined with a plus' => ['{"password": "" + "zq1 zq2"}', '{#}'],
            'array, parts in brackets' => ["'password' => ('zq1' . 'zq2 zq3'),", '#),'],
            'variable, empty first part' => ["\$password = '' . 'zq1 zq2';", '$#;'],
            'variable, longer name, empty first part' => ["\$dbPassword = '' . 'zq1 zq2';", '$#;'],
            'variable, longer name, variable first' => ["\$dbPassword = \$a . 'zq1 zq2';", '$#;'],
            'secure string' => ['$password = ConvertTo-SecureString "zq1 zq2" -AsPlainText', '$# -AsPlainText'],
            'secure string, letters joined in front' => ["'pw':'a'bConvertTo-SecureString \"zq1x\" -AsPlainText zq2x", '# -AsPlainText zq2x'],
            'secure string, any variable, -Force' => ["\$s = ConvertTo-SecureString 'zq1 zq2' -AsPlainText -Force", '$s = # -AsPlainText -Force'],
            'secure string, -String' => ['ConvertTo-SecureString -String "zq1 zq2" -AsPlainText -Force', '# -AsPlainText -Force'],
            'secure string, switches in front' => ['convertto-securestring -AsPlainText -Force -String:"zq1 zq2" next', '# next'],
            'secure string, joined parts' => ["ConvertTo-SecureString ('zq1' + 'zq2 zq3') -AsPlainText", '#) -AsPlainText'],
            'secure string, no quotes' => ['ConvertTo-SecureString zq1 -AsPlainText -Force', '# -AsPlainText -Force'],
            'secure string, a sentence as the value' => ['ConvertTo-SecureString pw was zq1 -AsPlainText', 'ConvertTo-SecureString # -AsPlainText'],
            'secure string, text joined to a mark' => ['ConvertTo-SecureString [REDACTED:credential]zq1 -AsPlainText', '# -AsPlainText'],
            'secure string, no quotes, -Force first' => ['ConvertTo-SecureString -String zq1 -Force -AsPlainText', '# -Force -AsPlainText'],
            'secure string, no quotes, switches in front' => ['ConvertTo-SecureString -Force -AsPlainText -String zq1 next', '# next'],
        ];
    }

    #[DataProvider('hiddenForms')]
    public function test_the_value_is_hidden_whole_and_flagged(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;
        $redacted = $redactor->redact($text);

        $this->assertSame(str_replace('#', self::MARK, $expected), $redacted);
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
        $this->assertSame($redacted, $redactor->redact($redacted));
        $this->assertSame([], $redactor->scan($redacted));
    }

    /** @return array<string, array{string}> */
    public static function untouchedForms(): array
    {
        return [
            'comparison' => ["if (\$cfg['password'] == '') {"],
            'strict comparison' => ["if (\$cfg['password'] === null) {"],
            'not equal' => ["if (\$cfg['password'] != '') {"],
            'pattern test' => ["if (\$line['password'] =~ /x/) {"],
            'comparison with an empty string' => ["\$cfg['password'] == '';"],
            'index read' => ["\$x = isset(\$cfg['password']) ? \$cfg['password'] : 'none';"],
            'index named in prose' => ["The value of cfg['password'] is read at start."],
            'index, empty string' => ["\$cfg['password'] = '';"],
            'index, letter and empty string' => ["os.environ['DB_PASSWORD'] = b''"],
            'index, null' => ["\$cfg['password'] = null;"],
            'index, number' => ["\$limits['password'] = 12;"],
            'index, variable' => ["\$cfg['password'] = \$input;"],
            'index, empty string and a variable' => ["\$cfg['password'] = '' . \$input;"],
            'index, call' => ["\$cfg['password'] = Hash::make(\$request->password);"],
            'index, another index' => ["\$cfg['password'] = \$_POST['password'];"],
            'index in a sentence with apostrophes' => ["Here cfg['password'] = user's choice, admin's default."],
            'another index' => ["\$cfg['username'] = 'bob';"],
            'list of names' => ["\$names = ['username', 'password', 'email'];"],
            'define, length' => ["define('PASSWORD_MIN_LENGTH', 12);"],
            'define, length in quotes' => ["define('PASSWORD_MIN_LENGTH', '12');"],
            'define, empty string' => ["define('DB_PASSWORD', '');"],
            'define, call' => ["define('DB_PASSWORD', getenv('DB_PASSWORD'));"],
            'define, another name' => ["define('DB_HOST', 'pc');"],
            'setx, another name' => ['setx PATH "x"'],
            'setx, length' => ['setx PASSWORD_MIN_LENGTH 12'],
            'setx, empty string' => ['setx DB_PASSWORD ""'],
            'setx, no value' => ["setx DB_PASSWORD\nnext"],
            'setx, output sent to a file' => ['setx DB_PASSWORD > out.txt'],
            'setx in prose' => ['Use setx to store the password.'],
            'array, empty string and a variable' => ["'password' => '' . \$x,"],
            'secure string, variable' => ['ConvertTo-SecureString $plain -AsPlainText -Force'],
            'secure string, -String, variable' => ['ConvertTo-SecureString -String $plain -AsPlainText -Force'],
            'secure string, variable behind the switches' => ['ConvertTo-SecureString -AsPlainText -Force $plain'],
            'secure string, call' => ['ConvertTo-SecureString (Read-Host) -AsPlainText'],
            'secure string, empty string' => ['ConvertTo-SecureString "" -AsPlainText'],
            'secure string, encrypted text from a file' => ['Get-Content key.txt | ConvertTo-SecureString'],
            'secure string, no switch' => ['Use ConvertTo-SecureString to protect the text.'],
            'secure string, variable from a pipe' => ['$plain | ConvertTo-SecureString -AsPlainText -Force'],
            'secure string, sent on' => ['ConvertTo-SecureString -AsPlainText | Out-Null'],
            'secure string, error text' => ["The term 'ConvertTo-SecureString' is not recognized as the name of a 'cmdlet'."],
            'secure string, error with a colon' => ['ConvertTo-SecureString: "Cannot bind argument"'],
        ];
    }

    #[DataProvider('untouchedForms')]
    public function test_text_with_nothing_to_hide_is_left_alone(string $text): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($text, $redactor->redact($text));
        $this->assertSame([], $redactor->scan($text));
    }

    /** @return array<string, array{string, string}> text in which more than a secret is hidden, what it becomes */
    public static function knownOverHiding(): array
    {
        return [
            'index, message' => ["\$errors['password'] = 'The password is too short.';", '$errors[#;'],
            'index, validation rule' => ["\$rules['password'] = 'required|min:12';", '$rules[#;'],
            'index, label' => ["\$labels['token'] = 'Token';", '$labels[#;'],
            'define, placeholder' => ["define('DB_PASSWORD', 'password_here');", 'define(#);'],
            'setx, sentence' => ['A setx password changes only new windows.', 'A setx # only new windows.'],
            'setx, another variable' => ['setx API_KEY %OTHER% /M', 'setx # /M'],
            'secure string, sentence' => ['ConvertTo-SecureString needs -AsPlainText here.', '# -AsPlainText here.'],
            'secure string, variable in quotes' => ['ConvertTo-SecureString "$plain" -AsPlainText', '# -AsPlainText'],
            'two quoted sentences' => ['Password:'.' "zq1". "Ask Bob" is on the note.', '# is on the note.'],
        ];
    }

    /** Known over-hiding: the rule hides words that are no secret, and flags the text. */
    #[DataProvider('knownOverHiding')]
    public function test_known_over_hiding(string $text, string $expected): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame(str_replace('#', self::MARK, $expected), $redactor->redact($text));
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
    }

    /** @return array<string, array{string}> */
    public static function hostileTexts(): array
    {
        $n = 100000;

        return [
            'many indexes' => [str_repeat("['password'] = 'x';", $n / 19)],
            'many empty parts' => ["['password'] = ".str_repeat("'' . ", $n / 5)],
            'many joined parts' => ["'password' => ".str_repeat("'a' . ", $n / 6)],
            'many variables' => ['$password ='." 'a' . ".str_repeat('$a->b . ', $n / 8)],
            'one long word before an equals sign' => [str_repeat('a', $n)." = 'x' . 'y'"],
            'one long word of cut-off keys' => [str_repeat('_passwor', $n / 8)." = 'x' . 'y'"],
            'one long word of key words' => [str_repeat('secret_tok', $n / 10)." = 'x' . 'y'"],
            'many defines' => [str_repeat("define('A_TOKEN', '", $n / 19)],
            'many setx' => [str_repeat('setx /m A_TOKEN ', $n / 16)],
            'many setx switches' => ['setx '.str_repeat('/m ', $n / 3)],
            'many switches' => ['ConvertTo-SecureString '.str_repeat('-a ', $n / 3)],
            'many switches behind a value' => ['ConvertTo-SecureString x '.str_repeat('-a ', $n / 3)],
            'many secure strings' => [str_repeat('ConvertTo-SecureString x -a ', $n / 28)],
        ];
    }

    #[DataProvider('hostileTexts')]
    public function test_hostile_text_is_fast_and_has_no_engine_error(string $text): void
    {
        $redactor = new WikiRedactor;
        $start = microtime(true);
        $redactor->redact($text);
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
        $violations = $redactor->scan($text);
        $this->assertLessThan(0.3, microtime(true) - $start);
        // scan() goes on after an engine error and reports it, so each hit must be a real match.
        foreach (array_column($violations, 'pattern') as $pattern) {
            $this->assertSame(1, preg_match($pattern, $text), $pattern);
        }
    }
}
