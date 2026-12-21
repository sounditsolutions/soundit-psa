<?php

namespace Tests\Feature\Technician\Cockpit;

use App\Enums\TechnicianRunState;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Js;
use Tests\TestCase;

/**
 * PSA-539: what the rendered cockpit carries for a request that got no answer
 * within 12 s. The page says the result is not known, re-reads the run through
 * cockpit.state, and decides every message in one function,
 * timeoutStateMessage(). There is no JS harness for the poll logic (ruled not
 * now); this pins the texts, the state-route URL template and the per-form
 * attributes the poll reads. Synthetic data only.
 */
class CockpitTimeoutTextTest extends TestCase
{
    use RefreshDatabase;

    public const CHECKING = 'No answer after 12 s. The result is not known yet; checking the run…';

    /** r3: the done arm names the state as read (the JS template literal as rendered). */
    public const DONE = 'The run now reads "${String(state).replace(/_/g, \' \')}". Refresh to see what it did.';

    /** r3: a Hold whose run still reads awaiting. No approve and no vendor claim. */
    public const HOLD_AWAITING = 'Still in the queue on the server and not yet denied; refresh to see whether the hold went through.';

    /** r3: a Hold whose run reads executing (a hold never sets it). No approve and no vendor claim. */
    public const HOLD_EXECUTING = 'The run reads "executing" on the server, which a hold does not set; refresh to see the result.';

    public const AWAITING = 'Back in the queue on the server. It may already have reached the vendor; refresh and check the result there before approving again.';

    public const EXECUTING = 'Still marked as running on the server; it may have stopped. Do not approve again; refresh to see the result.';

    public const UNKNOWN = 'Result not known. Refresh before acting again.';

    public const NO_RUN = 'No answer after 12 s. Result not known; refresh before acting again.';

    /** r4: any other state, said as read and never handed back (the JS template literal as rendered). */
    public const OTHER = 'The run now reads "${String(state).replace(/_/g, \' \')}". It was not put back for approval; refresh to see the result.';

    /** r4: the word success in any JS quoting: 'success', "success" or `success`. */
    private const SUCCESS = '#([\'"`])success\1#';

    private TechnicianRun $run;

    private TechnicianRun $close;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $client = Client::factory()->create();
        $ticket = Ticket::factory()->for($client)->create();
        $make = fn (string $type) => TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $client->id, 'action_type' => $type,
            'content_hash' => hash('sha256', $type), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic proposal.', 'proposed_meta' => [],
        ]);
        $this->run = $make('mesh_stage_add_block_rule');
        $this->close = $make('propose_close');
    }

    private function page(): string
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'is_contractor' => false]);

        return $this->actingAs($admin)->get(route('cockpit.index'))->assertOk()->getContent();
    }

    private function script(string $html): string
    {
        preg_match_all('#<script>(.*?)</script>#s', $html, $scripts);
        $script = collect($scripts[1])->first(fn ($s) => str_contains($s, 'postForm'));
        $this->assertNotNull($script, 'the rendered cockpit carries the queue script');

        return $script;
    }

    /**
     * The body of one method of the queue script, from its signature to the
     * matching close brace. Fails when the signature is absent or not unique.
     */
    private function body(string $script, string $signature): string
    {
        $this->assertSame(1, substr_count($script, $signature), "one {$signature}");
        $start = strpos($script, $signature) + strlen($signature);
        $depth = 1;
        for ($i = $start; $i < strlen($script); $i++) {
            if ($script[$i] === '{') {
                $depth++;
            } elseif ($script[$i] === '}' && --$depth === 0) {
                return substr($script, $start, $i - $start);
            }
        }
        $this->fail("unbalanced body for {$signature}");
    }

    public function test_every_new_text_is_on_the_page(): void
    {
        $script = $this->script($this->page());

        foreach ([self::CHECKING, self::DONE, self::AWAITING, self::EXECUTING, self::HOLD_AWAITING, self::HOLD_EXECUTING, self::UNKNOWN, self::NO_RUN] as $text) {
            $this->assertStringContainsString($text, $script);
        }
    }

    public function test_the_blind_put_back_text_is_gone_from_the_timeout_path(): void
    {
        $script = $this->script($this->page());

        $this->assertStringNotContainsString('Request timed out. Put back in the queue.', $script);
        $this->assertStringNotContainsString('Not run. Still waiting for approval.', $script);
        // The r1 texts withdrawn in r2.
        $this->assertStringNotContainsString('Done (confirmed after the wait).', $script);
        $this->assertStringNotContainsString('Still running on the server. Do not approve again', $script);
        $this->assertStringNotContainsString('Back in the queue. It may already', $script);
        // The r2 done text that named 'done' whatever was read.
        $this->assertStringNotContainsString('The run now reads done.', $script);
        // The optimistic path's non-timeout error keeps its text.
        $this->assertStringContainsString('That did not go through. Put back in the queue.', $script);
        // The 12 s limit is unchanged.
        $this->assertStringContainsString('controller.abort(), 12000)', $script);
    }

    public function test_the_timeout_is_a_distinct_error_and_one_function_decides_the_message(): void
    {
        $script = $this->script($this->page());

        $this->assertStringContainsString("name = 'CockpitTimeout'", $script);
        $this->assertSame(1, substr_count($script, 'timeoutStateMessage(state, consecutiveAwaiting, outOfTime, doneState) {'));
        // Each outcome text appears once: inside timeoutStateMessage(), or as the one checking toast.
        foreach ([self::DONE, self::AWAITING, self::EXECUTING, self::HOLD_AWAITING, self::HOLD_EXECUTING, self::UNKNOWN, self::CHECKING, self::NO_RUN] as $text) {
            $this->assertSame(1, substr_count($script, $text), $text);
        }
        // The poll bound. (r3: the bare '3000' check is dropped; it also matched arm()'s disarm timer.)
        $this->assertStringContainsString('90000', $script);
    }

    public function test_the_state_route_url_template_is_rendered(): void
    {
        $html = $this->page();
        $template = route('cockpit.state', ['run' => '__RUN__']);

        $this->assertStringContainsString('/cockpit/runs/__RUN__/state', $template);
        $this->assertStringContainsString('stateUrl: '.Js::from($template)->toHtml(), $html);
    }

    public function test_run_forms_carry_the_run_id_and_the_state_that_means_done(): void
    {
        $html = $this->page();

        // Approve on a staged action card and on a close card: done means 'done'.
        foreach ([$this->run, $this->close] as $run) {
            $this->assertMatchesRegularExpression(
                '#<form id="approve-'.$run->id.'"[^>]*data-run-id="'.$run->id.'" data-done-state="done"#',
                $html,
            );
        }
        // Hold: done means 'denied'.
        $this->assertMatchesRegularExpression(
            '#action="'.preg_quote(route('cockpit.deny', $this->run), '#').'"[^>]*data-run-id="'.$this->run->id.'" data-done-state="denied"#',
            $html,
        );
    }

    private const SUBMIT = 'async submit(event) {';

    private const CONFIRMED = 'async confirmedSubmit(form, item) {';

    private const DECIDE = 'timeoutStateMessage(state, consecutiveAwaiting, outOfTime, doneState) {';

    private const SETTLE = 'async settleTimeout(form, item) {';

    /** r2 (1), (2): each outcome text is decided in timeoutStateMessage(), and the state and its instruction travel in one toast string. */
    public function test_the_outcome_texts_are_decided_in_the_one_function_with_their_instruction(): void
    {
        $decide = $this->body($this->script($this->page()), self::DECIDE);

        foreach ([self::AWAITING, self::EXECUTING, self::HOLD_AWAITING, self::HOLD_EXECUTING, self::UNKNOWN] as $text) {
            $this->assertStringContainsString("'{$text}'", $decide, $text);
        }
        $this->assertStringContainsString('`'.self::DONE.'`', $decide);
        $this->assertStringContainsString('may have stopped', self::EXECUTING);
        $this->assertStringContainsString('Do not approve again; refresh', self::EXECUTING);
        $this->assertStringContainsString('refresh and check the result there before approving again', self::AWAITING);
    }

    /** r2 (2): the hand-back is gone; no outcome is approvable and nothing is released. */
    public function test_no_outcome_hands_the_card_back(): void
    {
        $script = $this->script($this->page());
        $decide = $this->body($script, self::DECIDE);
        $settle = $this->body($script, self::SETTLE);

        $this->assertStringNotContainsString('approvable', $script);
        $this->assertStringNotContainsString('release', $settle);
        $this->assertStringNotContainsString('setBusy(item, false)', $settle);
        $this->assertStringNotContainsString('settleTimeout(form, item, ', $script);
        // Awaiting (twice, or at the deadline) is one outcome, and it is not done.
        $this->assertMatchesRegularExpression("#if \\(state === 'awaiting_approval'\\) \\{[^}]*'".preg_quote(self::AWAITING, '#')."', done: false \\}#", $decide);
    }

    /** r2 (3/a): one busy refusal in submit(), before anything is armed or posted. */
    public function test_submit_refuses_a_busy_or_parked_card_before_anything_is_posted(): void
    {
        $html = $this->page();
        $script = $this->script($html);
        $submit = $this->body($script, self::SUBMIT);

        $check = strpos($submit, 'if (this.isBusy(item)) return;');
        $this->assertNotFalse($check, 'submit() carries the busy check');
        foreach (['this.arm(form)', 'this.postForm(', 'this.confirmedSubmit(', 'this.removeItem(item)'] as $later) {
            $at = strpos($submit, $later);
            $this->assertNotFalse($at, $later);
            $this->assertLessThan($at, $check, "the busy check precedes {$later}");
        }
        // isBusy covers both the in-flight flag and the parked flag; setBusy writes the in-flight flag.
        $isBusy = $this->body($script, 'isBusy(item) {');
        $this->assertStringContainsString("item?.dataset?.busy === 'true'", $isBusy);
        $this->assertStringContainsString('this.isParked(item)', $isBusy);
        $this->assertStringContainsString("if (busy) item.dataset.busy = 'true';", $this->body($script, 'setBusy(item, busy) {'));

        // Every post goes through submit(): the one capture handler, one call of confirmedSubmit (inside submit),
        // two postForm calls (the optimistic one in submit, the confirmed one in confirmedSubmit).
        $this->assertSame(1, substr_count($html, '@submit.capture="submit($event)"'));
        $this->assertSame(1, substr_count($script, 'this.confirmedSubmit('));
        $this->assertStringContainsString('this.confirmedSubmit(', $submit);
        $this->assertSame(2, substr_count($script, 'this.postForm('));
        $this->assertSame(1, substr_count($this->body($script, self::CONFIRMED), 'this.postForm('));
        // Keyboard entry points submit through requestSubmit(), so they reach submit(): a, h and Ctrl/Cmd+Enter.
        $key = $this->body($script, 'key(event) {');
        $this->assertStringContainsString("querySelector('form[data-keybind=\"approve\"]')?.requestSubmit()", $key);
        $this->assertStringContainsString("querySelector('form[data-keybind=\"hold\"]')?.requestSubmit()", $key);
        $this->assertStringContainsString('target.form?.requestSubmit()', $key);
        $this->assertStringNotContainsString('fetch(', $key);
        // The correction forms are cockpit forms, so the same handler and check cover them.
        $this->assertMatchesRegularExpression('#action="'.preg_quote(route('cockpit.correct', $this->run), '#').'" data-cockpit-form data-mode="confirmed"#', $html);
    }

    /** r2 (a), (b): a parked card is never re-enabled: not by a later answer, release(), restore() or the undo. */
    public function test_a_parked_card_is_never_made_actionable_again_in_the_page(): void
    {
        $script = $this->script($this->page());

        $this->assertStringContainsString("item.dataset.parked = 'true';", $this->body($script, 'park(item) {'));
        $this->assertSame(1, substr_count($script, 'dataset.parked ='));
        $this->assertStringNotContainsString('delete item.dataset.parked', $script);
        $this->assertStringContainsString('if (!busy && this.isParked(item)) return;', $this->body($script, 'setBusy(item, busy) {'));
        // The confirmed path's non-timeout catch (already_handled and every other refusal) does not un-busy a parked card.
        $confirmed = $this->body($script, self::CONFIRMED);
        $this->assertStringContainsString('if (!this.isParked(item)) this.setBusy(item, false);', $confirmed);
        $this->assertSame(1, substr_count($confirmed, 'setBusy(item, false)'));
        // The timeout parks before any read or toast.
        $settle = $this->body($script, self::SETTLE);
        $this->assertStringStartsWith('this.park(item);', ltrim($settle));
        // restore() (from removeItem) and the undo touch neither the busy nor the parked flag.
        foreach (['removeItem(item) {', 'async undo(url, restore, item) {'] as $signature) {
            $body = $this->body($script, $signature);
            $this->assertStringNotContainsString('setBusy', $body, $signature);
            $this->assertStringNotContainsString('parked', $body, $signature);
            $this->assertStringNotContainsString('disabled', $body, $signature);
        }
        // The comment on the optimistic timeout path says what is true.
        $submit = $this->body($script, self::SUBMIT);
        $this->assertStringContainsString('only a page load', $submit);
        $this->assertStringNotContainsString('it is never handed back on a guess', $submit);
    }

    /** r2 (4/c): a done read is an info toast, the card is removed, and no count is changed. */
    public function test_a_done_read_is_info_and_leaves_the_counts_alone(): void
    {
        $script = $this->script($this->page());
        $settle = $this->body($script, self::SETTLE);

        $this->assertMatchesRegularExpression("#if \\(outcome\\.done\\) \\{[^}]*this\\.removeItem\\(item\\);[^}]*this\\.addToast\\('info', outcome\\.text\\);[^}]*\\}#", $settle);
        $this->assertStringNotContainsString("'success'", $settle);
        // r4 (contract:4): however it is quoted.
        $this->assertDoesNotMatchRegularExpression(self::SUCCESS, $settle);
        $this->assertStringNotContainsString('applyCounts', $settle);
        $this->assertStringNotContainsString('counts', $settle);
        $this->assertStringNotContainsString('counts', $this->body($script, self::DECIDE));
        $this->assertStringContainsString('`'.self::DONE.'`, done: true', $this->body($script, self::DECIDE));
    }

    /** r2 (5): a form with no run id is parked with its own text; nothing is read and "checking" is not said. */
    public function test_a_form_with_no_run_id_reads_nothing_and_does_not_say_checking(): void
    {
        $html = $this->page();
        $script = $this->script($html);
        $settle = $this->body($script, self::SETTLE);

        $this->assertMatchesRegularExpression(
            "#^\\s*this\\.park\\(item\\);\\s*if \\(!form\\.dataset\\.runId \\|\\| !this\\.stateUrl\\) \\{\\s*this\\.addToast\\('error', '".preg_quote(self::NO_RUN, '#')."'\\);\\s*return null;\\s*\\}#",
            $settle,
        );
        $noRun = strpos($settle, 'return null;');
        $this->assertGreaterThan($noRun, strpos($settle, self::CHECKING), 'checking is said only after the no-run return');
        $this->assertGreaterThan($noRun, strpos($settle, 'this.readRunState('), 'the read happens only after the no-run return');
        $this->assertSame(1, substr_count($settle, 'readRunState('));
        // Both paths hand every timeout to settleTimeout, with or without a run id.
        $submit = $this->body($script, self::SUBMIT);
        $this->assertStringContainsString("if (this.isTimeout(error)) {\n                            await this.settleTimeout(form, item);", $submit);
        $this->assertStringNotContainsString('isTimeout(error) && form.dataset.runId', $script);
        // The correction forms carry no run id: they take this branch.
        preg_match_all('#<form[^>]*action="[^"]*/correct"[^>]*>#', $html, $correct);
        $this->assertNotEmpty($correct[0]);
        foreach ($correct[0] as $tag) {
            $this->assertStringNotContainsString('data-run-id', $tag);
        }
    }

    /** r3 (1): the done arm names the state that was read; still info, with no 'held' or 'recorded'. */
    public function test_the_done_arm_names_the_state_as_read(): void
    {
        $decide = $this->body($this->script($this->page()), self::DECIDE);
        $done = $this->body($decide, 'if (state === doneState) {');

        $this->assertStringContainsString('return { text: `'.self::DONE.'`, done: true };', $done);
        $this->assertStringContainsString('${String(state)', self::DONE);
        $code = implode("\n", array_filter(explode("\n", $done), fn ($l) => ! str_starts_with(trim($l), '//')));
        foreach (['held', 'recorded', "'done'", 'reads done', 'success', 'counts'] as $word) {
            $this->assertStringNotContainsString($word, $code, $word);
        }
    }

    /** r3 (3): a form whose done state is not 'done' (Hold) gets its own awaiting and executing texts. */
    public function test_a_hold_has_its_own_texts_with_no_approve_and_no_vendor_claim(): void
    {
        $decide = $this->body($this->script($this->page()), self::DECIDE);

        foreach ([self::HOLD_AWAITING, self::HOLD_EXECUTING] as $text) {
            $this->assertStringNotContainsStringIgnoringCase('approv', $text);
            $this->assertStringNotContainsStringIgnoringCase('vendor', $text);
            // One sentence: the state and 'refresh' travel together.
            $this->assertSame(0, substr_count(rtrim($text, '.'), '.'), $text);
            $this->assertStringContainsString('; refresh', $text);
        }
        $this->assertStringContainsString('not yet denied', self::HOLD_AWAITING);
        $this->assertStringContainsString('"executing"', self::HOLD_EXECUTING);
        // The approve texts are unchanged from r2.
        $this->assertSame('Back in the queue on the server. It may already have reached the vendor; refresh and check the result there before approving again.', self::AWAITING);
        $this->assertSame('Still marked as running on the server; it may have stopped. Do not approve again; refresh to see the result.', self::EXECUTING);
        // One decision, in timeoutStateMessage(): approve when the done state is 'done', the Hold texts otherwise.
        $this->assertSame(1, substr_count($decide, "const isApprove = doneState === 'done';"));
        $this->assertMatchesRegularExpression("#return isApprove\\s*\\? \\{ text: '".preg_quote(self::AWAITING, '#')."', done: false \\}\\s*: \\{ text: '".preg_quote(self::HOLD_AWAITING, '#')."', done: false \\};#", $decide);
        $this->assertMatchesRegularExpression("#return isApprove\\s*\\? \\{ text: '".preg_quote(self::EXECUTING, '#')."', done: false \\}\\s*: \\{ text: '".preg_quote(self::HOLD_EXECUTING, '#')."', done: false \\};#", $decide);
    }

    /** r3 (guard pins): the bodies that make the refusal hold, pinned whole. */
    public function test_the_refusal_helpers_are_pinned(): void
    {
        $script = $this->script($this->page());

        $this->assertSame("return !!error && error.name === 'CockpitTimeout';", trim($this->body($script, 'isTimeout(error) {')));
        $this->assertSame("return item?.dataset?.parked === 'true';", trim($this->body($script, 'isParked(item) {')));
        $this->assertSame("return item?.dataset?.busy === 'true' || this.isParked(item);", trim($this->body($script, 'isBusy(item) {')));
        // park(): the parked flag, then the disable (setBusy true).
        $park = $this->body($script, 'park(item) {');
        $flag = strpos($park, "item.dataset.parked = 'true';");
        $disable = strpos($park, 'this.setBusy(item, true);');
        $this->assertNotFalse($flag);
        $this->assertNotFalse($disable);
        $this->assertLessThan($disable, $flag);
        // setBusy(): the parked guard is its first statement, before the flag write and the disable.
        $setBusy = $this->body($script, 'setBusy(item, busy) {');
        $statements = array_values(array_filter(array_map('trim', explode("\n", $setBusy)), fn ($l) => $l !== '' && ! str_starts_with($l, '//')));
        $this->assertSame('if (!busy && this.isParked(item)) return;', $statements[0]);
        $this->assertSame("if (busy) item.dataset.busy = 'true';", $statements[1]);
        $this->assertSame('else delete item.dataset.busy;', $statements[2]);
        // r4 (contract:5): the whole disable statement, not its prefix; it is the last statement.
        $this->assertSame("item.querySelectorAll('button,textarea,input').forEach((control) => control.disabled = busy);", $statements[3] ?? null);
        $this->assertCount(4, $statements);
    }

    /** r4 (diff:3, context:6, contract:3): only the done arm removes the card; a failed read is null and never 'done'. */
    public function test_a_failed_read_and_any_other_state_are_not_done(): void
    {
        $script = $this->script($this->page());
        $decide = $this->body($script, self::DECIDE);

        // The failed-read arm and the other-state arm, each with its text and done: false.
        $this->assertMatchesRegularExpression("#if \\(state === null\\) \\{\\s*return \\{ text: '".preg_quote(self::UNKNOWN, '#')."', done: false \\};\\s*\\}#", $decide);
        $this->assertMatchesRegularExpression('#\\s*return \\{ text: `'.preg_quote(self::OTHER, '#').'`, done: false \\};\\s*$#', $decide);
        $this->assertSame(1, substr_count($script, self::OTHER));
        // The done arm is the one done: true.
        $this->assertSame(1, substr_count($decide, 'done: true'));
        $this->assertSame(substr_count($decide, 'done: false') + 1, preg_match_all('#\\bdone\\s*:#', $decide));

        // readRunState: every return is null except the state the server read; nothing falls back to a state.
        $read = $this->body($script, 'async readRunState(runId) {');
        preg_match_all('#\\breturn\\b[^;]*;#', $read, $returns);
        $this->assertSame([
            'return null;',
            'return null;',
            "return typeof payload?.state === 'string' ? payload.state : null;",
            'return null;',
        ], $returns[0]);
        $this->assertStringContainsString('if (!runId || !this.stateUrl) return null;', $read);
        $this->assertStringContainsString('if (!response.ok) return null;', $read);
        $this->assertMatchesRegularExpression('#\\} catch \\(error\\) \\{\\s*return null;\\s*\\} finally \\{#', $read);
    }

    /** r4 (context:2): postForm turns an abort, and only an abort, into the CockpitTimeout error. */
    public function test_only_an_abort_becomes_the_timeout_error(): void
    {
        $post = $this->body($this->script($this->page()), 'async postForm(form, body) {');

        $this->assertMatchesRegularExpression(
            "#\\} catch \\(error\\) \\{\\s*if \\(error\\.name === 'AbortError'\\) \\{(\\s*//[^\\n]*)*\\s*const timeout = new Error\\('No answer within the request limit\\.'\\);\\s*timeout\\.name = 'CockpitTimeout';\\s*throw timeout;\\s*\\}\\s*throw error;\\s*\\} finally \\{#",
            $post,
        );
        $this->assertSame(1, substr_count($post, "if (error.name === 'AbortError') {"));
        $this->assertSame(1, substr_count($post, "name = 'CockpitTimeout'"));
        $this->assertSame(1, substr_count($post, 'controller.abort()'));
    }

    /** r3 (guard pins): both paths send a timeout to settleTimeout and return; nothing after a timeout says success or moves a count. */
    public function test_both_timeout_arms_settle_and_return_with_no_success_or_count(): void
    {
        $script = $this->script($this->page());

        foreach ([self::CONFIRMED, self::SUBMIT] as $signature) {
            $method = $this->body($script, $signature);
            $catches = explode('} catch (error) {', $method);
            $this->assertCount(2, $catches, $signature);
            $catch = $catches[1];
            // Only the try part may say success or apply counts.
            $this->assertStringNotContainsString("'success'", $catch, $signature);
            // r4 (contract:4): however it is quoted.
            $this->assertDoesNotMatchRegularExpression(self::SUCCESS, $catch, $signature);
            $this->assertStringNotContainsString('applyCounts', $catch, $signature);
            $this->assertStringNotContainsString('counts', $catch, $signature);
            // The timeout arm comes first in the catch... (for the optimistic path, after restore()).
            $arm = $this->body($catch, 'if (this.isTimeout(error)) {');
            $this->assertMatchesRegularExpression('#^(\s*//[^\n]*)*\s*(const resetButton = \(\) => \{.*?\};\s*)?await this\.settleTimeout\(form, item\);#s', $arm, $signature);
            $this->assertMatchesRegularExpression('#return;\s*$#', $arm, $signature);
            $at = strpos($catch, 'if (this.isTimeout(error)) {');
            foreach (["this.addToast('error'", 'setBusy(item, false)'] as $later) {
                $later = strpos($catch, $later);
                if ($later !== false) {
                    $this->assertLessThan($later, $at, $signature);
                }
            }
        }
    }
}
