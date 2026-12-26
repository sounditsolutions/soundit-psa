<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * h1-h6 are navy and so is the bar of a card header, so a heading in the bar must take
 * the bar's colour instead of its own.
 */
class CardHeaderHeadingColourTest extends TestCase
{
    public function test_every_heading_level_in_a_card_header_takes_the_bars_white(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 2).'/public/css/app.css'));

        $this->assertSame('#fff', $this->colour($css, '.card-header'));
        $this->assertSame('var(--primary)', $this->colour($css, 'h1, h2, h3, h4, h5, h6'));
        $this->assertSame('inherit', $this->colour($css, '.card-header :is(h1, h2, h3, h4, h5, h6)'));
    }

    private function colour(string $css, string $selector): string
    {
        $found = preg_match_all('~(?:^|\})\s*'.preg_quote($selector, '~').'\s*\{([^}]*)\}~', $css, $rules);
        $this->assertSame(1, $found, "One rule for {$selector}");
        $this->assertSame(1, preg_match('~(?:^|;)\s*color:\s*([^;]+);~', $rules[1][0], $colour), "A colour in {$selector}");

        return trim($colour[1]);
    }
}
