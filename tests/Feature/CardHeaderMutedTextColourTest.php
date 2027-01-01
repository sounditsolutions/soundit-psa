<?php

namespace Tests\Feature;

use App\Enums\PersonType;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * .text-muted inside the navy bar of a card header is a quieter white. It keeps Bootstrap's grey
 * when the class attribute of the nearest bar around it contains "bg-". It also keeps it on or in
 * an element that sits inside a bar and either has "bg-" in its class attribute or has one of
 * these classes: dropdown-menu, modal, form-control, form-select, input-group-text.
 *
 * The colour is resolved from the stylesheets by importance, specificity and order. Rules in a
 * media block count as if the block applied. This is not what a browser draws.
 */
class CardHeaderMutedTextColourTest extends TestCase
{
    use RefreshDatabase;

    /** The rule in the Bootstrap version that the layouts load. */
    private const BOOTSTRAP = '.text-muted{--bs-text-opacity:1;color:var(--bs-secondary-color)!important}';

    private const GREY = 'var(--bs-secondary-color)';

    private const QUIET_WHITE = 'rgba(255, 255, 255, 0.75)';

    public function test_the_invoice_number_on_the_portal_order_confirmation_is_readable_in_the_navy_bar(): void
    {
        [$page, $css, $number] = $this->orderConfirmation();
        $rules = $this->rules($css);

        $bar = $number->parentNode;
        $this->assertInstanceOf(DOMElement::class, $bar);
        $this->assertContains('card-header', $this->classes($bar));
        $this->assertContains('text-muted', $this->classes($number));
        $this->assertSame('var(--primary)', $this->resolve($rules, $bar, 'background'));
        $this->assertSame('#fff', $this->resolve($rules, $bar, 'color'));

        $colour = $this->resolve($rules, $number, 'color');
        $this->assertSame(self::QUIET_WHITE, $colour);
        $this->assertSame(1, preg_match('~^rgba\(255, 255, 255, ([\d.]+)\)$~', $colour, $opacity));

        $navy = $this->resolve($rules, $page->document->documentElement, '--primary');
        $this->assertSame('#1a365d', $navy);
        $contrast = $this->whiteContrast((float) $opacity[1], $navy);
        $this->assertGreaterThanOrEqual(4.5, $contrast);
        $this->assertLessThan($this->whiteContrast(1.0, $navy), $contrast);
    }

    public function test_the_order_confirmation_prints_the_invoice_number_with_its_navy_bar(): void
    {
        [, $css, $number] = $this->orderConfirmation();

        $this->assertPrintsItsColours($css, $number, 'exact');
    }

    #[DataProvider('printed')]
    public function test_a_card_bar_prints_with_its_colours_and_the_card_body_does_not(string $html, ?string $expected): void
    {
        $css = (string) file_get_contents(public_path('css/app.css'));

        $this->assertPrintsItsColours($css, $this->only($this->xpath($html), '//*[@id="t"]'), $expected);
    }

    public static function printed(): array
    {
        return [
            'title' => ['<div class="card"><div class="card-header"><h6 id="t">x</h6></div></div>', 'exact'],
            'icon' => ['<div class="card"><div class="card-header"><h6><i id="t" class="bi bi-box"></i></h6></div></div>', 'exact'],
            'red bar with white text' => ['<div class="card"><div id="t" class="card-header bg-danger text-white">x</div></div>', 'exact'],
            'card body' => ['<div class="card"><div class="card-header">x</div><div id="t" class="card-body">x</div></div>', null],
            'outside a card' => ['<main><p id="t">x</p></main>', null],
        ];
    }

    /** Both spellings of the property as they apply on paper: a value is inherited from the nearest element that has one. */
    private function assertPrintsItsColours(string $css, DOMElement $element, ?string $expected): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        // Of the media blocks, only "@media print" counts here.
        $rules = $this->rules((string) preg_replace('~@media(?!\s+print\s*\{)[^{]+\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $css));
        foreach (['print-color-adjust', '-webkit-print-color-adjust'] as $property) {
            $value = null;
            for ($up = $element; $value === null && $up instanceof DOMElement; $up = $up->parentNode) {
                $value = $this->resolve($rules, $up, $property);
            }
            $this->assertSame($expected, $value, $property);
        }
    }

    /** @return array{DOMXPath, string, DOMElement} the page, its stylesheets and the invoice number in the bar */
    private function orderConfirmation(): array
    {
        Bus::fake();
        Setting::setValue('portal_enabled', '1');
        Setting::setValue('portal_shop_enabled', '1');
        $client = Client::create(['name' => 'Example Dental']);
        $person = Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Sam',
            'last_name' => 'Sample',
            'email' => 'sam@example.test',
            'is_active' => true,
            'portal_enabled' => true,
        ]);
        $sku = Sku::create([
            'name' => 'Example Laptop',
            'sku_code' => 'EXAMPLE-1',
            'unit_price' => 100.00,
            'is_active' => true,
            'portal_orderable' => true,
        ]);
        $this->actingAs($person, 'portal')->post(route('portal.shop.store'), [
            'quantities' => [$sku->id => 1],
            'expected_prices' => [$sku->id => '100.00'],
        ]);
        $invoice = Invoice::firstOrFail();

        $html = (string) $this->get(route('portal.shop.confirmation', $invoice))->assertOk()->getContent();
        $page = $this->xpath($html);
        $css = self::BOOTSTRAP;
        foreach ($page->query('//link[@rel="stylesheet"]/@href') as $href) {
            if (preg_match('~/(css/[\w-]+\.css)~', $href->nodeValue, $file) && is_file(public_path($file[1]))) {
                $css .= file_get_contents(public_path($file[1]));
            }
        }

        return [$page, $css, $this->only($page, '//*[normalize-space(text())="Invoice '.$invoice->invoice_number.'"]')];
    }

    #[DataProvider('states')]
    public function test_a_muted_link_button_in_the_navy_bar_is_the_same_quieter_white(array $states): void
    {
        $this->assertSame(self::QUIET_WHITE, $this->targetColour(
            '<div class="card-header d-flex"><button id="t" class="btn btn-link btn-sm p-0 text-muted">Edit</button></div>',
            $states,
        ));
    }

    public static function states(): array
    {
        return ['rest' => [[]], 'hover' => [['hover']], 'focus' => [['focus', 'focus-visible']], 'press' => [['hover', 'active']]];
    }

    public function test_a_navy_bar_inside_a_light_container_is_reached(): void
    {
        $this->assertSame(self::QUIET_WHITE, $this->targetColour(
            '<div class="modal"><div class="bg-white"><div class="card-header"><span id="t" class="text-muted">x</span></div></div></div>',
        ));
    }

    public function test_a_navy_bar_inside_a_white_bar_is_reached(): void
    {
        $this->assertSame(self::QUIET_WHITE, $this->targetColour(
            '<div class="card-header bg-white"><div class="card-header"><span id="t" class="text-muted">x</span></div></div>',
        ));
    }

    public function test_muted_text_deeper_in_the_navy_bar_is_reached(): void
    {
        $this->assertSame(self::QUIET_WHITE, $this->targetColour(
            '<div class="card-header"><div class="d-flex"><small id="t" class="text-muted">x</small></div></div>',
        ));
    }

    #[DataProvider('greyPlaces')]
    public function test_muted_text_in_a_place_the_rule_leaves_out_keeps_its_grey(string $html): void
    {
        $this->assertSame(self::GREY, $this->targetColour($html));
    }

    public static function greyPlaces(): array
    {
        $muted = '<span id="t" class="text-muted">x</span>';

        return [
            'card body' => ['<div class="card"><div class="card-header">x</div><div class="card-body">'.$muted.'</div></div>'],
            'white bar' => ['<div class="card-header bg-white fw-semibold">'.$muted.'</div>'],
            'light green bar' => ['<div class="card-header bg-success bg-opacity-10">'.$muted.'</div>'],
            'dropdown menu in a bar' => ['<div class="card-header"><ul class="dropdown-menu"><li>'.$muted.'</li></ul></div>'],
            'dropdown menu deeper in a bar' => ['<div class="card-header"><div class="dropdown"><ul class="dropdown-menu"><li>'.$muted.'</li></ul></div></div>'],
            'the form-control element deeper in a bar' => ['<div class="card-header"><div class="input-group"><input id="t" class="form-control text-muted"></div></div>'],
            'modal in a bar' => ['<div class="card-header"><div class="modal"><div class="modal-body">'.$muted.'</div></div></div>'],
            'inside a light badge in a bar' => ['<div class="card-header"><span class="badge bg-light">'.$muted.'</span></div>'],
            'the light badge itself' => ['<div class="card-header"><span id="t" class="badge bg-white text-muted">x</span></div>'],
            'an input with the form-control class in a bar' => ['<div class="card-header"><input id="t" class="form-control text-muted"></div>'],
            'a select with the form-select class in a bar' => ['<div class="card-header"><select id="t" class="form-select text-muted"></select></div>'],
            'input group text in a bar' => ['<div class="card-header"><span id="t" class="input-group-text text-muted">x</span></div>'],
            'the dropdown menu itself' => ['<div class="card-header"><ul id="t" class="dropdown-menu text-muted"></ul></div>'],
            'the modal itself' => ['<div class="card-header"><div id="t" class="modal text-muted"></div></div>'],
            'inside an element with the form-control class in a bar' => ['<div class="card-header"><div class="form-control">'.$muted.'</div></div>'],
            'inside an element with the form-select class in a bar' => ['<div class="card-header"><div class="form-select">'.$muted.'</div></div>'],
            'inside input group text in a bar' => ['<div class="card-header"><span class="input-group-text">'.$muted.'</span></div>'],
        ];
    }

    /** @param list<string> $states */
    private function targetColour(string $html, array $states = []): ?string
    {
        $rules = $this->rules(self::BOOTSTRAP.file_get_contents(public_path('css/app.css')));

        return $this->resolve($rules, $this->only($this->xpath($html), '//*[@id="t"]'), 'color', $states);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function only(DOMXPath $page, string $query): DOMElement
    {
        $found = $page->query($query);
        $this->assertCount(1, $found, $query);
        $element = $found->item(0);
        $this->assertInstanceOf(DOMElement::class, $element);

        return $element;
    }

    /** Contrast of white at the given opacity on the given #rrggbb ground. */
    private function whiteContrast(float $opacity, string $ground): float
    {
        $luminance = function (array $rgb): float {
            [$r, $g, $b] = array_map(function (float $channel): float {
                $channel /= 255;

                return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }, $rgb);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        $under = array_map(floatval(...), sscanf($ground, '#%2x%2x%2x'));
        $over = array_map(fn (float $channel): float => 255 * $opacity + $channel * (1 - $opacity), $under);

        return ($luminance($over) + 0.05) / ($luminance($under) + 0.05);
    }

    /** @return list<array{string, array<string, array{string, bool}>}> selector, then value and importance by property */
    private function rules(string $css): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        $css = (string) preg_replace('~@(?:-webkit-)?keyframes[^{]+\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~', '', $css);
        // Without its opening, a media block leaves its rules behind and one stray brace.
        $css = (string) preg_replace('~@media[^{]+\{~', '', $css);
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $blocks, PREG_SET_ORDER);

        $rules = [];
        foreach ($blocks as [, $selectors, $body]) {
            $declarations = [];
            preg_match_all('~([\w-]+)\s*:\s*([^;]+)~', $body, $found, PREG_SET_ORDER);
            foreach ($found as [, $property, $value]) {
                $important = (bool) preg_match('~\s*!\s*important\s*$~', $value);
                if ($important || ! ($declarations[$property][1] ?? false)) {
                    $declarations[$property] = [trim((string) preg_replace('~\s*!\s*important\s*$~', '', $value)), $important];
                }
            }
            foreach ($this->split($selectors) as $selector) {
                $rules[] = [$selector, $declarations];
            }
        }

        return $rules;
    }

    /**
     * @param  list<array{string, array<string, array{string, bool}>}>  $rules
     * @param  list<string>  $states  pseudo-classes the element is in
     */
    private function resolve(array $rules, DOMElement $element, string $property, array $states = []): ?string
    {
        $best = null;
        $value = null;
        foreach ($rules as $order => [$selector, $declarations]) {
            if (! isset($declarations[$property]) || ! $this->selects($selector, $element, $states)) {
                continue;
            }
            $rank = [$declarations[$property][1], $this->specificity($selector), $order];
            if ($best === null || $rank > $best) {
                [$best, $value] = [$rank, $declarations[$property][0]];
            }
        }

        return $value;
    }

    /** @return list<string> the selectors between top-level commas */
    private function split(string $selectors): array
    {
        preg_match_all('~(?:[^,()]|(\((?:[^()]|(?1))*\)))+~', $selectors, $parts);

        return array_values(array_filter(array_map(trim(...), $parts[0])));
    }

    /** @return array{string, string, string} everything before the last compound, its combinator, the last compound */
    private function lastCompound(string $selector): array
    {
        if (! preg_match('~^(?:(.*?)(\s*[>+\~]\s*|\s+))?((?:[^\s>+\~()\[\]]|\[[^\]]*\]|(\((?:[^()]|(?4))*\)))+)$~s', trim($selector), $m)) {
            throw new LogicException("Cannot read the selector {$selector}");
        }

        return [$m[1], trim($m[2]), $m[3]];
    }

    /** @return list<array{string, string}> each simple selector with the text inside its brackets, if any */
    private function simples(string $compound): array
    {
        preg_match_all('~\*|::?[\w-]+(\((?:[^()]|(?1))*\))?|\[[^\]]*\]|[.#]?[\w-]+~', $compound, $m, PREG_SET_ORDER);

        return array_map(fn (array $s): array => [
            isset($s[1]) ? substr($s[0], 0, -strlen($s[1])) : $s[0],
            isset($s[1]) ? substr($s[1], 1, -1) : '',
        ], $m);
    }

    /** @param list<string> $states */
    private function selects(string $selector, DOMElement $element, array $states = []): bool
    {
        [$before, $combinator, $compound] = $this->lastCompound($selector);
        $simples = $this->simples($compound);
        // Plain parts first, so an unreadable pseudo-class only matters where the rest fits.
        usort($simples, fn (array $a, array $b): int => ($a[0][0] === ':') <=> ($b[0][0] === ':'));
        foreach ($simples as [$simple, $inner]) {
            if (! $this->selectsSimple($simple, $inner, $element, $states)) {
                return false;
            }
        }
        if ($before === '') {
            return true;
        }
        if ($combinator === '+' || $combinator === '~') {
            for ($near = $element->previousElementSibling; $near !== null; $near = $near->previousElementSibling) {
                if ($this->selects($before, $near)) {
                    return true;
                }
                if ($combinator === '+') {
                    return false;
                }
            }

            return false;
        }
        for ($up = $element->parentNode; $up instanceof DOMElement; $up = $up->parentNode) {
            if ($this->selects($before, $up)) {
                return true;
            }
            if ($combinator === '>') {
                return false;
            }
        }

        return false;
    }

    /** @param list<string> $states */
    private function selectsSimple(string $simple, string $inner, DOMElement $element, array $states): bool
    {
        if ($simple === '*') {
            return true;
        }
        if ($simple[0] === '.') {
            return in_array(substr($simple, 1), $this->classes($element), true);
        }
        if ($simple[0] === '#') {
            return $element->getAttribute('id') === substr($simple, 1);
        }
        if ($simple[0] === '[') {
            if (! preg_match('~^\[([\w-]+)(?:([*^$]?)=["\']?([^"\'\]]*)["\']?)?\]$~', $simple, $m)) {
                throw new LogicException("Cannot read {$simple}");
            }
            $value = $element->getAttribute($m[1]);

            return $element->hasAttribute($m[1]) && (! isset($m[3]) || match ($m[2]) {
                '*' => str_contains($value, $m[3]),
                '^' => str_starts_with($value, $m[3]),
                '$' => str_ends_with($value, $m[3]),
                default => $value === $m[3],
            });
        }
        if ($simple[0] !== ':') {
            return strtolower($simple) === $element->nodeName;
        }
        if (str_starts_with($simple, '::')) {
            return false;
        }
        $any = fn (): bool => array_filter($this->split($inner), fn (string $s): bool => $this->selects($s, $element, $states)) !== [];

        return match ($simple) {
            ':is', ':where' => $any(),
            ':not' => ! $any(),
            ':root' => $element === $element->ownerDocument?->documentElement,
            ':first-child' => $element->previousElementSibling === null,
            ':last-child' => $element->nextElementSibling === null,
            ':hover', ':focus', ':focus-visible', ':active', ':focus-within', ':disabled', ':checked' => in_array(substr($simple, 1), $states, true),
            ':before', ':after' => false,
            default => throw new LogicException("Cannot read {$simple}"),
        };
    }

    /** @return array{int, int, int} */
    private function specificity(string $selector): array
    {
        [$before, , $compound] = $this->lastCompound($selector);
        $sum = $before === '' ? [0, 0, 0] : $this->specificity($before);
        foreach ($this->simples($compound) as [$simple, $inner]) {
            $add = match (true) {
                $simple === '*', $simple === ':where' => [0, 0, 0],
                $simple === ':is', $simple === ':not' => max(array_map($this->specificity(...), $this->split($inner))),
                $simple[0] === '#' => [1, 0, 0],
                str_starts_with($simple, '::'), ! in_array($simple[0], ['.', '[', ':'], true) => [0, 0, 1],
                default => [0, 1, 0],
            };
            $sum = [$sum[0] + $add[0], $sum[1] + $add[1], $sum[2] + $add[2]];
        }

        return $sum;
    }

    /** @return list<string> */
    private function classes(DOMElement $element): array
    {
        return preg_split('~\s+~', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
