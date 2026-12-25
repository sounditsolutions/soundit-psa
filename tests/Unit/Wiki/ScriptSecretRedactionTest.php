<?php

namespace Tests\Unit\Wiki;

use App\Services\Wiki\Mining\WikiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Secrets as scripts and configuration files write them. Every value here is synthetic. */
class ScriptSecretRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** @return array<string, array{string, string, bool}> text, redaction today, flagged as a credential today */
    public static function formsToday(): array
    {
        return [
            'array index' => ["\$cfg['password'] = 'zq1';", "\$cfg['password'] = 'zq1';", false],
            'define' => ["define('DB_PASSWORD', 'zq1');", "define('DB_PASSWORD', 'zq1');", false],
            'environment index' => ["os.environ['DB_PASSWORD'] = 'zq1'", "os.environ['DB_PASSWORD'] = 'zq1'", false],
            'setx' => ['setx DB_PASSWORD "zq1"', 'setx DB_PASSWORD "zq1"', false],
            'empty first part' => ["'password' => '' . 'zq1'", "'password' => '' . 'zq1'", false],
            'secure string' => ['$password = ConvertTo-SecureString "zq1" -AsPlainText', '$'.self::MARK.' "zq1" -AsPlainText', true],
        ];
    }

    #[DataProvider('formsToday')]
    public function test_what_happens_today(string $text, string $expected, bool $flagged): void
    {
        $redactor = new WikiRedactor;

        $this->assertSame($expected, $redactor->redact($text));
        $this->assertSame($flagged, in_array('credential', array_column($redactor->scan($text), 'class'), true));
    }
}
