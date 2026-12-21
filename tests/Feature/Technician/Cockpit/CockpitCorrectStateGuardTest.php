<?php

namespace Tests\Feature\Technician\Cockpit;

use App\Enums\PersonType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Jobs\RunTechnicianAgent;
use App\Models\AssistantConversation;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Stripe\StripeSyncService;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #9239: POST cockpit.correct moves only a run still awaiting approval. Any other state is
 * refused before anything is recorded, superseded or dispatched, and the answer never says
 * "Re-assessing". Synthetic data only.
 */
class CockpitCorrectStateGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function runIn(TechnicianRunState $state): TechnicianRun
    {
        $user = User::factory()->create();
        Setting::setValue('triage_system_user_id', (string) $user->id);
        Setting::setValue('technician_action_tiers', json_encode([]));

        $client = Client::factory()->create();
        $person = Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Test',
            'last_name' => 'Contact',
            'email' => 'contact@example.com',
            'is_active' => true,
        ]);
        $ticket = Ticket::factory()->create([
            'client_id' => $client->id,
            'contact_id' => $person->id,
            'subject' => 'Test ticket',
        ]);

        return TechnicianRun::create([
            'ticket_id' => $ticket->id,
            'client_id' => $client->id,
            'action_type' => 'propose_close',
            'content_hash' => str_repeat('c', 64),
            'state' => $state,
            'proposed_content' => 'Looks resolved.',
            'claimed_at' => $state === TechnicianRunState::Executing ? now()->subSeconds(5) : null,
        ]);
    }

    private function assertNothingRecordedOrDispatched(TechnicianRun $run): void
    {
        $this->assertSame(0, AssistantConversation::where('context_type', 'ticket_correction')->count(), 'no correction conversation');
        $this->assertArrayNotHasKey('corrected_by_conversation_id', $run->fresh()->proposed_meta ?? [], 'run not tagged as corrected');
        Queue::assertNotPushed(RunTechnicianAgent::class);
    }

    /**
     * Every state except AwaitingApproval, built from the enum so a new state is refused by
     * default and the guard cannot be narrowed to a list of named states.
     *
     * @return array<string, array{TechnicianRunState}>
     */
    public static function refusedStates(): array
    {
        $states = [];
        foreach (TechnicianRunState::cases() as $state) {
            if ($state !== TechnicianRunState::AwaitingApproval) {
                $states[$state->value] = [$state];
            }
        }

        return $states;
    }

    #[DataProvider('refusedStates')]
    public function test_a_run_not_awaiting_approval_is_refused_and_nothing_moves(TechnicianRunState $state): void
    {
        $run = $this->runIn($state);

        $response = $this->actingAs(User::factory()->create())
            ->post(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $label = str_replace('_', ' ', $state->value);
        $response->assertRedirect(route('cockpit.index'));
        $response->assertSessionHas(
            'error',
            "Nothing was re-assessed and your note was not recorded: run #{$run->id} is not awaiting approval (it is {$label}).",
        );
        $this->assertStringNotContainsString('Re-assessing', (string) session('error'));
        $this->assertNull(session('success'));
        $this->assertSame($state, $run->fresh()->state, 'run state unchanged');
        $this->assertNothingRecordedOrDispatched($run);
    }

    #[DataProvider('refusedStates')]
    public function test_a_json_correct_of_a_run_not_awaiting_approval_answers_not_ok(TechnicianRunState $state): void
    {
        $run = $this->runIn($state);

        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertOk();
        $response->assertJson(['ok' => false, 'status' => 'not_awaiting_approval']);
        $this->assertStringNotContainsString('Re-assessing', $response->getContent());
        $this->assertSame($state, $run->fresh()->state);
        $this->assertNothingRecordedOrDispatched($run);
    }

    public function test_a_run_awaiting_approval_is_still_recorded_superseded_and_reassessed(): void
    {
        $run = $this->runIn(TechnicianRunState::AwaitingApproval);

        $response = $this->actingAs(User::factory()->create())
            ->post(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertRedirect(route('cockpit.index'));
        $response->assertSessionHas('success', "Re-assessing #{$run->ticket_id} with your correction.");
        $conversation = AssistantConversation::where('context_type', 'ticket_correction')->where('context_id', $run->ticket_id)->sole();
        $this->assertTrue($conversation->messages()->where('content', 'client is on a no-auto-close contract')->exists());
        $this->assertSame($conversation->id, $run->fresh()->proposed_meta['corrected_by_conversation_id'] ?? null);
        $this->assertSame(TechnicianRunState::Superseded, $run->fresh()->state);
        Queue::assertPushed(
            RunTechnicianAgent::class,
            fn ($job) => $job->correctionDriven === true && $job->ticketId === $run->ticket_id,
        );
    }

    /** A form loaded while the run was awaiting approval, posted after another request moved it. */
    public function test_a_run_moved_after_the_route_loaded_it_is_refused_with_nothing_kept(): void
    {
        $run = $this->runIn(TechnicianRunState::AwaitingApproval);

        // Bound model reads AwaitingApproval; another request denies it before the supersede.
        TechnicianRun::retrieved(function (TechnicianRun $loaded) use ($run): void {
            static $moved = false;
            if (! $moved && $loaded->id === $run->id) {
                $moved = true;
                TechnicianRun::whereKey($run->id)->update(['state' => TechnicianRunState::Denied->value]);
            }
        });

        $response = $this->actingAs(User::factory()->create())
            ->post(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertSessionHas('error', "Nothing was re-assessed and your note was not recorded: run #{$run->id} is not awaiting approval (it is denied).");
        $this->assertSame(TechnicianRunState::Denied, $run->fresh()->state);
        $this->assertNothingRecordedOrDispatched($run);
    }

    /** The move fails while the stored run still awaits approval: no state is claimed. */
    public function test_a_failed_move_of_a_run_still_awaiting_approval_says_only_that_nothing_moved(): void
    {
        $run = $this->runIn(TechnicianRunState::AwaitingApproval);
        TechnicianRun::saving(fn (TechnicianRun $saving): bool => $saving->id !== $run->id);

        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertOk();
        $response->assertJson([
            'ok' => false,
            'status' => 'not_moved',
            'message' => "Nothing was re-assessed and your note was not recorded: run #{$run->id} could not be moved.",
        ]);
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
        $this->assertNothingRecordedOrDispatched($run);
    }

    /**
     * The route binds an expired run; another request reconfirms it (stored row back to
     * AwaitingApproval) before the refusal reads it again. No move was tried, so the answer
     * says only that nothing moved and never "(it is awaiting approval)".
     */
    private function bindExpiredThenReconfirmElsewhere(): TechnicianRun
    {
        $run = $this->runIn(TechnicianRunState::Expired);

        TechnicianRun::retrieved(function (TechnicianRun $loaded) use ($run): void {
            static $moved = false;
            if (! $moved && $loaded->id === $run->id) {
                $moved = true;
                TechnicianRun::whereKey($run->id)->update(['state' => TechnicianRunState::AwaitingApproval->value]);
            }
        });

        return $run;
    }

    public function test_a_refused_run_that_awaits_approval_again_when_reread_says_only_that_nothing_moved(): void
    {
        $run = $this->bindExpiredThenReconfirmElsewhere();

        $response = $this->actingAs(User::factory()->create())
            ->post(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertRedirect(route('cockpit.index'));
        $response->assertSessionHas(
            'error',
            "Nothing was re-assessed and your note was not recorded: run #{$run->id} could not be moved.",
        );
        $this->assertNull(session('success'));
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
        $this->assertNothingRecordedOrDispatched($run);
    }

    public function test_a_json_refused_run_that_awaits_approval_again_when_reread_says_only_that_nothing_moved(): void
    {
        $run = $this->bindExpiredThenReconfirmElsewhere();

        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('cockpit.correct', $run), ['correction' => 'client is on a no-auto-close contract']);

        $response->assertOk();
        $response->assertJson([
            'ok' => false,
            'status' => 'not_moved',
            'message' => "Nothing was re-assessed and your note was not recorded: run #{$run->id} could not be moved.",
        ]);
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
        $this->assertNothingRecordedOrDispatched($run);
    }

    // ── a Done prepaid-block invoice run (fixtures as tests/Feature/Mcp/PrepayInvoiceStagedVerbTest.php) ──

    /** @return array<string, mixed> */
    private function prepayCall(array $arguments, string $label): array
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [StaffPrepayInvoiceToolExecutor::TOOL.':staged'], label: $label, aiActor: true);
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => StaffPrepayInvoiceToolExecutor::TOOL, 'arguments' => $arguments],
        ]);
        $text = (string) $response->json('result.content.0.text');

        return json_decode($text, true) ?? ['raw' => $text];
    }

    public function test_a_done_prepay_invoice_run_stays_done_and_still_refuses_the_same_invoice_again(): void
    {
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
        $pushes = 0;
        $this->mock(StripeSyncService::class, function (MockInterface $m) use (&$pushes): void {
            $m->shouldReceive('pushInvoiceToStripe')->andReturnUsing(function (Invoice $invoice) use (&$pushes): void {
                $pushes++;
                Invoice::whereKey($invoice->id)->update(['stripe_invoice_id' => 'in_synthetic_'.$pushes]);
            });
        });
        $sku = Sku::create([
            'name' => 'Example Prepaid Block', 'sku_code' => 'EX-BLOCK-'.uniqid(), 'unit_price' => 100.00, 'unit_cost' => 40.00,
            'prepaid_time_minutes' => 120, 'is_taxable' => false, 'is_active' => true,
        ]);
        $client = Client::create(['name' => 'Example Studio Co.', 'stripe_customer_id' => 'cus_synthetic1']);
        $contract = Contract::create([
            'client_id' => $client->id, 'name' => 'Example Managed Services', 'type' => 'managed', 'status' => 'active',
            'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0, 'prepay_balance' => 0,
            'portal_prepay_sku_id' => $sku->id,
        ]);
        $person = Person::create([
            'client_id' => $client->id, 'person_type' => PersonType::User, 'first_name' => 'Alex', 'last_name' => 'Example',
            'email' => 'alex@example.test', 'is_active' => true,
        ]);
        $ticket = Ticket::factory()->for($client)->create(['subject' => 'Prepaid block request', 'status' => TicketStatus::New->value]);
        $args = [
            'client_id' => $client->id, 'contract_id' => $contract->id, 'person_id' => $person->id,
            'ticket_id' => $ticket->id, 'reason' => 'client asked for a prepaid block', 'staged' => true,
        ];

        $staged = $this->prepayCall($args, 'agentbot');
        $this->assertTrue($staged['success'] ?? false, json_encode($staged));
        $run = TechnicianRun::findOrFail($staged['run_id']);
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $this->actingAs($admin)->post(route('cockpit.approve', $run))->assertSessionHas('success');
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state, 'positive control: the run is Done');
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, $pushes);
        Queue::fake(); // count only what the correct POST queues

        $response = $this->actingAs($admin)->post(route('cockpit.correct', $run), ['correction' => 'wrong block']);

        $response->assertSessionHas('error', "Nothing was re-assessed and your note was not recorded: run #{$run->id} is not awaiting approval (it is done).");
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state, 'the Done run is not superseded');
        $this->assertNothingRecordedOrDispatched($run);

        // The same invoice staged again (a second card for this contact and block) is still refused:
        // the spent Done run is not re-armed, no new card exists, and nothing more is invoiced.
        $again = $this->prepayCall($args, 'agentbot-2');
        $this->assertFalse($again['success'] ?? true, json_encode($again));
        $this->assertSame($run->id, $again['run_id'] ?? null);
        $this->assertStringContainsString('already approved from run #'.$run->id, (string) ($again['message'] ?? ''));
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
        $this->assertSame(1, TechnicianRun::where('action_type', StaffPrepayInvoiceToolExecutor::STAGED_TOOL)->count(), 'no second card');
        $this->actingAs($admin)->post(route('cockpit.approve', $run))->assertSessionHas('error');
        $this->assertSame(1, Invoice::count(), 'still exactly one invoice');
        $this->assertSame(1, $pushes, 'still exactly one push');
    }
}
