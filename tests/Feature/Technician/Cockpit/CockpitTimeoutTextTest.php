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

    public const DONE = 'Done (confirmed after the wait).';

    public const AWAITING = 'Back in the queue. It may already have reached the vendor; check the result there before approving again.';

    public const EXECUTING = 'Still running on the server. Do not approve again; refresh to see the result.';

    public const UNKNOWN = 'Result not known. Refresh before acting again.';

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

    public function test_every_new_text_is_on_the_page(): void
    {
        $script = $this->script($this->page());

        foreach ([self::CHECKING, self::DONE, self::AWAITING, self::EXECUTING, self::UNKNOWN] as $text) {
            $this->assertStringContainsString($text, $script);
        }
    }

    public function test_the_blind_put_back_text_is_gone_from_the_timeout_path(): void
    {
        $script = $this->script($this->page());

        $this->assertStringNotContainsString('Request timed out. Put back in the queue.', $script);
        $this->assertStringNotContainsString('Not run. Still waiting for approval.', $script);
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
        foreach ([self::DONE, self::AWAITING, self::EXECUTING, self::UNKNOWN, self::CHECKING] as $text) {
            $this->assertSame(1, substr_count($script, $text), $text);
        }
        // Poll cadence and bound.
        $this->assertStringContainsString('3000', $script);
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
}
