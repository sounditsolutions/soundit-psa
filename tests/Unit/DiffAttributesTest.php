<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A file marked -diff or binary in .gitattributes shows no changed lines in a diff, so a
 * reviewer does not see them. One minified library is marked; nothing else may be.
 */
class DiffAttributesTest extends TestCase
{
    private const ALLOWED = ['public/js/vendor/easymde-2.18.0/easymde.min.js -diff'];

    public function test_only_the_one_minified_library_is_left_out_of_diffs(): void
    {
        $root = dirname(__DIR__, 2);
        $files = ["$root/.gitattributes"];

        // Git also reads a .gitattributes file inside any folder. The two skipped folders hold installed packages.
        $folders = array_diff(glob("$root/{,.}[!.]*", GLOB_BRACE | GLOB_ONLYDIR), ["$root/.git", "$root/vendor", "$root/node_modules"]);
        foreach (Finder::create()->files()->ignoreDotFiles(false)->ignoreUnreadableDirs()->name('.gitattributes')->in($folders) as $file) {
            $files[] = $file->getPathname();
        }

        $marked = [];
        foreach ($files as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
                $words = preg_split('/\s+/', trim($line));
                if (! str_starts_with($words[0], '#') && array_intersect(['-diff', 'binary'], $words) !== []) {
                    $marked[] = $line;
                }
            }
        }

        $this->assertSame(self::ALLOWED, $marked);
    }
}
