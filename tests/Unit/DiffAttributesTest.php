<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A file whose diff attribute is unset (-diff, or the binary macro) shows no changed lines in a
 * diff, so a reviewer does not see them. Git itself is asked for the attribute of every file in
 * its index. One minified library is unset; no other file may be.
 */
class DiffAttributesTest extends TestCase
{
    private const ALLOWED = ['public/js/vendor/easymde-2.18.0/easymde.min.js'];

    public function test_only_the_one_minified_library_has_its_diff_attribute_unset(): void
    {
        $root = dirname(__DIR__, 2);
        $files = (new Process(['git', 'ls-files', '-z'], $root))->mustRun()->getOutput();
        $fields = explode("\0", (new Process(['git', 'check-attr', '--stdin', '-z', 'diff'], $root, null, $files))->mustRun()->getOutput());
        array_pop($fields);

        // Per file: its path, the attribute's name, its value.
        $values = array_column(array_chunk($fields, 3), 2, 0);

        $this->assertSame(array_unique(explode("\0", rtrim($files, "\0"))), array_keys($values), 'Git must answer for every file.');
        $this->assertSame(self::ALLOWED, array_keys($values, 'unset', true));
    }
}
