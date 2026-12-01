<?php

namespace Tests\Feature\Technician\Cockpit;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The Cockpit's window-level key(event) handler, executed for real: the rendered page's
 * inline script is run under node:vm with a minimal fake DOM, and key() is called with
 * synthetic keydown events. '?' must reach a field being typed in (textarea, input,
 * select, contenteditable), judged from the element focused at keydown time; with
 * nothing typing-focused it still opens help, Escape still closes help, and
 * Ctrl/Cmd+Enter in a field still submits that field's form.
 */
class CockpitHelpKeyTest extends TestCase
{
    use RefreshDatabase;

    private const HARNESS = <<<'JS'
const vm = require('node:vm');
const source = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
const scenario = JSON.parse(process.argv[1]);
const made = {};
const element = (kind) => {
    if (kind === 'WINDOW') return {};
    const el = {tagName: kind === 'CONTENTEDITABLE' ? 'DIV' : kind, isContentEditable: kind === 'CONTENTEDITABLE'};
    if (kind !== 'BODY') {
        el.form = {submits: 0, requestSubmit() { this.submits++; }};
    }
    made[kind] = el;
    return el;
};
const body = element('BODY');
const document = {
    body,
    activeElement: body,
    addEventListener(event, fn) { if (event === 'alpine:init') this.alpineInit = fn; },
    querySelectorAll: () => [],
    querySelector: () => null,
    getElementById: () => null,
};
const factories = {};
const Alpine = {data(name, factory) { factories[name] = factory; }};
vm.runInNewContext(source, {document, Alpine, setTimeout, clearTimeout});
document.alpineInit();
const component = factories.cockpitQueue({counts: {}, csrf: 'synthetic'});
component.$nextTick = (fn) => fn();
// Alpine calls init() once, at mount, while nothing is focused.
component.init();
let moves = 0;
component.move = () => { moves++; };
component.showHelp = !!scenario.showHelp;
document.activeElement = scenario.active === 'BODY' ? body : element(scenario.active);
const target = scenario.target === 'BODY' ? body : (made[scenario.target] || element(scenario.target));
let prevented = 0;
const event = {key: scenario.key, ctrlKey: !!scenario.ctrlKey, metaKey: !!scenario.metaKey, target,
    preventDefault() { prevented++; }};
component.key(event);
const submitted = Object.values(made).reduce((n, el) => n + (el.form ? el.form.submits : 0), 0);
process.stdout.write(JSON.stringify({showHelp: component.showHelp, prevented, submitted, moves}));
JS;

    private ?string $script = null;

    /**
     * @param  array<string, mixed>  $scenario
     * @return array{showHelp: bool, prevented: int, submitted: int, moves: int}
     */
    private function press(array $scenario): array
    {
        if ($this->script === null) {
            Http::preventStrayRequests();
            Http::fake();
            $html = $this->actingAs(User::factory()->create())
                ->get(route('cockpit.index'))->assertOk()->getContent();
            preg_match_all('#<script>(.*?)</script>#s', $html, $scripts);
            $this->script = collect($scripts[1])->first(fn ($s) => str_contains($s, 'key(event)'));
            $this->assertNotNull($this->script, 'the rendered cockpit carries the key(event) script');
        }

        $process = new Process(['node', '-e', self::HARNESS, json_encode($scenario + ['showHelp' => false])]);
        $process->setInput(json_encode($this->script));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true);
    }

    private function assertNotIntercepted(array $result, string $what): void
    {
        $this->assertFalse($result['showHelp'], "'?' $what must not open help");
        $this->assertSame(0, $result['prevented'], "'?' $what must not be preventDefault-ed");
    }

    public function test_question_mark_in_a_textarea_types_instead_of_opening_help(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'TEXTAREA', 'active' => 'TEXTAREA']), 'in a textarea');
    }

    public function test_question_mark_in_an_input_types_instead_of_opening_help(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'INPUT', 'active' => 'INPUT']), 'in an input');
    }

    public function test_question_mark_in_a_select_is_not_intercepted(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'SELECT', 'active' => 'SELECT']), 'in a select');
    }

    public function test_question_mark_in_a_contenteditable_element_is_not_intercepted(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'CONTENTEDITABLE', 'active' => 'CONTENTEDITABLE']), 'in a contenteditable DIV');
    }

    public function test_focus_is_read_from_active_element_when_the_event_target_is_the_body(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'BODY', 'active' => 'TEXTAREA']), 'with body target and a focused textarea');
    }

    public function test_focus_is_read_from_active_element_when_the_event_target_is_the_window(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'WINDOW', 'active' => 'TEXTAREA']), 'with window target and a focused textarea');
    }

    public function test_focus_is_read_from_the_event_target_when_active_element_is_the_body(): void
    {
        $this->assertNotIntercepted($this->press(['key' => '?', 'target' => 'TEXTAREA', 'active' => 'BODY']), 'with a textarea target and body active');
    }

    public function test_question_mark_with_nothing_focused_opens_help(): void
    {
        $result = $this->press(['key' => '?', 'target' => 'BODY', 'active' => 'BODY']);

        $this->assertTrue($result['showHelp']);
        $this->assertSame(1, $result['prevented']);
    }

    public function test_escape_closes_open_help(): void
    {
        $result = $this->press(['key' => 'Escape', 'target' => 'BODY', 'active' => 'BODY', 'showHelp' => true]);

        $this->assertFalse($result['showHelp']);
        $this->assertSame(1, $result['prevented']);
    }

    public function test_ctrl_and_meta_enter_in_a_textarea_submit_its_form_once(): void
    {
        foreach (['ctrlKey', 'metaKey'] as $modifier) {
            $result = $this->press(['key' => 'Enter', $modifier => true, 'target' => 'TEXTAREA', 'active' => 'TEXTAREA']);

            $this->assertSame(1, $result['submitted'], "$modifier+Enter submits the form once");
            $this->assertSame(1, $result['prevented'], "$modifier+Enter is preventDefault-ed");
            $this->assertFalse($result['showHelp']);
        }
    }

    public function test_letter_shortcut_is_ignored_while_typing_in_a_textarea(): void
    {
        $result = $this->press(['key' => 'j', 'target' => 'TEXTAREA', 'active' => 'TEXTAREA']);

        $this->assertSame(0, $result['moves']);
        $this->assertSame(0, $result['prevented']);
    }

    public function test_letter_shortcut_still_moves_with_nothing_focused(): void
    {
        $result = $this->press(['key' => 'j', 'target' => 'BODY', 'active' => 'BODY']);

        $this->assertSame(1, $result['moves']);
        $this->assertSame(1, $result['prevented']);
    }
}
