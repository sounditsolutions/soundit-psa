<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PersonType;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\User;
use App\Services\Qbo\QboClient;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Inside the navy bar of a card header, .text-muted and a .btn-outline-secondary at rest are a quieter white.
 * They keep Bootstrap's grey when the class attribute of the nearest bar around them contains "bg-".
 * They also keep it on or in an element that sits inside a bar and either has "bg-" in its class
 * attribute or has one of these classes. For both: dropdown-menu, modal, input-group-text. For the
 * text: form-control, form-select. For the button: alert, list-group-item.
 *
 * The title of a bar with the class bg-white, bg-light or bg-opacity-10 is navy, unless a class such as
 * text-dark sets another colour.
 *
 * The colour is resolved from the stylesheets by importance, specificity and order. Rules in a
 * media block count as if the block applied. This is not what a browser draws.
 */
class CardHeaderTextColourTest extends TestCase
{
    use RefreshDatabase;

    /** The rules for these colours in the Bootstrap version that the layouts load. */
    private const BOOTSTRAP = <<<'CSS'
        .btn{--bs-btn-color:var(--bs-body-color);--bs-btn-bg:transparent;--bs-btn-border-color:transparent;--bs-btn-hover-border-color:transparent;color:var(--bs-btn-color);background-color:var(--bs-btn-bg);border-color:var(--bs-btn-border-color)}
        .btn:hover{color:var(--bs-btn-hover-color);background-color:var(--bs-btn-hover-bg);border-color:var(--bs-btn-hover-border-color)}
        .btn:focus-visible{color:var(--bs-btn-hover-color);background-color:var(--bs-btn-hover-bg);border-color:var(--bs-btn-hover-border-color)}
        .btn-check:checked+.btn,.btn.active,.btn.show,.btn:first-child:active,:not(.btn-check)+.btn:active{color:var(--bs-btn-active-color);background-color:var(--bs-btn-active-bg);border-color:var(--bs-btn-active-border-color)}
        .btn.disabled,.btn:disabled,fieldset:disabled .btn{color:var(--bs-btn-disabled-color);background-color:var(--bs-btn-disabled-bg);border-color:var(--bs-btn-disabled-border-color)}
        .btn-outline-secondary{--bs-btn-color:#6c757d;--bs-btn-border-color:#6c757d;--bs-btn-hover-color:#fff;--bs-btn-hover-bg:#6c757d;--bs-btn-hover-border-color:#6c757d;--bs-btn-focus-shadow-rgb:108,117,125;--bs-btn-active-color:#fff;--bs-btn-active-bg:#6c757d;--bs-btn-active-border-color:#6c757d;--bs-btn-disabled-color:#6c757d;--bs-btn-disabled-bg:transparent;--bs-btn-disabled-border-color:#6c757d}
        .text-muted{--bs-text-opacity:1;color:var(--bs-secondary-color)!important}
        .text-white{--bs-text-opacity:1;color:rgba(var(--bs-white-rgb),var(--bs-text-opacity))!important}
        .text-dark{--bs-text-opacity:1;color:rgba(var(--bs-dark-rgb),var(--bs-text-opacity))!important}
        CSS;

    private const GREY = 'var(--bs-secondary-color)';

    private const QUIET_WHITE = 'rgba(255, 255, 255, 0.75)';

    private const NAVY = '#1a365d';

    /** Text, fill and border of the button, by state. */
    private const BUTTON_ON_NAVY = [
        'rest' => [self::QUIET_WHITE, 'transparent', 'rgba(255, 255, 255, 0.5)'],
        'hover' => ['#fff', 'rgba(255, 255, 255, 0.1)', self::QUIET_WHITE],
        'press' => ['#fff', 'rgba(255, 255, 255, 0.2)', '#fff'],
    ];

    private const BUTTON_GREY = [
        'rest' => ['#6c757d', 'transparent', '#6c757d'],
        'hover' => ['#fff', '#6c757d', '#6c757d'],
        'press' => ['#fff', '#6c757d', '#6c757d'],
    ];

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

        $navy = $this->resolve($rules, $page->document->documentElement, '--primary');
        $this->assertSame(self::NAVY, $navy);
        $contrast = $this->contrast($colour, $navy);
        $this->assertGreaterThanOrEqual(4.5, $contrast);
        $this->assertLessThan($this->contrast('#fff', $navy), $contrast);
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

        return [$page, $this->pageCss($page), $this->only($page, '//*[normalize-space(text())="Invoice '.$invoice->invoice_number.'"]')];
    }

    public function test_the_clear_button_on_the_phone_directory_is_readable_in_the_navy_bar(): void
    {
        $page = $this->staffPage(route('phone-directory.index', ['q' => 'example']));
        $rules = $this->pageRules($page);
        $button = $this->only($page, '//a[normalize-space()="Clear"]');
        $this->assertContains('btn-outline-secondary', $this->classes($button));
        $bar = $this->only($page, '//a[normalize-space()="Clear"]/ancestor::*[contains(concat(" ", @class, " "), " card-header ")]');
        $this->assertSame('var(--primary)', $this->resolve($rules, $bar, 'background'));
        $this->assertSame(self::NAVY, $this->resolve($rules, $page->document->documentElement, '--primary'));

        $this->assertSame(self::BUTTON_ON_NAVY['rest'], $this->buttonColours($rules, $button));
        $this->assertSame(self::BUTTON_ON_NAVY['hover'], $this->buttonColours($rules, $button, ['hover']));
        $this->assertSame(self::BUTTON_ON_NAVY['hover'], $this->buttonColours($rules, $button, ['focus', 'focus-visible']));
        $this->assertSame(self::BUTTON_ON_NAVY['press'], $this->buttonColours($rules, $button, ['hover', 'active']));
    }

    public function test_the_payment_link_title_on_an_invoice_is_readable_on_its_light_green_bar(): void
    {
        $client = Client::create(['name' => 'Example Dental']);
        $invoice = Invoice::withoutEvents(fn () => Invoice::forceCreate([
            'client_id' => $client->id,
            'invoice_number' => 'EX-1001',
            'status' => InvoiceStatus::Posted,
            'subtotal' => 120,
            'total' => 120,
            'invoice_date' => '2026-01-01',
            'due_date' => '2026-01-15',
            'stripe_invoice_url' => 'https://pay.example.test/i/1',
        ]));

        $page = $this->staffPage(route('invoices.show', $invoice));
        $bar = $this->only($page, '//div[contains(@class, "card-header") and contains(., "Payment Link")]');
        $this->assertContains('bg-success', $this->classes($bar));
        $this->assertContains('bg-opacity-10', $this->classes($bar));
        $this->assertSame('var(--primary)', $this->resolve($this->pageRules($page), $bar, 'color'));
        // Bootstrap's success green at 10% on the white card.
        $this->assertGreaterThanOrEqual(4.5, $this->contrast(self::NAVY, 'rgba(25, 135, 84, 0.1)', '#fff'));

        $navyBar = $this->only($page, '//div[contains(@class, "card-header") and contains(., "Totals")]');
        $this->assertSame('#fff', $this->resolve($this->pageRules($page), $navyBar, 'color'));
    }

    public function test_both_white_bars_on_the_financials_page_have_a_readable_title(): void
    {
        $this->mock(QboClient::class, fn ($mock) => $mock->shouldReceive('isConnected')->andReturnTrue());
        $page = $this->staffPage(route('qbo.financials.index'));
        $rules = $this->pageRules($page);

        foreach (['Bank Accounts', 'Recent Expenses'] as $title) {
            $bar = $this->only($page, '//div[contains(@class, "card-header") and contains(., "'.$title.'")]');
            $this->assertContains('bg-white', $this->classes($bar));
            $this->assertSame('var(--primary)', $this->resolve($rules, $bar, 'color'), $title);
        }
        $this->assertGreaterThanOrEqual(4.5, $this->contrast(self::NAVY, '#fff'));
    }

    #[DataProvider('buttonStates')]
    public function test_a_grey_outline_button_in_the_navy_bar_has_readable_light_text(string $look, string $class, array $states): void
    {
        [$rules, $button] = $this->target(
            '<div class="card-header"><span>x</span><button id="t" class="btn btn-outline-secondary btn-sm '.$class.'">x</button></div>',
        );
        [$text, $fill] = $colours = $this->buttonColours($rules, $button, $states);

        $this->assertSame(self::BUTTON_ON_NAVY[$look], $colours);
        $this->assertGreaterThanOrEqual(4.5, $this->contrast($text, $fill, self::NAVY));
        $this->assertSame('254, 209, 54', $this->resolve($rules, $button, '--bs-btn-focus-shadow-rgb'));
    }

    public static function buttonStates(): array
    {
        return [
            'rest' => ['rest', '', []],
            'hover' => ['hover', '', ['hover']],
            'focus without focus-visible' => ['rest', '', ['focus']],
            'focus' => ['hover', '', ['focus', 'focus-visible']],
            'press' => ['press', '', ['hover', 'active']],
            'active class' => ['press', 'active', []],
            'show class' => ['press', 'show', []],
        ];
    }

    public function test_at_rest_the_grey_outline_button_is_quieter_than_the_primary_one_in_the_same_bar(): void
    {
        $bar = '<div class="card-header"><button id="t" class="btn btn-outline-%s">x</button></div>';
        [$rules, $grey] = $this->target(sprintf($bar, 'secondary'));
        [, $primary] = $this->target(sprintf($bar, 'primary'));

        foreach ([0, 2] as $part) {
            $this->assertLessThan(
                $this->contrast($this->buttonColours($rules, $primary)[$part], self::NAVY),
                $this->contrast($this->buttonColours($rules, $grey)[$part], self::NAVY),
            );
        }
    }

    public function test_a_disabled_grey_outline_button_in_the_navy_bar_has_the_colours_it_has_at_rest(): void
    {
        [$rules, $button] = $this->target('<div class="card-header"><button id="t" class="btn btn-outline-secondary">x</button></div>');

        $this->assertSame(self::BUTTON_ON_NAVY['rest'], $this->buttonColours($rules, $button, ['disabled']));
    }

    #[DataProvider('greyButtonPlaces')]
    public function test_a_grey_outline_button_in_a_place_the_rule_leaves_out_keeps_its_grey(string $html): void
    {
        [$rules, $button] = $this->target($html);

        $this->assertSame(self::BUTTON_GREY['rest'], $this->buttonColours($rules, $button));
        $this->assertSame(self::BUTTON_GREY['hover'], $this->buttonColours($rules, $button, ['hover']));
        $this->assertSame(self::BUTTON_GREY['press'], $this->buttonColours($rules, $button, ['hover', 'active']));
        $this->assertSame(self::BUTTON_GREY['rest'], $this->buttonColours($rules, $button, ['disabled']));
        $this->assertSame('108,117,125', $this->resolve($rules, $button, '--bs-btn-focus-shadow-rgb'));
    }

    public static function greyButtonPlaces(): array
    {
        $button = '<button id="t" class="btn btn-outline-secondary">x</button>';

        return [
            'card body' => ['<div class="card"><div class="card-header">x</div><div class="card-body">'.$button.'</div></div>'],
            'white bar' => ['<div class="card-header bg-white">'.$button.'</div>'],
            'light green bar' => ['<div class="card-header bg-success bg-opacity-10">'.$button.'</div>'],
            'dropdown menu in a bar' => ['<div class="card-header"><ul class="dropdown-menu"><li>'.$button.'</li></ul></div>'],
            'modal in a bar' => ['<div class="card-header"><div class="modal"><div class="modal-body">'.$button.'</div></div></div>'],
            'alert in a bar' => ['<div class="card-header"><div class="alert alert-warning">'.$button.'</div></div>'],
            'list group item in a bar' => ['<div class="card-header"><div class="list-group-item">'.$button.'</div></div>'],
            'input group text in a bar' => ['<div class="card-header"><span class="input-group-text">'.$button.'</span></div>'],
            'light box in a bar' => ['<div class="card-header"><div class="bg-light">'.$button.'</div></div>'],
            'light button in a bar' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary bg-white">x</button></div>'],
            'dropdown menu deeper in a bar' => ['<div class="card-header"><div class="dropdown"><ul class="dropdown-menu"><li>'.$button.'</li></ul></div></div>'],
            'deeper in an alert deeper in a bar' => ['<div class="card-header"><div class="d-flex"><div class="alert"><div class="d-flex">'.$button.'</div></div></div></div>'],
            'deeper in a list group item deeper in a bar' => ['<div class="card-header"><div class="d-flex"><div class="list-group-item"><div class="d-flex">'.$button.'</div></div></div></div>'],
            'deeper in input group text deeper in a bar' => ['<div class="card-header"><div class="d-flex"><div class="input-group-text"><div class="d-flex">'.$button.'</div></div></div></div>'],
            'deeper in a light box deeper in a bar' => ['<div class="card-header"><div class="d-flex"><div class="bg-light"><div class="d-flex">'.$button.'</div></div></div></div>'],
            'deeper in a modal deeper in a bar' => ['<div class="card-header"><div class="d-flex"><div class="modal"><div class="modal-body">'.$button.'</div></div></div></div>'],
            'light button deeper in a bar' => ['<div class="card-header"><div class="d-flex"><button id="t" class="btn btn-outline-secondary bg-white">x</button></div></div>'],
            'a button that is a dropdown menu' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary dropdown-menu">x</button></div>'],
            'a button that is a modal' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary modal">x</button></div>'],
            'a button that is an alert' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary alert">x</button></div>'],
            'a button that is a list group item' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary list-group-item">x</button></div>'],
            'a button that is input group text' => ['<div class="card-header"><button id="t" class="btn btn-outline-secondary input-group-text">x</button></div>'],
        ];
    }

    #[DataProvider('titles')]
    public function test_a_title_has_the_colour_that_goes_with_the_classes_of_its_bar(string $classes, string $colour): void
    {
        $this->assertSame($colour, $this->targetColour('<div id="t" class="card-header '.$classes.'">x</div>'));
        // An h1-h6 takes the colour of the bar.
        $this->assertSame('inherit', $this->targetColour('<div class="card-header '.$classes.'"><h5 id="t">x</h5></div>'));
    }

    public static function titles(): array
    {
        $white = 'rgba(var(--bs-white-rgb),var(--bs-text-opacity))';
        $dark = 'rgba(var(--bs-dark-rgb),var(--bs-text-opacity))';
        $cases = [
            'no bg class' => ['d-flex', '#fff'],
            'bg-white' => ['bg-white fw-semibold', 'var(--primary)'],
            'bg-light' => ['bg-light', 'var(--primary)'],
            'bg-success at 10%' => ['bg-success bg-opacity-10', 'var(--primary)'],
            'bg-white with text-dark' => ['bg-white text-dark', $dark],
            'bg-danger at 75%' => ['bg-danger bg-opacity-75', '#fff'],
            'bg-danger at 100%' => ['bg-danger bg-opacity-100', '#fff'],
        ];
        foreach (['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'dark', 'black'] as $name) {
            $cases["bg-{$name}"] = ["bg-{$name}", '#fff'];
            $cases["bg-{$name} with text-white"] = ["bg-{$name} text-white", $white];
            $cases["bg-{$name} with text-dark"] = ["bg-{$name} text-dark", $dark];
        }

        return $cases;
    }

    #[DataProvider('lightBoxes')]
    public function test_the_title_rule_leaves_a_light_box_that_is_not_a_bar_alone(string $classes): void
    {
        $box = '<div id="t" class="'.$classes.'">x</div>';
        $this->assertNull($this->targetColour('<div class="card"><div class="card-body">'.$box.'</div></div>'));
        $this->assertNull($this->targetColour('<div class="card"><div class="card-header">'.$box.'</div></div>'));
        $this->assertNull($this->targetColour('<div class="card"><div id="t" class="card-body '.$classes.'">x</div></div>'));
    }

    public static function lightBoxes(): array
    {
        return ['bg-white' => ['bg-white'], 'bg-light' => ['bg-light'], 'bg-success at 10%' => ['bg-success bg-opacity-10']];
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

    #[DataProvider('reachedPlaces')]
    public function test_muted_text_and_a_grey_outline_button_are_the_quieter_white_in_these_places(string $html): void
    {
        $this->assertSame(self::QUIET_WHITE, $this->targetColour(sprintf($html, '<small id="t" class="text-muted">x</small>')));

        [$rules, $button] = $this->target(sprintf($html, '<button id="t" class="btn btn-outline-secondary">x</button>'));
        $this->assertSame(self::BUTTON_ON_NAVY['rest'], $this->buttonColours($rules, $button));
    }

    public static function reachedPlaces(): array
    {
        return [
            'navy bar inside a white bar' => ['<div class="card-header bg-white"><div class="card-header">%s</div></div>'],
            'navy bar inside a light box' => ['<div class="bg-light"><div class="card-header">%s</div></div>'],
            'navy bar inside a dropdown menu' => ['<div class="dropdown-menu"><div class="card-header">%s</div></div>'],
            'navy bar inside a modal' => ['<div class="modal"><div class="modal-body"><div class="card-header">%s</div></div></div>'],
            'navy bar inside an alert' => ['<div class="alert"><div class="card-header">%s</div></div>'],
            'navy bar inside a list group item' => ['<div class="list-group-item"><div class="card-header">%s</div></div>'],
            'navy bar inside input group text' => ['<div class="input-group-text"><div class="card-header">%s</div></div>'],
            'navy bar inside an element with the form-control class' => ['<div class="form-control"><div class="card-header">%s</div></div>'],
            'navy bar inside an element with the form-select class' => ['<div class="form-select"><div class="card-header">%s</div></div>'],
            'deeper in the navy bar' => ['<div class="card-header"><div class="d-flex">%s</div></div>'],
        ];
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
        [$rules, $element] = $this->target($html);

        return $this->resolve($rules, $element, 'color', $states);
    }

    /** @return array{list<array{string, array<string, array{string, bool}>}>, DOMElement} the rules, and the element with id t */
    private function target(string $html): array
    {
        return [
            $this->rules(self::BOOTSTRAP.file_get_contents(public_path('css/app.css'))),
            $this->only($this->xpath($html), '//*[@id="t"]'),
        ];
    }

    private function staffPage(string $url): DOMXPath
    {
        return $this->xpath((string) $this->actingAs(User::factory()->create())->get($url)->assertOk()->getContent());
    }

    /** @return list<array{string, array<string, array{string, bool}>}> */
    private function pageRules(DOMXPath $page): array
    {
        return $this->rules($this->pageCss($page));
    }

    /** The Bootstrap rules above, then the page's own stylesheets and style blocks. */
    private function pageCss(DOMXPath $page): string
    {
        $css = self::BOOTSTRAP;
        foreach ($page->query('//link[@rel="stylesheet"] | //style') as $source) {
            if ($source->nodeName === 'style') {
                $css .= $source->textContent;
            } elseif (preg_match('~/(css/[\w-]+\.css)~', $source->getAttribute('href'), $file) && is_file(public_path($file[1]))) {
                $css .= file_get_contents(public_path($file[1]));
            }
        }

        return $css;
    }

    /**
     * @param  list<array{string, array<string, array{string, bool}>}>  $rules
     * @param  list<string>  $states
     * @return list<?string> text, fill and border, each --bs-btn-* variable replaced by its value on the button
     */
    private function buttonColours(array $rules, DOMElement $button, array $states = []): array
    {
        return array_map(function (string $property) use ($rules, $button, $states): ?string {
            $value = $this->resolve($rules, $button, $property, $states);

            return preg_match('~^var\((--bs-btn-[\w-]+)\)$~', (string) $value, $name)
                ? $this->resolve($rules, $button, $name[1], $states)
                : $value;
        }, ['color', 'background-color', 'border-color']);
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

    /** Contrast of a colour on the grounds under it, the nearest first and the last one solid. */
    private function contrast(string $colour, string ...$grounds): float
    {
        $under = [0.0, 0.0, 0.0];
        foreach (array_reverse($grounds) as $ground) {
            $under = $this->over($ground, $under);
        }
        $luminances = array_map(function (array $rgb): float {
            [$r, $g, $b] = array_map(function (float $channel): float {
                $channel /= 255;

                return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }, $rgb);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        }, [$this->over($colour, $under), $under]);

        return (max($luminances) + 0.05) / (min($luminances) + 0.05);
    }

    /**
     * @param  list<float>  $under
     * @return list<float> the red, green and blue seen when the colour lies on the one under it
     */
    private function over(string $colour, array $under): array
    {
        if ($colour === 'transparent') {
            return $under;
        }
        if (preg_match('~^rgba\((\d+), (\d+), (\d+), ([\d.]+)\)$~', $colour, $m)) {
            [$rgb, $opacity] = [[(float) $m[1], (float) $m[2], (float) $m[3]], (float) $m[4]];
        } elseif (preg_match('~^#(?:[0-9a-f]{3}){1,2}$~', $colour)) {
            $hex = strlen($colour) === 4 ? (string) preg_replace('~[0-9a-f]~', '$0$0', $colour) : $colour;
            [$rgb, $opacity] = [array_map(floatval(...), sscanf($hex, '#%2x%2x%2x')), 1.0];
        } else {
            throw new LogicException("Cannot read the colour {$colour}");
        }

        return array_map(fn (float $top, float $below): float => $top * $opacity + $below * (1 - $opacity), $rgb, $under);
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
