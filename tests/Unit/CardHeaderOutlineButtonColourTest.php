<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * .btn-outline-primary is navy and so is the bar of a card header, so the text and border
 * of that button are white in the bar. Its icon has the bar's gold at rest. In a bar whose
 * class attribute contains "bg-" the button stays navy.
 *
 * This reads the declarations in app.css, not what a browser draws. A rule that reaches the
 * button without naming both .card-header and .btn-outline-primary is not checked.
 */
class CardHeaderOutlineButtonColourTest extends TestCase
{
    private const BUTTON = '.card-header:not([class*="bg-"]) .btn-outline-primary';

    private const WHITE_FILL_NAVY_TEXT = ['background-color: #fff', 'border-color: #fff', 'color: var(--primary)'];

    /** Every rule in app.css that names both classes, with all its declarations. */
    private const RULES = [
        [self::BUTTON, ['--bs-btn-focus-shadow-rgb: 254, 209, 54', 'color: #fff', 'border-color: #fff']],
        [self::BUTTON.':hover', self::WHITE_FILL_NAVY_TEXT],
        [self::BUTTON.':focus', self::WHITE_FILL_NAVY_TEXT],
        [self::BUTTON.':active', self::WHITE_FILL_NAVY_TEXT],
        [self::BUTTON.':is(:hover, :focus, :active) i', ['color: inherit']],
    ];

    public function test_the_rules_that_name_the_bar_and_this_button_are_exactly_these(): void
    {
        $this->assertSame(self::RULES, $this->rulesForTheButtonInABar($this->appCss()));
    }

    public function test_the_bar_and_the_button_outside_it_are_navy_and_an_icon_in_the_bar_is_gold(): void
    {
        $rules = $this->rules($this->appCss());

        $this->assertContains('background: var(--primary)', $this->declarations($rules, '.card-header'));
        $this->assertContains('color: var(--primary)', $this->declarations($rules, '.btn-outline-primary'));
        $this->assertContains('border-color: var(--primary)', $this->declarations($rules, '.btn-outline-primary'));
        $this->assertContains('color: var(--accent)', $this->declarations($rules, '.card-header i'));
    }

    /** @param list<array{string, list<string>}> $added */
    #[DataProvider('addedRules')]
    public function test_a_rule_added_for_this_button_in_a_bar_is_read_with_its_at_rules(string $css, array $added): void
    {
        $this->assertSame([...self::RULES, ...$added], $this->rulesForTheButtonInABar($this->appCss().$css));
    }

    public static function addedRules(): array
    {
        $navy = self::BUTTON.' { color: var(--primary); }';

        return [
            'another property' => [
                self::BUTTON.':hover { background-image: none; }',
                [[self::BUTTON.':hover', ['background-image: none']]],
            ],
            'in a media block' => [
                "@media (max-width: 767.98px) { .x { color: red; } {$navy} }",
                [['@media (max-width: 767.98px) { '.self::BUTTON, ['color: var(--primary)']]],
            ],
            'beside a media block in another at-rule' => [
                "@supports (color: red) { {$navy} @media print { .x { color: red; } } }",
                [['@supports (color: red) { '.self::BUTTON, ['color: var(--primary)']]],
            ],
            'an !important that a later line repeats without it' => [
                self::BUTTON.' { color: var(--primary) !important; color: #fff; }',
                [[self::BUTTON, ['color: var(--primary) !important', 'color: #fff']]],
            ],
            'without the bg- exclusion' => [
                '.x, .card-header .btn-outline-primary { color: #fff }',
                [['.card-header .btn-outline-primary', ['color: #fff']]],
            ],
            'nested in the rule for the bar' => [
                '.card-header { color: #fff; .btn-outline-primary { color: #fff; } }',
                [['.card-header { .btn-outline-primary', ['color: #fff']]],
            ],
        ];
    }

    private function appCss(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/public/css/app.css');
    }

    /** @return list<array{string, list<string>}> */
    private function rulesForTheButtonInABar(string $css): array
    {
        return array_values(array_filter(
            $this->rules($css),
            fn (array $rule): bool => str_contains($rule[0], '.card-header') && str_contains($rule[0], '.btn-outline-primary'),
        ));
    }

    /**
     * @param  list<array{string, list<string>}>  $rules
     * @return list<string> from every rule with exactly this selector and no block around it
     */
    private function declarations(array $rules, string $selector): array
    {
        return array_merge(...array_column(array_filter($rules, fn (array $rule): bool => $rule[0] === $selector), 1));
    }

    /**
     * One entry per single selector, in the order the blocks close. A rule inside another block has the
     * openings of the blocks around it before its selector, each followed by " { ".
     *
     * @return list<array{string, list<string>}>
     */
    private function rules(string $css): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('~((?:"[^"]*"|\'[^\']*\'|[^{};"\'])*)([{};])~', $css, $parts, PREG_SET_ORDER);

        $rules = [];
        $open = [];
        foreach ($parts as [, $text, $end]) {
            $text = trim((string) preg_replace('~\s+~', ' ', $text));
            if ($end === '{') {
                $open[] = ['opening' => $text, 'declarations' => []];

                continue;
            }
            if ($text !== '' && $open !== []) {
                $open[array_key_last($open)]['declarations'][] = (string) preg_replace('~\s*:\s*~', ': ', $text, 1);
            }
            if ($end === '}') {
                $this->assertNotEmpty($open, 'app.css closes a block that is not open.');
                $block = array_pop($open);
                $around = implode('', array_map(fn (array $outer): string => $outer['opening'].' { ', $open));
                // Split on the commas between selectors, not those inside :is(...).
                foreach (preg_split('~,(?![^(]*\))~', $block['opening']) ?: [] as $selector) {
                    if ($block['declarations'] !== []) {
                        $rules[] = [$around.trim($selector), $block['declarations']];
                    }
                }
            }
        }
        $this->assertSame([], $open, 'app.css leaves a block open.');

        return $rules;
    }
}
