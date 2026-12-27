<?php

namespace Tests\Unit\Support;

use App\Support\CheckOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class CheckOutputTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_it_keeps_only_the_text_before_the_first_label(string $text, string $kept): void
    {
        $this->assertTrue(CheckOutput::isIn($text));
        $this->assertSame($kept, CheckOutput::cut($text));
    }

    public static function texts(): array
    {
        return [
            'plain' => ["Host: a\n\nCheck Output:\nsecret", 'Host: a'],
            'windows line ends' => ["Host: a\r\n\r\nCheck Output:\r\nsecret", 'Host: a'],
            'open fence is closed' => ["```\nHost: a\nCheck Output:\nsecret\n```", "```\nHost: a\n```"],
            'long fence is closed with its own mark' => ["````\n```\nHost: a\nCheck Output:\nsecret\n````", "````\n```\nHost: a\n````"],
            'tilde fence' => ["~~~\nHost: a\nCheck Output:\nsecret\n~~~", "~~~\nHost: a\n~~~"],
            'closed fence is left alone' => ["```\nHost: a\n```\nCheck Output:\nsecret", "```\nHost: a\n```"],
            'empty fence is removed' => ["Host: a\n```\nCheck Output:\nsecret\n```", 'Host: a'],
            'inline code is not a fence' => ["```a```\nHost: a\nCheck Output:\nsecret", "```a```\nHost: a"],
            'label in bold' => ["Host: a\n**Check Output:** secret", 'Host: a'],
            'label with bold words' => ["Host: a\n- **Check Output**: secret", 'Host: a'],
            'only the first word in bold' => ["Host: a\n**Check** Output: secret", 'Host: a'],
            'a tab in each gap' => ["Host: a\nCheck\tOutput\t: secret", 'Host: a'],
            'a line break in each gap' => ["Host: a\nCheck\nOutput\n: secret", 'Host: a'],
            'a tag before the colon' => ["<p>Host: a</p>\n<p><strong>Check Output</strong>: secret</p>", '<p>Host: a</p>'],
            'an encoded space before the colon' => ["<p>Host: a</p>\n<p>Check Output&nbsp;: secret</p>", '<p>Host: a</p>'],
            'no gap between the words' => ["Host: a\nCheckOutput: secret", 'Host: a'],
            'a tag with an attribute between the words' => ["Host: a\nCheck<span class=\"b\"> </span>Output: secret", 'Host: a'],
            'a tag with an attribute before the colon' => ["Host: a\nCheck Output<span class=\"b\"></span>: secret", 'Host: a'],
            'label straight after a sign' => ['Host: a (Check Output: secret', 'Host: a ('],
            'only a non-Latin word before the label' => ["Host: a\nПроверка Check Output: secret", 'Host: a'],
            'a long text' => [str_repeat("Host: a\n", 7500)."Check Output:\nsecret", rtrim(str_repeat("Host: a\n", 7500))],
            'a broken character' => ["Host: \xC3\x28\nCheck Output:\nsecret", "Host: \xC3\x28"],
            'label in markup' => ["<p>Host: a</p>\n<p><strong>Check</strong>&nbsp;Output :</p>secret", '<p>Host: a</p>'],
            'label with a no-break space' => ["Host: a\nCheck\u{A0}Output\u{A0}: secret", 'Host: a'],
            'label in underscores' => ["Host: a\n__Check__ Output__: secret", 'Host: a'],
            'a fence line with words does not close the fence' => ["```\nHost: a\n``` text\nCheck Output:\nsecret\n```", "```\nHost: a\n``` text\n```"],
            'an indented mark is not a fence' => ["Host: a\n    ```\nMore\nCheck Output:\nsecret", "Host: a\n    ```\nMore"],
            'label in capitals' => ["Host: a\nCHECK OUTPUT: secret", 'Host: a'],
            'label after other words' => ['Host: a, check output: secret', 'Host: a,'],
            'label first' => ["Check Output:\nsecret", ''],
            'second label' => ["Host: a\nCheck Output:\nx\nCheck Output:\nsecret", 'Host: a'],
        ];
    }

    #[DataProvider('unlabelled')]
    public function test_text_without_the_label_is_unchanged(string $text): void
    {
        $this->assertFalse(CheckOutput::isIn($text));
        $this->assertSame($text, CheckOutput::cut($text));
    }

    public static function unlabelled(): array
    {
        return [
            'empty' => [''],
            'no colon' => ["Please check output of the printer \n"],
            'other words' => ["Check: Backup login\nOutput: none\n```"],
        ];
    }

    /** Its own process: PHP keeps a compiled pattern, and then the limits set here do nothing. */
    #[RunInSeparateProcess]
    public function test_text_the_pattern_cannot_read_is_withheld_whole(): void
    {
        $text = "Host: a\n".str_repeat('check output ', 50).": secret\nmore of it";
        $old = [ini_set('pcre.jit', '0'), ini_set('pcre.backtrack_limit', '1')];
        try {
            $isIn = CheckOutput::isIn($text);
            $cut = CheckOutput::cut($text);
        } finally {
            ini_set('pcre.jit', $old[0]);
            ini_set('pcre.backtrack_limit', $old[1]);
        }
        $this->assertTrue($isIn);
        $this->assertSame('', $cut);
    }

    public function test_no_text_holds_no_output(): void
    {
        $this->assertFalse(CheckOutput::isIn(null));
    }
}
