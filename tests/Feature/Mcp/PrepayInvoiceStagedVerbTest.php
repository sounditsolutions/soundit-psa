<?php

namespace Tests\Feature\Mcp;

use App\Enums\NotificationEventType;
use App\Enums\PersonType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Jobs\SendTicketNotification;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\McpToken;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Stripe\StripeSyncService;
use App\Support\McpConfig;
use App\Support\McpToolModes;
use App\Support\McpToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The staged prepaid-block invoice verb (billing_create_prepay_invoice). Synthetic data
 * only. The billing backends are mocked at the sync-service seam the portal path uses
 * (PrepayOrderService::pushToBillingBackend -> Stripe/QBO sync service), and
 * Http::preventStrayRequests() guards against any real outbound call.
 */
class PrepayInvoiceStagedVerbTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = StaffPrepayInvoiceToolExecutor::TOOL;

    /** Any send, sent or sending, except the permitted negative "sends no email". */
    private const SEND_WORDING = '/\bsend(?!s no email)|\bsent\b|\bsending\b/';

    /** Claims the verb cannot make: it has no recipient, it does not name the contact on the pushed invoice, and staff may be emailed. */
    private const OVERCLAIM_WORDING = '/emailed no one|recipient|named as the person/i';

    /** How many times the mocked Stripe push ran. */
    private int $pushes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
    }

    // ── fixtures ────────────────────────────────────────────────────────────────

    private function token(array $tools = [self::TOOL.':staged'], string $label = 'agentbot', bool $aiActor = true): string
    {
        return McpConfig::rotateStaffToken(allowedTools: $tools, label: $label, aiActor: $aiActor);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['is_active' => true]);
    }

    private function sku(array $overrides = []): Sku
    {
        return Sku::create(array_merge([
            'name' => 'Example Prepaid Block',
            'sku_code' => 'EX-BLOCK-'.uniqid(),
            'unit_price' => 100.00,
            'unit_cost' => 40.00,
            'prepaid_time_minutes' => 120,
            'is_taxable' => false,
            'is_active' => true,
        ], $overrides));
    }

    /** @return array{client: Client, contract: Contract, sku: Sku, person: Person, ticket: Ticket} */
    private function fixture(array $client = [], array $contract = [], array $person = []): array
    {
        $sku = $this->sku();
        $client = Client::create(array_merge(['name' => 'Example Studio Co.', 'stripe_customer_id' => 'cus_synthetic1'], $client));
        $contract = Contract::create(array_merge([
            'client_id' => $client->id, 'name' => 'Example Managed Services', 'type' => 'managed', 'status' => 'active',
            'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0, 'prepay_balance' => 0,
            'portal_prepay_sku_id' => $sku->id,
        ], $contract));
        $person = Person::create(array_merge([
            'client_id' => $client->id, 'person_type' => PersonType::User, 'first_name' => 'Alex', 'last_name' => 'Example',
            'email' => 'alex@example.test', 'is_active' => true,
        ], $person));
        $ticket = Ticket::factory()->for($client)->create(['subject' => 'Prepaid block request', 'status' => TicketStatus::New->value]);

        return compact('client', 'contract', 'sku', 'person', 'ticket');
    }

    private function args(array $f, array $extra = []): array
    {
        return array_merge([
            'client_id' => $f['client']->id, 'contract_id' => $f['contract']->id, 'person_id' => $f['person']->id,
            'ticket_id' => $f['ticket']->id, 'reason' => 'client asked for a prepaid block', 'staged' => true,
        ], $extra);
    }

    private function callTool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        $text = (string) $response->json('result.content.0.text');

        return json_decode($text, true) ?? ['raw' => $text];
    }

    private function stage(array $f, ?string $token = null, array $extra = []): TechnicianRun
    {
        $result = $this->decoded($this->callTool($token ?? $this->token(), self::TOOL, $this->args($f, $extra)));
        $this->assertTrue($result['success'] ?? false, json_encode($result));

        return TechnicianRun::findOrFail($result['run_id']);
    }

    /** Mock the Stripe push the portal path reaches; it records a Stripe id the way a real push does. */
    private function stripeOk(): void
    {
        $this->mock(StripeSyncService::class, function (MockInterface $m): void {
            $m->shouldReceive('pushInvoiceToStripe')->andReturnUsing(function (Invoice $invoice): void {
                $this->pushes++;
                Invoice::whereKey($invoice->id)->update(['stripe_invoice_id' => 'in_synthetic_'.$this->pushes]);
            });
        });
    }

    private function approve(TechnicianRun $run, User $approver): TestResponse
    {
        return $this->actingAs($approver)->post(route('cockpit.approve', $run));
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(0, Invoice::count(), 'no invoice');
        $this->assertSame(0, InvoiceLine::count(), 'no invoice line');
        $this->assertSame(0, ContractActivity::count(), 'no contract activity');
        $this->assertSame(0, $this->pushes, 'no billing push');
    }

    // ── surface, grant, held-only ────────────────────────────────────────────────────

    public function test_verb_is_registered_held_only_and_rejects_an_immediate_grant(): void
    {
        $this->assertContains(self::TOOL, McpToolRegistry::allToolNames());
        $this->assertNotContains(StaffPrepayInvoiceToolExecutor::STAGED_TOOL, McpToolRegistry::allToolNames());
        $this->assertSame(self::TOOL, McpToolModes::canonicalForAlias(StaffPrepayInvoiceToolExecutor::STAGED_TOOL));
        $this->assertTrue(McpToolModes::isHeldOnly(self::TOOL));
        $this->assertSame(McpToolModes::MODE_STAGED, McpToolModes::defaultMode(self::TOOL));
        [, $mode] = McpToolModes::parseGrantEntry(self::TOOL.':immediate');
        $this->assertNull($mode, 'the :immediate grant is rejected, never honoured');
    }

    /** The tool is granted to no token by default: not a legacy full-surface token, not a token granted everything else. */
    public function test_tool_is_granted_to_no_token_by_default(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $legacy = McpConfig::rotateStaffToken(allowedTools: null, label: 'legacy', aiActor: true);
        $this->assertStringContainsString('Tool not allowed', (string) $this->callTool($legacy, self::TOOL, $this->args($f))->json('result.content.0.text'));

        $others = array_values(array_diff(McpToolRegistry::allToolNames(), [self::TOOL]));
        $broad = $this->token($others, 'broad');
        $this->assertStringContainsString('Tool not allowed', (string) $this->callTool($broad, self::TOOL, $this->args($f))->json('result.content.0.text'));

        $this->assertFalse(McpToken::query()->get()->contains(fn (McpToken $t) => in_array(self::TOOL, McpConfig::grantedTools($t)['tools'] ?? [], true)),
            'no stored token carries the grant');
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    /** Under a `:staged` grant a staged=false call is staged (never executed), and a direct executor call of the canonical name is refused. */
    public function test_an_unstaged_call_under_a_staged_grant_is_only_staged_and_a_direct_canonical_call_is_refused(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $result = $this->decoded($this->callTool($this->token([self::TOOL.':staged']), self::TOOL, $this->args($f, ['staged' => false])));
        $this->assertTrue($result['success'] ?? false, 'an immediate request is downgraded to staged');
        $this->assertSame(1, TechnicianRun::count());
        $this->assertNothingWritten();

        $direct = app(StaffPrepayInvoiceToolExecutor::class)->execute(self::TOOL, $this->args($f), $f['client']->id, 'mcp-staff:test');
        $this->assertStringContainsString('held-only', $direct['error']);
        $this->assertNothingWritten();
    }

    // ── staging ────────────────────────────────────────────────────────────────────

    public function test_staging_creates_no_invoice_and_pushes_nothing(): void
    {
        $f = $this->fixture();
        $this->stripeOk();

        $run = $this->stage($f);

        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->state);
        $this->assertSame(StaffPrepayInvoiceToolExecutor::STAGED_TOOL, $run->action_type);
        $this->assertNothingWritten();
        $this->assertSame('awaiting_approval', TechnicianActionLog::where('run_id', $run->id)->sole()->result_status);
    }

    public function test_a_non_ai_actor_token_cannot_stage(): void
    {
        $f = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(label: 'human-bearer', aiActor: false), self::TOOL, $this->args($f)));

        $this->assertStringContainsString('ai_actor', $result['error'] ?? '');
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    public function test_a_contact_of_another_client_is_refused_with_zero_rows(): void
    {
        $f = $this->fixture();
        $other = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f, ['person_id' => $other['person']->id])));

        $this->assertStringContainsString('person_id', $result['error'] ?? '');
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    public function test_a_contract_of_another_client_is_refused_with_zero_rows(): void
    {
        $f = $this->fixture();
        $other = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f, ['contract_id' => $other['contract']->id])));

        $this->assertStringContainsString('contract_id', $result['error'] ?? '');
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    public function test_a_contract_with_no_prepay_sku_is_refused_with_zero_rows(): void
    {
        $f = $this->fixture(contract: ['portal_prepay_sku_id' => null]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f)));

        $this->assertStringContainsString('no prepay SKU', $result['error'] ?? '');
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    /** @return array<string, array{0: string}> */
    public static function refusedStates(): array
    {
        return [
            'inactive contract' => ['contract_inactive'],
            'inactive sku' => ['sku_inactive'],
            'contact with no email' => ['no_email'],
            'inactive contact' => ['person_inactive'],
            'dollar-amount prepay contract' => ['prepay_as_amount'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedStates')]
    public function test_each_unfit_record_is_refused_with_zero_rows(string $case): void
    {
        $f = $this->fixture();
        match ($case) {
            'contract_inactive' => DB::table('contracts')->where('id', $f['contract']->id)->update(['status' => 'cancelled']),
            'sku_inactive' => $f['sku']->update(['is_active' => false]),
            'no_email' => DB::table('people')->where('id', $f['person']->id)->update(['email' => null]),
            'person_inactive' => $f['person']->update(['is_active' => false]),
            'prepay_as_amount' => DB::table('contracts')->where('id', $f['contract']->id)->update(['prepay_as_amount' => true]),
        };

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f)));

        $this->assertArrayHasKey('error', $result, $case);
        $this->assertStringContainsString('Nothing was staged', $result['error']);
        $this->assertSame(0, TechnicianRun::count(), $case);
        $this->assertNothingWritten();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function refusedArguments(): array
    {
        return [
            'price' => [['unit_price' => 1]],
            'amount' => [['amount' => 1]],
            'sku' => [['sku_id' => 1]],
            'recipient' => [['email' => 'someone@example.test']],
            'unknown' => [['frobnicate' => true]],
            'quantity zero' => [['quantity' => 0]],
            'quantity too large' => [['quantity' => StaffPrepayInvoiceToolExecutor::MAX_QUANTITY + 1]],
            'quantity fractional' => [['quantity' => 1.5]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedArguments')]
    public function test_free_price_sku_recipient_unknown_and_bad_quantity_arguments_are_refused(array $extra): void
    {
        $f = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f, $extra)));

        $this->assertArrayHasKey('error', $result, json_encode($extra));
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    // ── approval ───────────────────────────────────────────────────────────────────

    public function test_admin_approval_creates_one_invoice_through_the_portal_path_and_pushes_once(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f, extra: ['quantity' => 2]);

        $this->approve($run, $this->admin())->assertSessionHas('success');

        $invoice = Invoice::sole();
        $this->assertSame($f['contract']->id, $invoice->contract_id);
        $this->assertSame('200.00', number_format((float) $invoice->total, 2, '.', ''));
        $line = InvoiceLine::sole();
        $this->assertSame($f['sku']->id, $line->sku_id);
        $this->assertSame(2, (int) $line->quantity);
        $this->assertSame(240, (int) $line->prepaid_time_minutes);
        $this->assertStringNotContainsString('portal', (string) $invoice->notes, 'a staff-approved invoice does not claim a portal purchase');
        $this->assertSame(StaffPrepayInvoiceToolExecutor::ACTIVITY_ACTION, ContractActivity::sole()->action);
        $this->assertSame(1, $this->pushes);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
    }

    public function test_the_promo_price_in_force_is_the_price_charged(): void
    {
        $f = $this->fixture();
        DB::table('skus')->where('id', $f['sku']->id)->update(['portal_promo_price' => '80.00', 'portal_promo_starts_at' => now()->subDay(), 'portal_promo_ends_at' => now()->addDay()]);
        $this->stripeOk();
        $run = $this->stage($f);
        $this->assertStringContainsString('Unit price: $80.00', $run->proposed_content);

        $this->approve($run, $this->admin());

        $this->assertSame('80.00', number_format((float) InvoiceLine::sole()->unit_price, 2, '.', ''));
    }

    /** @return array<string, array{0: string}> */
    public static function nonApprovers(): array
    {
        return ['tech' => ['tech'], 'billing' => ['billing'], 'inactive admin' => ['inactive_admin']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonApprovers')]
    public function test_approval_is_refused_without_an_active_admin(string $who): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $user = match ($who) {
            'tech' => User::factory()->tech()->create(['is_active' => true]),
            'billing' => User::factory()->billing()->create(['is_active' => true]),
            'inactive_admin' => User::factory()->admin()->create(['is_active' => false]),
        };

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $user->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('active Admin', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'released for a real Admin');
    }

    /** A token stored with a `:immediate` entry for this held-only verb is granted nothing: the call is refused and no run is staged. */
    public function test_a_stored_immediate_grant_entry_grants_nothing_and_creates_nothing(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $token = $this->token([self::TOOL.':immediate'], 'immediate-entry');
        $this->assertSame([self::TOOL.':immediate'], McpToken::where('label', 'immediate-entry')->sole()->tools, 'the immediate entry is stored as written');

        foreach ([false, true] as $staged) {
            $text = (string) $this->callTool($token, self::TOOL, $this->args($f, ['staged' => $staged]))->json('result.content.0.text');
            $this->assertStringContainsString('Tool not allowed', $text, 'staged='.var_export($staged, true));
        }
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lostTokenLanes(): array
    {
        return [
            'ai_actor cleared' => ['ai_actor', 'not an ai_actor token'],
            'grant removed' => ['grant', 'no longer granted'],
            'token revoked' => ['revoked', 'no longer active'],
            'token paused' => ['paused', 'no longer active'],
            'token deleted' => ['deleted', 'no longer exists'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lostTokenLanes')]
    public function test_approval_is_refused_when_the_staging_token_lost_its_grant_or_ai_actor(string $arm, string $why): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $token = McpToken::where('label', 'agentbot')->sole();
        match ($arm) {
            'ai_actor' => $token->forceFill(['ai_actor' => false])->save(),
            'grant' => $token->forceFill(['tools' => ['psa_get_ticket']])->save(),
            'revoked' => $token->forceFill(['revoked_at' => now()])->save(),
            'paused' => $token->forceFill(['paused_at' => now()])->save(),
            'deleted' => $token->delete(),
        };

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status, $arm);
        $this->assertStringContainsString($why, (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'released, not spent');
    }

    public function test_double_approval_and_retry_of_the_same_run_make_exactly_one_invoice_and_one_push(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $admin = $this->admin();
        $stale = TechnicianRun::findOrFail($run->id); // a second request that loaded the run before the first approved

        $this->approve($run, $admin)->assertSessionHas('success');
        $this->approve($run, $admin)->assertSessionHas('error');
        $this->approve($run, $this->admin());
        $second = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($stale, $admin->id);

        $this->assertSame('already_handled', $second->status);
        $this->assertSame(1, Invoice::count(), 'exactly one invoice');
        $this->assertSame(1, InvoiceLine::count());
        $this->assertSame(1, $this->pushes, 'exactly one push');

        // Re-staging the identical invoice on the same ticket does not re-arm the spent run.
        $again = $this->decoded($this->callTool($this->token(label: 'agentbot-2'), self::TOOL, $this->args($f)));
        $this->assertFalse($again['success'] ?? true);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
        $this->assertSame(1, TechnicianRun::count());
        $this->assertSame(1, Invoice::count());
    }

    /** A claim lost between the claim and Done (another request re-claimed the run) rolls the invoice back. */
    public function test_a_lost_claim_rolls_the_invoice_back(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        Invoice::created(function () use ($run): void {
            DB::table('technician_runs')->where('id', $run->id)->update(['claimed_at' => now()->addMinute()]);
        });

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function drifts(): array
    {
        return [
            'price' => ['price', 'unit_price'],
            'sku on the contract' => ['contract_sku', 'sku_id'],
            'contact email' => ['email', 'contact_email'],
            'billing backend' => ['backend', 'backend'],
            'prepaid minutes (the hours on the card)' => ['minutes', 'prepaid_minutes'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('drifts')]
    public function test_drift_between_stage_and_approval_is_declined_with_no_invoice(string $change, string $field): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        match ($change) {
            'price' => $f['sku']->update(['unit_price' => 125.00]),
            'contract_sku' => $f['contract']->update(['portal_prepay_sku_id' => $this->sku(['name' => 'Example Other Block'])->id]),
            'email' => $f['person']->update(['email' => 'changed@example.test']),
            'backend' => $f['client']->update(['stripe_customer_id' => null, 'qbo_customer_id' => 'qbo-synthetic-1']),
            'minutes' => $f['sku']->update(['prepaid_time_minutes' => 180]),
        };

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString($field, (string) $result->message);
        $this->assertStringContainsString('Deny this proposal and stage again', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
    }

    public function test_a_failed_push_says_the_invoice_was_created_names_it_and_does_not_retry(): void
    {
        $f = $this->fixture();
        $this->mock(StripeSyncService::class, function (MockInterface $m): void {
            $m->shouldReceive('pushInvoiceToStripe')->once()->andReturnUsing(function (): void {
                $this->pushes++;
                throw new \RuntimeException('Synthetic Stripe refusal');
            });
        });
        $run = $this->stage($f);

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $invoice = Invoice::sole();
        $this->assertSame('executed_with_fault', $result->status);
        $this->assertStringContainsString("Invoice {$invoice->invoice_number} was created", (string) $result->message);
        $this->assertStringContainsString('FAILED', (string) $result->message);
        $this->assertStringContainsString('not retried', (string) $result->message);
        $this->assertStringNotContainsString('Nothing was created', (string) $result->message);
        $this->assertSame(1, $this->pushes);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state, 'spent: a retry cannot make a second invoice');
        $this->assertSame('already_handled', app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run->fresh(), $this->admin()->id)->status);
        $this->assertSame(1, Invoice::count());
    }

    /** A client mapped to neither backend is refused at staging, with zero rows. */
    public function test_a_client_with_no_billing_backend_is_refused_at_staging_with_zero_rows(): void
    {
        $f = $this->fixture(['stripe_customer_id' => null]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f)));

        $this->assertStringContainsString('not mapped to a billing backend', $result['error'] ?? '');
        $this->assertStringContainsString('Nothing was staged', $result['error']);
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    /** ...and at approval, when the mapping is removed after staging: refused, nothing created, no push. */
    public function test_a_client_unmapped_after_staging_is_refused_at_approval_with_no_invoice(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $f['client']->update(['stripe_customer_id' => null]);

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('not mapped to a billing backend', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
    }

    // ── the approval card (bar 2) ─────────────────────────────────────────────────

    public function test_the_cockpit_card_shows_every_field_being_approved(): void
    {
        $f = $this->fixture();
        $run = $this->stage($f, extra: ['quantity' => 2]);

        $response = $this->actingAs($this->admin())->get(route('cockpit.index'))->assertOk();

        $response->assertSee('Prepaid-block invoice (create and push)');
        $response->assertSee(route('cockpit.approve', $run), false);
        $html = (string) $response->getContent();
        $delivery = 'What the client receives: on approval this invoice is pushed to Stripe (the client&#039;s Stripe customer), and the PSA sends no email to the contact; if the push throws an error or finds the client unmapped, staff get the usual push-failure alert, and any other push that leaves the invoice with no billing id is reported as failed with no alert.';
        $this->assertStringContainsString($delivery, $html);
        $this->assertLessThan(strpos($html, 'action="'.route('cockpit.approve', $run).'"'), strpos($html, $delivery), 'the delivery sentence renders above the approve button');
        // No tool text promises a send: the only "send" allowed is the negative "sends no email".
        $texts = strtolower(implode(' ', array_column(StaffPrepayInvoiceToolExecutor::definitions(), 'description')).' '.\App\Support\StagedActionLabels::humanLabel(StaffPrepayInvoiceToolExecutor::STAGED_TOOL).' '.$run->proposed_content);
        $this->assertSame(0, preg_match(self::SEND_WORDING, $texts), 'a tool text says send');
        foreach ([
            'Client: Example Studio Co. (#'.$f['client']->id.')',
            'Contact: Alex Example (#'.$f['person']->id.')',
            'Contact email: alex@example.test (on file and checked; not used for delivery: the PSA does not email it and does not push it to billing)',
            'not on this action. The pushed invoice is addressed to the backend&#039;s own customer record for the client, not to the contact.',
            'Approval reads every invoice value on this card again and refuses, with nothing created, if any changed (including the client, contact, contract and SKU names and the taxable flag). Deny and stage again then. Approval also refuses, with nothing created, while another proposal of this invoice type for this contract is awaiting approval or being approved, or if one was approved after this card was staged.',
            'Contract: Example Managed Services (#'.$f['contract']->id.')',
            'SKU: Example Prepaid Block (#'.$f['sku']->id.', the contract&#039;s prepay SKU)',
            'Quantity: 2 (4 prepaid hours)',
            'Unit price: $100.00',
            'Total: $200.00',
            'Taxable: no, the line is pushed to the billing backend marked non-taxable',
            'Billing backend: Stripe',
            'Invoice line text: Example Prepaid Block.',
        ] as $text) {
            $response->assertSee($text, false);
        }
        // Retired sentences (r3 ruling B): none of them may come back on the card or in a description.
        $all = $html.' '.implode(' ', array_column(StaffPrepayInvoiceToolExecutor::definitions(), 'description'));
        foreach (['recorded only in the PSA', 'if the push fails, staff get', 'reads every value on this card', 're-reads every value', 'every call needs staged=true', 'a push that records no billing id', 'not re-checked', 'is as of staging'] as $retired) {
            $this->assertStringNotContainsString($retired, $all);
        }
        $canonical = StaffPrepayInvoiceToolExecutor::definitions()[0]['description'];
        $this->assertStringContainsString('a call without staged=true under a staged grant is staged, never executed', $canonical);
        $this->assertStringContainsString('if the push throws an error or finds the client unmapped, staff get the usual push-failure alert, and any other push that leaves the invoice with no billing id is reported as failed with no alert', $canonical);
        $this->assertStringContainsString('approval refuses, with nothing created, while another proposal for the same client and contract (on any ticket, this one included) is awaiting approval or being approved, or if one was approved after this card was staged', $canonical);
    }

    // ── F1: every value on the card is pinned (names and the taxable flag) ─────────

    /** @return array<string, array{0: string}> */
    public static function pinnedCardValues(): array
    {
        return [
            'sku name (the invoice line text)' => ['sku_name'],
            'contact full name' => ['person_full_name'],
            'contract name' => ['contract_name'],
            'client name' => ['client_name'],
            'sku taxable flag' => ['sku_taxable'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pinnedCardValues')]
    public function test_a_card_value_changed_between_stage_and_approval_is_declined_with_nothing_created(string $field): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        match ($field) {
            'sku_name' => $f['sku']->update(['name' => 'Example Renamed Block']),
            'person_full_name' => $f['person']->update(['first_name' => 'Sam']),
            'contract_name' => $f['contract']->update(['name' => 'Example Renamed Services']),
            'client_name' => $f['client']->update(['name' => 'Example Renamed Co.']),
            'sku_taxable' => $f['sku']->update(['is_taxable' => true]),
        };

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status, $field);
        $this->assertStringContainsString($field, (string) $result->message);
        $this->assertStringContainsString('Deny this proposal and stage again', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertSame(0, Invoice::count(), 'no invoice');
        $this->assertSame(0, InvoiceLine::count(), 'no invoice line');
        $this->assertSame(0, $this->pushes, 'nothing pushed');
        $this->assertNotSame(TechnicianRunState::Done, $run->fresh()->state, 'the run is not Done');
        $this->assertNothingWritten();
    }

    public function test_the_card_shows_the_taxable_flag_and_it_does_not_contradict_before_any_tax(): void
    {
        $f = $this->fixture();
        $f['sku']->update(['is_taxable' => true]);
        $run = $this->stage($f);

        $this->assertStringContainsString("Taxable: yes, tax is added by the billing backend\n", $run->proposed_content);
        $this->assertStringContainsString('before any tax the billing backend adds', $run->proposed_content);
    }

    // ── F1: result messages never say send ───────────────────────────────────────

    public function test_no_result_message_of_stage_approve_decline_or_fault_says_send(): void
    {
        $messages = [];

        // stage
        $f = $this->fixture();
        $this->stripeOk();
        $staged = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f)));
        $messages['stage'] = (string) ($staged['message'] ?? '');
        $run = TechnicianRun::findOrFail($staged['run_id']);

        // decline (drift)
        $f['sku']->update(['unit_price' => 125.00]);
        $messages['decline'] = (string) app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id)->message;
        $f['sku']->update(['unit_price' => 100.00]);

        // approve, executed
        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run->fresh(), $this->admin()->id);
        $this->assertSame('executed', $result->status);
        $messages['executed'] = (string) $result->message;

        // fault (failed push)
        $g = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);
        $this->mock(StripeSyncService::class, function (MockInterface $m): void {
            $m->shouldReceive('pushInvoiceToStripe')->andThrow(new \RuntimeException('Synthetic Stripe refusal'));
        });
        $faulted = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($this->stage($g, $this->token(label: 'agentbot-2')), $this->admin()->id);
        $this->assertSame('executed_with_fault', $faulted->status);
        $messages['fault'] = (string) $faulted->message;

        // refusal naming a known never-an-input key (price, email, ...)
        $refused = $this->decoded($this->callTool($this->token(label: 'agentbot-3'), self::TOOL, $this->args($f, ['email' => 'someone@example.test'])));
        $messages['refusal'] = (string) ($refused['error'] ?? '');
        $this->assertStringContainsString('chosen only by person_id', $messages['refusal'], 'positive control: the known-key clause is present');

        foreach ($messages as $arm => $message) {
            $this->assertNotSame('', $message, $arm);
            $this->assertSame(0, preg_match(self::SEND_WORDING, strtolower($message)), "the {$arm} result says send: {$message}");
            $this->assertSame(0, preg_match(self::OVERCLAIM_WORDING, $message), "the {$arm} result over-claims: {$message}");
        }
        $this->assertStringContainsString('The PSA did not email the contact', $messages['executed']);

        $texts = implode(' ', array_column(StaffPrepayInvoiceToolExecutor::definitions(), 'description')).' '.json_encode(StaffPrepayInvoiceToolExecutor::definitions()).' '.$run->fresh()->proposed_content;
        $this->assertSame(0, preg_match(self::OVERCLAIM_WORDING, $texts), 'a tool description or the card over-claims');
    }

    // ── F1: who is emailed (the card's delivery sentence) ───────────────────────

    /** @return list<int> recipient user ids of every queued push-failed alert */
    private function pushFailedRecipients(): array
    {
        return Queue::pushed(SendTicketNotification::class)
            ->filter(fn ($job) => (new \ReflectionProperty($job, 'eventType'))->getValue($job) === NotificationEventType::InvoicePushFailed->value)
            ->map(fn ($job) => (int) (new \ReflectionProperty($job, 'recipientUserId'))->getValue($job))
            ->sort()->values()->all();
    }

    public function test_a_failed_push_queues_the_push_failure_alert_to_opted_in_active_staff_only_and_nothing_to_the_contact(): void
    {
        $f = $this->fixture();
        $this->mock(StripeSyncService::class, function (MockInterface $m): void {
            $m->shouldReceive('pushInvoiceToStripe')->once()->andThrow(new \RuntimeException('Synthetic Stripe refusal'));
        });
        $run = $this->stage($f);
        $admin = $this->admin();
        User::factory()->tech()->create(['is_active' => false]);
        User::factory()->tech()->create(['is_active' => true, 'notification_preferences' => [NotificationEventType::InvoicePushFailed->value => false]]);
        Queue::fake(); // staging queues its own awaiting-approval jobs; count only what approval queues

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $admin->id);

        $this->assertSame('executed_with_fault', $result->status);
        $expected = User::query()->where('is_active', true)->whereNotNull('email')->get()
            ->filter(fn (User $u) => $u->wantsNotification(NotificationEventType::InvoicePushFailed))
            ->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertContains($admin->id, $expected, 'positive control: the approving admin is opted in');
        $this->assertSame($expected, $this->pushFailedRecipients(), 'one alert per opted-in active staff user, no one else');
        $this->assertSame([SendTicketNotification::class], array_keys(Queue::pushedJobs()), 'nothing but the staff alert is queued');
        foreach (Queue::pushed(SendTicketNotification::class) as $job) {
            $this->assertStringNotContainsString($f['person']->email, serialize($job), 'no queued job carries the contact');
        }
    }

    public function test_a_successful_push_queues_nothing_at_all(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $admin = $this->admin();
        $this->assertNotSame([], Queue::pushedJobs(), 'positive control: the fake records jobs (staging queued some)');
        Queue::fake(); // count only what approval queues

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $admin->id);

        $this->assertSame('executed', $result->status);
        $this->assertSame(1, $this->pushes);
        Queue::assertNothingPushed();
    }

    // ── r2 fix: guards each with a killing test ──────────────────────────────────

    public function test_the_kill_switch_refuses_staging_with_zero_rows(): void
    {
        $f = $this->fixture();
        Setting::setValue('technician_kill_switch', '1');

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f)));

        $this->assertStringContainsString('kill-switch engaged; nothing was staged', $result['error'] ?? json_encode($result));
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    public function test_the_kill_switch_refuses_approval_with_nothing_created(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        Setting::setValue('technician_kill_switch', '1');

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('kill-switch is engaged', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
    }

    public function test_a_ticket_of_another_client_is_refused_at_staging_with_zero_rows(): void
    {
        $f = $this->fixture();
        $other = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($f, ['ticket_id' => $other['ticket']->id])));

        $this->assertStringContainsString('ticket_id is required and must belong to this client', $result['error'] ?? json_encode($result));
        $this->assertSame(0, TechnicianRun::count());
        $this->assertNothingWritten();
    }

    /** diff:10: a ticket moved to another client between staging and approval declines, nothing is created and the run is released. */
    public function test_a_ticket_moved_to_another_client_after_staging_is_refused_at_approval_with_nothing_created(): void
    {
        $f = $this->fixture();
        $other = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);
        $this->stripeOk();
        $run = $this->stage($f);

        // Positive control: before the move the ticket and the run agree on the client.
        $this->assertSame((int) $f['client']->id, (int) $f['ticket']->fresh()->client_id);
        $this->assertSame((int) $f['client']->id, (int) $run->client_id);

        Ticket::whereKey($f['ticket']->id)->update(['client_id' => $other['client']->id]);

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('no longer matches its ticket and client', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'the claim was released');
    }

    /** Mock the QBO push the portal path reaches; $id null means the push returns without recording an id. */
    private function qboPush(?string $id): void
    {
        $this->mock(\App\Services\Qbo\QboSyncService::class, function (MockInterface $m) use ($id): void {
            $m->shouldReceive('pushInvoiceToQbo')->once()->andReturnUsing(function (Invoice $invoice) use ($id): void {
                $this->pushes++;
                if ($id !== null) {
                    Invoice::whereKey($invoice->id)->update(['qbo_invoice_id' => $id]);
                }
            });
        });
        $this->mock(StripeSyncService::class, fn (MockInterface $m) => $m->shouldNotReceive('pushInvoiceToStripe'));
    }

    public function test_a_qbo_mapped_client_approved_is_pushed_to_qbo(): void
    {
        $f = $this->fixture(['stripe_customer_id' => null, 'qbo_customer_id' => 'qbo-synthetic-1']);
        $this->qboPush('qbo-inv-synthetic-1');
        $run = $this->stage($f);
        $this->assertStringContainsString('Billing backend: QuickBooks Online', $run->proposed_content);

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('executed', $result->status, (string) $result->message);
        $this->assertStringContainsString('It was pushed to QBO.', (string) $result->message);
        $this->assertStringNotContainsString('FAILED', (string) $result->message);
        $this->assertSame(1, $this->pushes);
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_qbo_push_that_records_no_qbo_invoice_id_reports_failed(): void
    {
        $f = $this->fixture(['stripe_customer_id' => null, 'qbo_customer_id' => 'qbo-synthetic-1']);
        $this->qboPush(null);
        $run = $this->stage($f);
        // A Stripe id on the row must not read as a QBO push (the outcome read is backend-specific).
        Invoice::created(fn (Invoice $i) => DB::table('invoices')->where('id', $i->id)->update(['stripe_invoice_id' => 'in_unrelated_synthetic']));

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $invoice = Invoice::sole();
        $this->assertSame('executed_with_fault', $result->status, (string) $result->message);
        $this->assertStringContainsString("Invoice {$invoice->invoice_number} was created", (string) $result->message);
        $this->assertStringContainsString('The push to QBO FAILED', (string) $result->message);
        $this->assertStringContainsString('not retried', (string) $result->message);
        $this->assertSame(1, $this->pushes);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
    }

    // ── r2 fix: the contact never reaches a pushed invoice (the card's delivery sentence) ──

    /** The real Stripe and QBO payload builders, driven through approval; the client wire is mocked and every payload captured. */
    public function test_neither_pushed_payload_carries_the_contact_name_or_email(): void
    {
        $captured = [];

        $this->mock(\App\Services\Stripe\StripeClient::class, function (MockInterface $m) use (&$captured): void {
            $m->shouldReceive('createInvoice')->once()->andReturnUsing(function (array $data) use (&$captured): array {
                $captured['stripe invoice'] = $data;

                return ['id' => 'in_synthetic_payload'];
            });
            $m->shouldReceive('createInvoiceItem')->andReturnUsing(function (array $data) use (&$captured): array {
                $captured['stripe item'] = $data;

                return [];
            });
            $m->shouldReceive('finalizeInvoice')->andReturn(['id' => 'in_synthetic_payload', 'tax' => 0, 'total' => 10000, 'hosted_invoice_url' => 'https://example.test/i']);
            $m->shouldNotReceive('sendInvoice');
        });
        $this->mock(\App\Services\Qbo\QboClient::class, function (MockInterface $m) use (&$captured): void {
            $m->shouldReceive('post')->once()->andReturnUsing(function (string $path, array $data) use (&$captured): array {
                $captured['qbo invoice'] = $data;

                return ['Invoice' => ['Id' => 'qbo-inv-payload', 'DocNumber' => 'X', 'TotalAmt' => 100]];
            });
        });

        $s = $this->fixture();
        $s['sku']->update(['stripe_product_id' => 'prod_synthetic_1', 'qbo_item_id' => 'qbo-item-synthetic-1']);
        $q = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => null, 'qbo_customer_id' => 'qbo-synthetic-1']);
        $q['sku']->update(['stripe_product_id' => 'prod_synthetic_2', 'qbo_item_id' => 'qbo-item-synthetic-2']);
        $token = $this->token();
        foreach ([$s, $q] as $f) {
            $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($this->stage($f, $token), $this->admin()->id);
            $this->assertSame('executed', $result->status, (string) $result->message);
        }

        $this->assertSame(['stripe invoice', 'stripe item', 'qbo invoice'], array_keys($captured), 'positive control: every payload was captured');
        $this->assertStringContainsString('Example Prepaid Block', json_encode($captured), 'positive control: the payloads carry the line text');
        $this->assertSame('cus_synthetic1', $captured['stripe invoice']['customer'], 'Stripe addresses its own customer record');
        $this->assertSame(['value' => 'qbo-synthetic-1'], $captured['qbo invoice']['CustomerRef'], 'QBO addresses its own customer record');
        $this->assertStringContainsString('Alex Example', (string) Invoice::first()->notes, 'positive control: the contact is recorded in the PSA');
        $wire = strtolower(json_encode($captured));
        foreach (['alex', 'example.test', 'alex@example', 'billemail', 'emailstatus', 'deliveryinfo'] as $needle) {
            $this->assertStringNotContainsString($needle, str_replace('https://example.test/i', '', $wire), "a pushed payload carries {$needle}");
        }
    }

    // ── diff:14: the same invoice staged on two tickets is flagged on the card ──

    public function test_a_second_ticket_staging_the_same_contract_shows_a_warning_on_its_card(): void
    {
        $f = $this->fixture();
        $first = $this->stage($f);
        $this->assertStringNotContainsString('WARNING', $first->proposed_content, 'positive control: a lone proposal carries no warning');
        $f2 = $f;
        $f2['ticket'] = Ticket::factory()->for($f['client'])->create(['subject' => 'Prepaid block request again', 'status' => TicketStatus::New->value]);

        $second = $this->stage($f2, $this->token(label: 'agentbot-2'));

        $this->assertNotSame($first->id, $second->id);
        $this->assertStringContainsString('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$first->id.' on ticket '.$f['ticket']->display_id.' (awaiting approval).', $second->proposed_content);

        // Once both are denied, a third ticket's card carries no warning: only proposals awaiting approval or being approved count.
        $first->deny();
        $second->deny();
        $f3 = $f;
        $f3['ticket'] = Ticket::factory()->for($f['client'])->create(['subject' => 'Prepaid block request third', 'status' => TicketStatus::New->value]);
        $third = $this->stage($f3, $this->token(label: 'agentbot-3'));
        $this->assertStringNotContainsString('WARNING', $third->proposed_content);
        $this->assertNothingWritten();
    }

    // ── #8980: approval refuses while another run for the same client and contract is live ──

    private function otherTicket(array $f, string $subject = 'Prepaid block request again'): array
    {
        $g = $f;
        $g['ticket'] = Ticket::factory()->for($f['client'])->create(['subject' => $subject, 'status' => TicketStatus::New->value]);

        return $g;
    }

    private function approveNow(TechnicianRun $run): \App\Services\Technician\TechnicianApprovalResult
    {
        return app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run->fresh(), $this->admin()->id);
    }

    private function assertDeclinedNaming(\App\Services\Technician\TechnicianApprovalResult $result, TechnicianRun $other, string $where, string $state): void
    {
        $message = (string) $result->message;
        $this->assertSame('gate_declined', $result->status, $message);
        $this->assertStringContainsString('Another prepaid-block invoice proposal for this contract exists: run #'.$other->id.' on '.$where.' ('.$state.')', $message);
        $this->assertStringContainsString('Nothing was created', $message);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function otherRunStates(): array
    {
        return [
            'awaiting approval, another ticket' => ['awaiting', false],
            'awaiting approval, same ticket' => ['awaiting', true],
            'being approved, another ticket' => ['executing', false],
            'being approved, same ticket' => ['executing', true],
            'approved after staging, another ticket' => ['done_after', false],
            'approved after staging, same ticket' => ['done_after', true],
        ];
    }

    /**
     * The other run is staged first; this run is staged second (on another ticket, or on the same
     * ticket with another quantity, which is a different content hash). Approving this run is
     * refused with nothing created and the refusal names the other run, in each state.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherRunStates')]
    public function test_approval_is_refused_while_another_run_for_the_contract_is_live_and_names_it(string $state, bool $sameTicket): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $other = $this->stage($f);
        if ($state !== 'awaiting') {
            // The other run's approval is in progress: claimed, not yet Done.
            DB::table('technician_runs')->where('id', $other->id)->update(['state' => TechnicianRunState::Executing->value, 'claimed_at' => now()]);
        }
        $g = $sameTicket ? $f : $this->otherTicket($f);
        $run = $this->stage($g, $this->token(label: 'agentbot-2'), ['quantity' => 2]);
        $this->assertNotSame($other->id, $run->id);
        $where = $sameTicket ? 'this ticket' : 'ticket '.$f['ticket']->display_id;
        $cardState = $state === 'awaiting' ? 'awaiting approval' : 'claimed by an approval that has not finished';
        $this->assertStringContainsString('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$other->id.' on '.$where.' ('.$cardState.')', $run->proposed_content);
        if ($state === 'done_after') {
            DB::table('technician_runs')->where('id', $other->id)->update(['state' => TechnicianRunState::Done->value]);
        }

        $result = $this->approveNow($run);

        $this->assertDeclinedNaming($result, $other, $where, match ($state) {
            'awaiting' => 'awaiting approval',
            'executing' => 'claimed by an approval that has not finished',
            'done_after' => 'approved after this proposal was staged',
        });
        if ($state === 'done_after') {
            $this->assertStringContainsString('this card is never approved', (string) $result->message);
        }
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'released, not spent');
        $this->assertSame('blocked', TechnicianActionLog::where('run_id', $run->id)->latest('id')->first()->result_status);
    }

    /** The earlier card learns of the later one: approving the FIRST run is refused while the second awaits. */
    public function test_approving_the_earlier_run_is_refused_while_a_later_one_awaits(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $first = $this->stage($f);
        $this->assertStringNotContainsString('WARNING', $first->proposed_content, 'positive control: a lone proposal carries no warning');
        $second = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $this->assertDeclinedNaming($this->approveNow($first), $second, 'ticket '.$second->ticket->display_id, 'awaiting approval');
        $this->assertNothingWritten();

        // Deny the unwanted one and the other is approved: one invoice.
        $this->assertTrue($second->fresh()->deny());
        $this->assertSame('executed', $this->approveNow($first)->status);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, $this->pushes);
    }

    /** A run approved BEFORE this card was staged is not a duplicate: a second block bought later is approved. */
    public function test_a_run_approved_before_this_card_was_staged_does_not_refuse_it(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $earlier = $this->stage($f);
        $this->assertSame('executed', $this->approveNow($earlier)->status);
        $this->assertSame(TechnicianRunState::Done, $earlier->fresh()->state);

        $later = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));
        $this->assertStringNotContainsString('WARNING', $later->proposed_content, 'a Done run is not named in the refusal warning');
        $this->assertStringContainsString('RECENTLY APPROVED (as of staging): a prepaid-block invoice for this contract was approved in the last 24 hours, from run #'.$earlier->id.' on ticket '.$earlier->ticket->display_id.' at ', $later->proposed_content, 'a Done run within the window is named in its own line (#9257)');

        $this->assertSame('executed', $this->approveNow($later)->status);
        $this->assertSame(2, Invoice::count());
    }

    /** @return array<string, array{0: string}> */
    public static function notDuplicates(): array
    {
        return [
            'another contract of the same client, another ticket' => ['other_contract'],
            'another contract of the same client, same ticket' => ['other_contract_same_ticket'],
            'another client with the same contract id in its run' => ['other_client'],
            'a denied run for the same contract' => ['denied'],
            'a withdrawn run for the same contract' => ['withdrawn'],
        ];
    }

    /**
     * Negatives, each with its own positive control: the other run is live and would refuse if it
     * counted. A run on another contract of the same client, or on another client, does not count;
     * nor does a denied or withdrawn run.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notDuplicates')]
    public function test_a_run_that_is_not_a_duplicate_does_not_refuse_approval(string $case): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $token2 = $this->token(label: 'agentbot-2');

        if ($case === 'other_client') {
            // A run of another client that names this contract: staged while the contract was
            // that client's, then the contract was moved here. Only the client filter tells it apart.
            $b = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);
            $b['contract'] = $f['contract'];
            DB::table('contracts')->where('id', $f['contract']->id)->update(['client_id' => $b['client']->id]);
            $other = $this->stage($b, $token2);
            DB::table('contracts')->where('id', $f['contract']->id)->update(['client_id' => $f['client']->id]);
            $this->assertSame((int) $f['contract']->id, (int) $other->proposed_meta['redacted_params']['contract_id'], 'positive control: the other run names this contract');
            $this->assertNotSame((int) $f['client']->id, (int) $other->client_id);
        } elseif (in_array($case, ['other_contract', 'other_contract_same_ticket'], true)) {
            $g = $case === 'other_contract' ? $this->otherTicket($f) : $f;
            $g['contract'] = Contract::create([
                'client_id' => $f['client']->id, 'name' => 'Example Second Agreement', 'type' => 'managed', 'status' => 'active',
                'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0, 'prepay_balance' => 0,
                'portal_prepay_sku_id' => $f['sku']->id,
            ]);
            $other = $this->stage($g, $token2);
            $this->assertSame((int) $f['client']->id, (int) $other->client_id, 'positive control: same client');
        } else {
            $other = $this->stage($this->otherTicket($f), $token2);
        }
        $this->assertSame(TechnicianRunState::AwaitingApproval, $other->fresh()->state, 'positive control: the other run is live');

        $run = $this->stage($f, $this->token(label: 'agentbot-3'), ['quantity' => 2]);
        match ($case) {
            'denied' => $this->assertTrue($other->fresh()->deny()),
            'withdrawn' => $this->assertTrue($other->fresh()->withdrawByDrafter(['withdrawn_by' => 'drafter'])),
            default => null,
        };

        $result = $this->approveNow($run);

        $this->assertSame('executed', $result->status, (string) $result->message);
        $this->assertSame(1, Invoice::count());
        $this->assertSame((int) $f['contract']->id, (int) Invoice::sole()->contract_id);
    }

    /** A denied run re-armed by staging again AFTER another run was approved is a new decision, so it is approved. */
    public function test_a_denied_run_re_armed_after_another_was_approved_is_approved(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $a = $this->stage($f);
        $b = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));
        $this->assertTrue($b->fresh()->deny());
        $this->assertSame('executed', $this->approveNow($a)->status);

        // b is re-armed by staging the same invoice on its ticket again (a denied run may be re-armed).
        $b2 = $this->stage(['ticket' => $b->ticket] + $f, $this->token(label: 'agentbot-3'));
        $this->assertSame($b->id, $b2->id, 'positive control: the denied run itself was re-armed');

        $this->assertSame('executed', $this->approveNow($b2)->status, 'a was approved before b2 was staged, so b2 is a new purchase');
        $this->assertSame(2, Invoice::count());
    }

    // ── the refusal's advice is right for the state of each run it names ──

    private const REFUSAL_HEAD = 'Another prepaid-block invoice proposal for this contract exists: ';

    private const TWICE = '. Approving this one as well could invoice the client twice. ';

    private function claim(TechnicianRun $run): void
    {
        DB::table('technician_runs')->where('id', $run->id)->update(['state' => TechnicianRunState::Executing->value, 'claimed_at' => now()]);
    }

    private static function claimedSentence(TechnicianRun $run): string
    {
        return 'The claimed proposal (run #'.$run->id.') cannot be denied or approved from the queue, and this card cannot be approved while run #'.$run->id.' is claimed.';
    }

    private function assertRefusedExactly(TechnicianRun $run, string $expected): string
    {
        $result = $this->approveNow($run);
        $this->assertSame('gate_declined', $result->status, (string) $result->message);
        $this->assertSame($expected, (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'released, not spent');

        return (string) $result->message;
    }

    /** (a) An awaiting duplicate: deny advice. */
    public function test_refusal_for_an_awaiting_duplicate_advises_deny(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $other = $this->stage($f);
        $run = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $this->assertRefusedExactly($run, self::REFUSAL_HEAD.'run #'.$other->id.' on ticket '.$f['ticket']->display_id.' (awaiting approval)'.self::TWICE
            .'Deny the proposal that is not wanted, then approve the one that is. Nothing was created.');
    }

    /** (b) A claimed (Executing) duplicate: no deny or release advice, and no claim about what clears it. */
    public function test_refusal_for_a_claimed_duplicate_gives_no_deny_or_release_advice(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $other = $this->stage($f);
        $this->claim($other);
        $run = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $message = $this->assertRefusedExactly($run, self::REFUSAL_HEAD.'run #'.$other->id.' on ticket '.$f['ticket']->display_id.' (claimed by an approval that has not finished)'.self::TWICE
            .self::claimedSentence($other).' Nothing was created.');
        $this->assertStringNotContainsStringIgnoringCase('deny', $message);
        $this->assertStringNotContainsStringIgnoringCase('release', $message);
        $this->assertStringNotContainsStringIgnoringCase('developer', $message);
        $this->assertFalse($other->fresh()->deny(), 'positive control: the app really cannot deny a claimed run');
    }

    /** (c) A duplicate Done after staging (not in done_run_ids): this card is never approved. */
    public function test_refusal_for_a_duplicate_approved_after_staging_says_never_approved(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $other = $this->stage($f);
        $run = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));
        DB::table('technician_runs')->where('id', $other->id)->update(['state' => TechnicianRunState::Done->value]);

        $this->assertRefusedExactly($run, self::REFUSAL_HEAD.'run #'.$other->id.' on ticket '.$f['ticket']->display_id.' (approved after this proposal was staged)'.self::TWICE
            .'One of them was approved after this card was staged, so this card is never approved: deny it, and stage again if a further invoice is wanted. Nothing was created.');
    }

    /** (d) Awaiting and claimed together: deny is advised for the awaiting run only. */
    public function test_refusal_naming_an_awaiting_and_a_claimed_duplicate_advises_each_rightly(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $awaiting = $this->stage($f);
        $g = $this->otherTicket($f, 'Prepaid block request claimed');
        $claimed = $this->stage($g, $this->token(label: 'agentbot-2'));
        $this->claim($claimed);
        $run = $this->stage($this->otherTicket($f, 'Prepaid block request third'), $this->token(label: 'agentbot-3'));

        $message = $this->assertRefusedExactly($run, self::REFUSAL_HEAD
            .'run #'.$awaiting->id.' on ticket '.$f['ticket']->display_id.' (awaiting approval); run #'.$claimed->id.' on ticket '.$g['ticket']->display_id.' (claimed by an approval that has not finished)'.self::TWICE
            .'Deny whichever of this card and run #'.$awaiting->id.' (awaiting approval) is not wanted. '.self::claimedSentence($claimed).' Nothing was created.');
        $this->assertStringNotContainsString('Deny the proposal that is not wanted, then approve', $message, 'no promise that denying lets the other be approved');

        // Denying the awaiting run, as advised, does not let this card through while the other is claimed.
        $this->assertTrue($awaiting->fresh()->deny());
        $this->assertRefusedExactly($run, self::REFUSAL_HEAD.'run #'.$claimed->id.' on ticket '.$g['ticket']->display_id.' (claimed by an approval that has not finished)'.self::TWICE
            .self::claimedSentence($claimed).' Nothing was created.');
    }

    /** (f) Two claimed duplicates: the plural arm, pinned whole, names both runs. */
    public function test_refusal_naming_two_claimed_duplicates_pins_the_plural_arm(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $first = $this->stage($f);
        $this->claim($first);
        $g = $this->otherTicket($f, 'Prepaid block request claimed second');
        $second = $this->stage($g, $this->token(label: 'agentbot-2'));
        $this->claim($second);
        $run = $this->stage($this->otherTicket($f, 'Prepaid block request third'), $this->token(label: 'agentbot-3'));

        $both = 'run #'.$first->id.', run #'.$second->id;
        $message = $this->assertRefusedExactly($run, self::REFUSAL_HEAD
            .'run #'.$first->id.' on ticket '.$f['ticket']->display_id.' (claimed by an approval that has not finished); run #'.$second->id.' on ticket '.$g['ticket']->display_id.' (claimed by an approval that has not finished)'.self::TWICE
            .'The claimed proposals ('.$both.') cannot be denied or approved from the queue, and this card cannot be approved while any of '.$both.' is claimed. Nothing was created.');
        $this->assertStringNotContainsStringIgnoringCase('deny', $message);
        $this->assertStringNotContainsStringIgnoringCase('release', $message);
        $this->assertStringNotContainsStringIgnoringCase('developer', $message);
    }

    /** (e) The staging WARNING for a claimed duplicate does not advise deny for it. */
    public function test_staging_warning_for_a_claimed_duplicate_gives_no_deny_advice_for_it(): void
    {
        $f = $this->fixture();
        $other = $this->stage($f);
        $this->claim($other);
        $run = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $warning = collect(explode("\n", $run->proposed_content))->first(fn (string $l): bool => str_starts_with($l, 'WARNING'));
        $this->assertSame('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$other->id.' on ticket '.$f['ticket']->display_id.' (claimed by an approval that has not finished). '
            .'Approval of this card is refused while another proposal for this contract is awaiting approval or being approved, or once one is approved after this card was staged. '
            .self::claimedSentence($other), $warning);
        $this->assertStringNotContainsStringIgnoringCase('deny', $warning);
        $this->assertStringNotContainsStringIgnoringCase('release', $warning);
        $this->assertNothingWritten();
    }

    /** (e, mixed) The staging WARNING naming an awaiting and a claimed run advises deny for the awaiting one only. */
    public function test_staging_warning_naming_an_awaiting_and_a_claimed_duplicate_advises_each_rightly(): void
    {
        $f = $this->fixture();
        $awaiting = $this->stage($f);
        $g = $this->otherTicket($f, 'Prepaid block request claimed');
        $claimed = $this->stage($g, $this->token(label: 'agentbot-2'));
        $this->claim($claimed);
        $run = $this->stage($this->otherTicket($f, 'Prepaid block request third'), $this->token(label: 'agentbot-3'));

        $warning = collect(explode("\n", $run->proposed_content))->first(fn (string $l): bool => str_starts_with($l, 'WARNING'));
        $this->assertSame('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$awaiting->id.' on ticket '.$f['ticket']->display_id.' (awaiting approval); run #'.$claimed->id.' on ticket '.$g['ticket']->display_id.' (claimed by an approval that has not finished). '
            .'Approval of this card is refused while another proposal for this contract is awaiting approval or being approved, or once one is approved after this card was staged. '
            .'Deny whichever of this card and run #'.$awaiting->id.' (awaiting approval) is not wanted. '.self::claimedSentence($claimed), $warning);
        $this->assertNothingWritten();
    }

    // ── #8959: a throw before pushToBillingBackend's own try still alerts staff, once ──

    /** @return array<string, array{0: string, 1: string}> */
    public static function pushThrowsBeforeTry(): array
    {
        return [
            'client soft-deleted between commit and push (null client)' => ['client_gone', 'ErrorException'],
            'invoice row removed between commit and push (null fresh())' => ['invoice_gone', 'TypeError'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pushThrowsBeforeTry')]
    public function test_a_throw_before_the_push_try_queues_the_push_failure_alert_once_and_reports_failed(string $arm, string $exception): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        $admin = $this->admin();
        // After the invoice and Done commit, before the push reads them.
        Invoice::created(function (Invoice $invoice) use ($arm, $f): void {
            DB::afterCommit(fn () => $arm === 'client_gone'
                ? $f['client']->fresh()->delete()
                : DB::table('invoices')->where('id', $invoice->id)->delete());
        });
        Queue::fake(); // count only what approval queues

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $admin->id);

        $this->assertSame('executed_with_fault', $result->status, (string) $result->message);
        $this->assertStringContainsString('The push to Stripe FAILED ('.$exception.')', (string) $result->message);
        $this->assertSame(0, $this->pushes, 'the push never reached Stripe');
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
        $this->assertSame($arm === 'client_gone' ? 1 : 0, Invoice::count(), 'positive control: the arm happened');
        $expected = User::query()->where('is_active', true)->whereNotNull('email')->get()
            ->filter(fn (User $u) => $u->wantsNotification(NotificationEventType::InvoicePushFailed))
            ->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertContains($admin->id, $expected, 'positive control: the approving admin is opted in');
        $this->assertSame($expected, $this->pushFailedRecipients(), 'the push-failure alert is queued exactly once per opted-in staff user');
    }

    // ── #8980 item 4: which client comparison declines a moved run ──

    /** @return array<string, array{0: string, 1: bool}> */
    public static function movedRecords(): array
    {
        $cases = [];
        foreach (['other client created after' => false, 'other client created before' => true] as $order => $otherFirst) {
            $cases["nothing moved (positive control), {$order}"] = ['none', $otherFirst];
            $cases["the ticket moved, {$order}"] = ['ticket', $otherFirst];
            $cases["the run moved, {$order}"] = ['run', $otherFirst];
            $cases["the contract moved, {$order}"] = ['contract', $otherFirst];
            $cases["the contact moved, {$order}"] = ['contact', $otherFirst];
        }

        return $cases;
    }

    /**
     * One record at a time moves to another client after staging; the refusal says which. Run with
     * the other client's id both above and below this client's, so a < or > in place of a != dies.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('movedRecords')]
    public function test_a_record_moved_to_another_client_after_staging_declines_at_its_own_comparison(string $moved, bool $otherFirst): void
    {
        $other = $otherFirst ? $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']) : null;
        $f = $this->fixture();
        $other ??= $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);
        $this->assertSame($otherFirst, $other['client']->id < $f['client']->id, 'positive control: the id order is the one named');
        $this->stripeOk();
        $run = $this->stage($f);
        $to = $other['client']->id;
        match ($moved) {
            'none' => null,
            'ticket' => Ticket::whereKey($f['ticket']->id)->update(['client_id' => $to]),
            'run' => DB::table('technician_runs')->where('id', $run->id)->update(['client_id' => $to]),
            'contract' => DB::table('contracts')->where('id', $f['contract']->id)->update(['client_id' => $to]),
            'contact' => DB::table('people')->where('id', $f['person']->id)->update(['client_id' => $to]),
        };

        $result = $this->approveNow($run);

        if ($moved === 'none') {
            $this->assertSame('executed', $result->status, (string) $result->message);
            $this->assertSame(1, Invoice::count());

            return;
        }
        $this->assertSame('gate_declined', $result->status, $moved);
        $this->assertStringContainsString(match ($moved) {
            'ticket' => '(its ticket is now on another client)',
            'run' => '(the run is now on another client)',
            'contract' => 'contract_id is required and must be a contract of this client.',
            'contact' => 'person_id is required and must be a contact of this contract\'s client.',
        }, (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertNothingWritten();
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'the claim was released');
    }

    // ── #9257: a card staged after another approval for the contract names it, and is still approvable ──

    /** The information line on a card, or null when the card has none. */
    private static function recentLine(TechnicianRun $run): ?string
    {
        return collect(explode("\n", (string) $run->proposed_content))->first(fn (string $l): bool => str_starts_with($l, 'RECENTLY APPROVED'));
    }

    /** The line exactly as a card names ONE recently approved run. */
    private static function expectedRecentLine(TechnicianRun $done, string $where, Carbon $at): string
    {
        return 'RECENTLY APPROVED (as of staging): a prepaid-block invoice for this contract was approved in the last 24 hours, from run #'.$done->id.' on '.$where.' at '.$at->copy()->utc()->format('Y-m-d H:i:s').' UTC.'
            .' Approval of this card is not refused for that: if this card is approved, a further invoice is created. Deny this card if that invoice already covers what was asked.';
    }

    /** Mark a staged run Done at a given time, as an approval would leave it (state and updated_at). */
    private function markDoneAt(TechnicianRun $run, Carbon $at): void
    {
        DB::table('technician_runs')->where('id', $run->id)->update(['state' => TechnicianRunState::Done->value, 'updated_at' => $at->copy()->utc()->format('Y-m-d H:i:s')]);
    }

    /**
     * The #9257 scenario: run 1 is approved (invoice 1, Done), then card 2 for the same contract is
     * staged a few minutes later. Card 2 names run 1 in its own line, carries no refusal WARNING, and
     * is still approved: two invoices, as before.
     */
    public function test_a_card_staged_soon_after_an_approval_names_it_and_is_still_approved(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $approvedAt = Carbon::parse('2026-03-10 14:00:05', 'UTC');
        Carbon::setTestNow($approvedAt);
        $first = $this->stage($f);
        $this->assertSame('executed', $this->approveNow($first)->status);
        $this->assertSame(TechnicianRunState::Done, $first->fresh()->state);
        $this->assertNull(self::recentLine($first->fresh()), 'positive control: a card staged with no earlier approval has no such line');

        Carbon::setTestNow($approvedAt->copy()->addMinutes(3));
        $second = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $this->assertSame(self::expectedRecentLine($first, 'ticket '.$f['ticket']->display_id, $approvedAt), self::recentLine($second));
        $this->assertStringNotContainsString('WARNING', (string) $second->proposed_content, 'the refusal warning is not used for a Done run');

        $result = $this->approveNow($second);
        $this->assertSame('executed', $result->status, (string) $result->message);
        $this->assertSame(2, Invoice::count());
        $this->assertSame(2, $this->pushes);
        Carbon::setTestNow();
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function windowEdges(): array
    {
        $window = StaffPrepayInvoiceToolExecutor::RECENT_DONE_WINDOW_MINUTES * 60;

        return [
            'Done this second' => [0, true],
            'Done exactly the window ago' => [$window, true],
            'Done one second outside the window' => [$window + 1, false],
            'Done a day outside the window' => [$window + 86400, false],
        ];
    }

    /** The window's two edges, at the stored one-second resolution, with time pinned. */
    #[\PHPUnit\Framework\Attributes\DataProvider('windowEdges')]
    public function test_a_done_run_is_named_only_inside_the_window(int $secondsAgo, bool $named): void
    {
        $now = Carbon::parse('2026-03-10 14:00:00', 'UTC');
        Carbon::setTestNow($now);
        $f = $this->fixture();
        $done = $this->stage($f);
        $doneAt = $now->copy()->subSeconds($secondsAgo);
        $this->markDoneAt($done, $doneAt);

        $run = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));

        $this->assertSame($named ? self::expectedRecentLine($done, 'ticket '.$f['ticket']->display_id, $doneAt) : null, self::recentLine($run));
        $this->assertStringNotContainsString('WARNING', (string) $run->proposed_content);
        $this->assertNothingWritten();
        Carbon::setTestNow();
    }

    /** @return array<string, array{0: string}> */
    public static function recentDoneScope(): array
    {
        return [
            'same client and contract, another ticket (positive control)' => ['same'],
            'same client and contract, same ticket (positive control)' => ['same_ticket'],
            'another contract of the same client' => ['other_contract'],
            'another client with the same contract id in its run' => ['other_client'],
        ];
    }

    /** Only a Done run for the same client and contract is named; each case is Done inside the window. */
    #[\PHPUnit\Framework\Attributes\DataProvider('recentDoneScope')]
    public function test_only_a_recent_done_run_for_the_same_client_and_contract_is_named(string $case): void
    {
        $now = Carbon::parse('2026-03-10 14:00:00', 'UTC');
        Carbon::setTestNow($now);
        $f = $this->fixture();
        $token2 = $this->token(label: 'agentbot-2');
        if ($case === 'other_client') {
            $b = $this->fixture(['name' => 'Other Example LLC', 'stripe_customer_id' => 'cus_synthetic2']);
            $b['contract'] = $f['contract'];
            DB::table('contracts')->where('id', $f['contract']->id)->update(['client_id' => $b['client']->id]);
            $done = $this->stage($b, $token2);
            DB::table('contracts')->where('id', $f['contract']->id)->update(['client_id' => $f['client']->id]);
            $this->assertSame((int) $f['contract']->id, (int) $done->proposed_meta['redacted_params']['contract_id'], 'positive control: the run names this contract');
        } elseif ($case === 'other_contract') {
            $g = $this->otherTicket($f);
            $g['contract'] = Contract::create([
                'client_id' => $f['client']->id, 'name' => 'Example Second Agreement', 'type' => 'managed', 'status' => 'active',
                'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0, 'prepay_balance' => 0,
                'portal_prepay_sku_id' => $f['sku']->id,
            ]);
            $done = $this->stage($g, $token2);
        } else {
            $done = $this->stage($case === 'same_ticket' ? $f : $this->otherTicket($f), $token2);
        }
        $doneAt = $now->copy()->subMinutes(5);
        $this->markDoneAt($done, $doneAt);

        $run = $this->stage($f, $this->token(label: 'agentbot-3'), ['quantity' => 2]);

        $expected = match ($case) {
            'same' => self::expectedRecentLine($done, 'ticket '.$done->ticket->display_id, $doneAt),
            'same_ticket' => self::expectedRecentLine($done, 'this ticket', $doneAt),
            default => null,
        };
        $this->assertSame($expected, self::recentLine($run));
        Carbon::setTestNow();
    }

    /** Two recent approvals are both named, in run order, in the plural form of the line. */
    public function test_two_recent_done_runs_are_both_named(): void
    {
        $now = Carbon::parse('2026-03-10 14:00:00', 'UTC');
        Carbon::setTestNow($now);
        $f = $this->fixture();
        $a = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));
        $b = $this->stage($this->otherTicket($f, 'Prepaid block request third'), $this->token(label: 'agentbot-3'));
        $this->markDoneAt($a, $now->copy()->subMinutes(30));
        $this->markDoneAt($b, $now->copy()->subMinutes(2));

        $run = $this->stage($f);

        $this->assertSame('RECENTLY APPROVED (as of staging): prepaid-block invoices for this contract were approved in the last 24 hours, from run #'.$a->id.' on ticket '.$a->ticket->display_id.' at 2026-03-10 13:30:00 UTC; run #'.$b->id.' on ticket '.$b->ticket->display_id.' at 2026-03-10 13:58:00 UTC.'
            .' Approval of this card is not refused for that: if this card is approved, a further invoice is created. Deny this card if those invoices already cover what was asked.', self::recentLine($run));
        Carbon::setTestNow();
    }

    /**
     * A card staged while one proposal for the contract awaits approval and another was approved
     * minutes ago carries both lines: the WARNING names the awaiting run only, and the RECENTLY
     * APPROVED line names the Done run only.
     */
    public function test_a_card_with_an_awaiting_and_a_recent_done_run_carries_both_lines(): void
    {
        $now = Carbon::parse('2026-03-10 14:00:00', 'UTC');
        Carbon::setTestNow($now);
        $f = $this->fixture();
        $g = $this->otherTicket($f);
        $awaiting = $this->stage($g, $this->token(label: 'agentbot-2'));
        $h = $this->otherTicket($f, 'Prepaid block request third');
        $done = $this->stage($h, $this->token(label: 'agentbot-3'));
        $doneAt = $now->copy()->subMinutes(5);
        $this->markDoneAt($done, $doneAt);

        $run = $this->stage($f);

        $warning = collect(explode("\n", (string) $run->proposed_content))->first(fn (string $l): bool => str_starts_with($l, 'WARNING'));
        $this->assertSame('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$awaiting->id.' on ticket '.$g['ticket']->display_id.' (awaiting approval). '
            .'Approval of this card is refused while another proposal for this contract is awaiting approval or being approved, or once one is approved after this card was staged; deny the one that is not wanted.', $warning);
        $this->assertSame(self::expectedRecentLine($done, 'ticket '.$h['ticket']->display_id, $doneAt), self::recentLine($run));
        $this->assertNothingWritten();
        Carbon::setTestNow();
    }

    /** done_run_ids is the same list as before: every Done run for the contract, inside the window or not. */
    public function test_done_run_ids_still_lists_every_done_run_for_the_contract(): void
    {
        $now = Carbon::parse('2026-03-10 14:00:00', 'UTC');
        Carbon::setTestNow($now);
        $f = $this->fixture();
        $recent = $this->stage($this->otherTicket($f), $this->token(label: 'agentbot-2'));
        $old = $this->stage($this->otherTicket($f, 'Prepaid block request third'), $this->token(label: 'agentbot-3'));
        $this->markDoneAt($recent, $now->copy()->subMinutes(1));
        $this->markDoneAt($old, $now->copy()->subDays(30));

        $run = $this->stage($f);

        $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($run->proposed_meta['encrypted_payload']), true);
        $this->assertSame([(int) $recent->id, (int) $old->id], $payload['done_run_ids']);
        Carbon::setTestNow();
    }
}
