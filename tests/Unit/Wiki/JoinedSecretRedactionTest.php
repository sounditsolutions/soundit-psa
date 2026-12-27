<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Secrets joined to other text without a space, or behind a second key name. Every value here is synthetic. */
class JoinedSecretRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** @return array<string, array{string, string}> text, today's redaction; # stands for the mark */
    public static function partlyHiddenForms(): array
    {
        return [
            'J1, sentence joined to a key' => ['token=a;client_secret=pin is now zq1', '# is now zq1'],
            'J1, was' => ['token=a;secret=token was zq1', '# was zq1'],
            'J2, quoted pair joined behind a value' => ['token=a,"wifi/password":"zq1 zq2"', '# zq2"'],
            'J2, start of the key cut off' => ['token=a,secret":"zq1 zq2"', '# zq2"'],
            'J3, key word glued to a closing quote' => ["'pw':'a'btoken is zq1", '# is zq1'],
            'J4, plain key before a sentence' => ['secret: pin is now 4821', '# is now 4821'],
            'J4, equals sign' => ['password = pin is now 4821', '# is now 4821'],
            'J4, to' => ['token: password to Hunter2x', '# to Hunter2x'],
            'J5, hyphen behind a closing quote' => ["'password' => 'a'-zq1", '#-zq1'],
            'J5, bracket behind a closing quote' => ["'password' => 'a'(zq1)", '#(zq1)'],
        ];
    }

    /** What the redactor does today: part of the value stays readable, and scan() flags the text. */
    #[DataProvider('partlyHiddenForms')]
    public function test_part_of_the_value_stays_readable_today(string $text, string $today): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame(str_replace('#', self::MARK, $today), $redactor->redact($text));
        $this->assertContains('credential', array_column($redactor->scan($text), 'class'));
    }
}
