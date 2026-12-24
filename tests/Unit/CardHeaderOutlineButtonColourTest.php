<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * An outline button is navy and so is the bar of a card header, so a button in the bar
 * is white. A bar with a bg-* class of its own keeps the navy button.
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

    public function test_focus_fills_the_button_white_with_navy_text_and_a_gold_ring(): void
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

    public function test_a_bar_with_its_own_background_keeps_the_navy_button(): void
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

    /** @return array<string, array<string, string>> declarations by single selector, a later rule winning */
    private function rules(): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 2).'/public/css/app.css'));
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $blocks, PREG_SET_ORDER);

        $rules = [];
        foreach ($blocks as [, $selectors, $body]) {
            preg_match_all('~([\w-]+)\s*:\s*([^;]+);~', $body, $declarations, PREG_SET_ORDER);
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
