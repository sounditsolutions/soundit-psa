<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * .btn-outline-primary is navy and so is the bar of a card header, so that button is
 * white in the bar. In a bar with a bg-* class it stays navy.
 *
 * This reads the declarations in app.css, not what a browser draws.
 */
class CardHeaderOutlineButtonColourTest extends TestCase
{
    private const BUTTON = '.card-header:not([class*="bg-"]) .btn-outline-primary';

    public function test_at_rest_the_text_and_border_are_white_on_the_navy_bar(): void
    {
        $this->assertSame('var(--primary)', $this->value('.card-header', 'background'));
        $this->assertSame('#fff', $this->value(self::BUTTON, 'color'));
        $this->assertSame('#fff', $this->value(self::BUTTON, 'border-color'));
        $this->assertNull($this->value(self::BUTTON, 'background-color'));
    }

    public function test_hover_fills_the_button_white_with_navy_text(): void
    {
        $this->assertFilled(':hover');
    }

    public function test_focus_fills_the_button_white_with_navy_text_and_the_ring_colour_is_gold(): void
    {
        $this->assertFilled(':focus');
        $this->assertSame('254, 209, 54', $this->value(self::BUTTON, '--bs-btn-focus-shadow-rgb'));
    }

    public function test_press_fills_the_button_white_with_navy_text(): void
    {
        $this->assertFilled(':active');
    }

    public function test_an_icon_takes_the_text_colour_on_the_white_fill(): void
    {
        $this->assertSame('inherit', $this->value(self::BUTTON.':is(:hover, :focus, :active) i', 'color'));
    }

    public function test_every_rule_for_this_button_in_a_bar_leaves_out_bars_with_a_bg_class(): void
    {
        $this->assertSame('var(--primary)', $this->value('.btn-outline-primary', 'color'));
        $this->assertSame('var(--primary)', $this->value('.btn-outline-primary', 'border-color'));

        $inBar = array_filter(
            array_keys($this->rules()),
            fn (string $selector): bool => str_contains($selector, '.card-header') && str_contains($selector, '.btn-outline-primary'),
        );
        $this->assertNotEmpty($inBar);
        foreach ($inBar as $selector) {
            $this->assertStringStartsWith(self::BUTTON, $selector);
        }
    }

    public function test_no_shorthand_or_important_overrides_the_colours_checked_here(): void
    {
        foreach ($this->rules() as $selector => $declarations) {
            if (! str_starts_with($selector, self::BUTTON)) {
                continue;
            }
            $this->assertArrayNotHasKey('background', $declarations, $selector);
            $this->assertArrayNotHasKey('border', $declarations, $selector);
            $this->assertStringNotContainsString('!important', implode(' ', $declarations), $selector);
        }
    }

    private function assertFilled(string $state): void
    {
        $this->assertSame('#fff', $this->value(self::BUTTON.$state, 'background-color'));
        $this->assertSame('#fff', $this->value(self::BUTTON.$state, 'border-color'));
        $this->assertSame('var(--primary)', $this->value(self::BUTTON.$state, 'color'));
    }

    private function value(string $selector, string $property): ?string
    {
        return $this->rules()[$selector][$property] ?? null;
    }

    /** @return array<string, array<string, string>> declarations by single selector, a later rule winning; rules inside an at-rule block are left out */
    private function rules(): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 2).'/public/css/app.css'));
        $css = (string) preg_replace('~@[^{};]+\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $css);
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $blocks, PREG_SET_ORDER);

        $rules = [];
        foreach ($blocks as [, $selectors, $body]) {
            preg_match_all('~([\w-]+)\s*:\s*([^;]+)(?:;|$)~', $body, $declarations, PREG_SET_ORDER);
            // Split on the commas between selectors, not those inside :is(...).
            foreach (preg_split('~,(?![^(]*\))~', $selectors) ?: [] as $selector) {
                foreach ($declarations as [, $property, $value]) {
                    $rules[trim($selector)][$property] = trim($value);
                }
            }
        }

        return $rules;
    }
}
