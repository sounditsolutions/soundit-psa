<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * .btn-outline-primary is navy and so is the bar of a card header, so the text and border
 * of that button are white in the bar. Its icon has the bar's gold at rest. In a bar whose
 * class attribute contains "bg-" the button stays navy.
 *
 * This reads the declarations in app.css, not what a browser draws. A rule that reaches the
 * button without both .card-header and .btn-outline-primary written in its selector, letter
 * for letter, is not checked: .card-header .btn, [class~="card-header"] or a CSS escape.
 * For the bar, the button outside it and the icon, only rules with exactly that selector are
 * compared. A brace or semicolon inside the brackets of a selector is not followed.
 */
class CardHeaderOutlineButtonColourTest extends TestCase
{
    private const BUTTON = '.card-header:not([class*="bg-"]) .btn-outline-primary';

    private const WHITE_FILL_NAVY_TEXT = ['background-color: #fff', 'border-color: #fff', 'color: var(--primary)'];

    private const STRING = '"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*+\'';

    /** Every rule in app.css with both class names written in its selector, with all its declarations. */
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

    public function test_the_rules_for_the_bar_the_button_and_an_icon_in_the_bar_set_navy_navy_and_gold(): void
    {
        $rules = $this->rules($this->appCss());

        $this->assertSame(['background: var(--primary)'], array_values((array) preg_grep('~^background~i', $this->declarations($rules, '.card-header'))));
        $this->assertSame(['color: var(--primary)', 'border-color: var(--primary)'], $this->declarations($rules, '.btn-outline-primary'));
        $this->assertSame(['color: var(--accent)'], $this->declarations($rules, '.card-header i'));
    }

    public function test_a_later_rule_for_the_bar_inside_a_block_is_read_too(): void
    {
        $rules = $this->rules($this->appCss().'@media screen { .card-header { background: #fff; } }');

        $this->assertSame(['background: var(--primary)', 'background: #fff'], array_values((array) preg_grep('~^background~i', $this->declarations($rules, '.card-header'))));
    }

    /** @param list<array{string, list<string>}> $added */
    #[DataProvider('addedRules')]
    public function test_a_rule_added_for_this_button_in_a_bar_is_read_with_any_blocks_around_it(string $css, array $added): void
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
            'two blocks deep' => [
                '.card-header { @media print { .btn-outline-primary { color: #fff; } } }',
                [['.card-header { @media print { .btn-outline-primary', ['color: #fff']]],
            ],
            'a declaration after a block inside the rule' => [
                self::BUTTON.' { .x { color: red; } opacity: 0.1; }',
                [[self::BUTTON.' { .x', ['color: red']], [self::BUTTON, ['opacity: 0.1']]],
            ],
            'no declarations' => [self::BUTTON.' { }', []],
            'a comma before a bracket inside brackets' => [
                '.x, .card-header:is(.a, :not(.b)) .btn-outline-primary { color: #fff; }',
                [['.card-header:is(.a, :not(.b)) .btn-outline-primary', ['color: #fff']]],
            ],
            'a comma in a string in the selector' => [
                '.card-header[title="a,b"] .btn-outline-primary { color: #fff; }',
                [['.card-header[title="a,b"] .btn-outline-primary', ['color: #fff']]],
            ],
            'braces and a semicolon in a string' => [
                '.card-header .btn-outline-primary { content: "};{"; color: #fff; }',
                [['.card-header .btn-outline-primary', ['content: "};{"', 'color: #fff']]],
            ],
            'between two strings that look like a comment' => [
                ".x { content: '/*'; } {$navy} .x { content: '*/'; }",
                [[self::BUTTON, ['color: var(--primary)']]],
            ],
            'between two strings that hold an escaped quote' => [
                '.x { content: "\\""; } '.$navy.' .x { content: "\\""; }',
                [[self::BUTTON, ['color: var(--primary)']]],
            ],
            'between two selectors that hold an escaped quote' => [
                '.x\\" { color: red; } '.$navy.' .y\\" { color: red; }',
                [[self::BUTTON, ['color: var(--primary)']]],
            ],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_text_the_reader_cannot_follow_fails_the_test(string $css, string $message): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage($message);

        $this->rules($this->appCss().$css);
    }

    public static function unreadable(): array
    {
        return [
            'a quote that is not closed' => ['.card-header\' .btn-outline-primary { color: red; }', 'The reader skipped a part of the stylesheet.'],
            'two quotes on different lines' => [".x { content: \"a\n} .card-header .btn-outline-primary { color: red; } .y { content: \"b\n}", 'The reader skipped a part of the stylesheet.'],
            'a comment mark in a url without quotes' => ['.x { background: url(a/*); } .card-header .btn-outline-primary { color: red; } .y { background: url(*/b); }', 'app.css has a url() the reader cannot follow.'],
            'a quote in a url without quotes' => [".x { background: url(a'); } .card-header .btn-outline-primary { color: red; } .y { background: url(b'); }", 'app.css has a url() the reader cannot follow.'],
            'a block closed twice' => ['.x { color: red; } }', 'app.css closes a block that is not open.'],
            'a block left open' => ['.x { color: red;', 'app.css leaves a block open.'],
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
     * @return list<string> from every rule with exactly this selector, in a block or not
     */
    private function declarations(array $rules, string $selector): array
    {
        return array_merge(...array_column(array_filter($rules, fn (array $rule): bool => str_ends_with(' { '.$rule[0], ' { '.$selector)), 1));
    }

    /**
     * One entry per single selector, in the order the blocks close. A block with no declarations of its
     * own gives no entry. A rule inside another block has the openings of the blocks around it before its
     * selector, each followed by " { ".
     *
     * @return list<array{string, list<string>}>
     */
    private function rules(string $css): array
    {
        $this->assertDoesNotMatchRegularExpression('~url\(\s*+(?!["\'])[^)]*(?:/\*|\*/|["\'])~i', $css, 'app.css has a url() the reader cannot follow.');
        $css = (string) preg_replace('~(\\\\.|'.self::STRING.')|/\*.*?\*/~s', '$1', $css);
        preg_match_all('~((?:\\\\.|'.self::STRING.'|[^{};"\'\\\\])*+)([{};])~s', $css, $parts, PREG_SET_ORDER);
        $this->assertSame(trim($css), trim(implode('', array_column($parts, 0))), 'The reader skipped a part of the stylesheet.');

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
                // Split on the commas between selectors, not those inside brackets or a string.
                $selectors = preg_split('~(\((?:\\\\.|'.self::STRING.'|[^()"\'\\\\]|(?1))*+\)|\\\\.|'.self::STRING.')(*SKIP)(*FAIL)|,~s', $block['opening']);
                $this->assertNotFalse($selectors, 'The reader could not split a selector.');
                foreach ($selectors as $selector) {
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
