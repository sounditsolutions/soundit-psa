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

    public function test_an_immediate_call_is_refused_and_nothing_is_created(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        // Even a stored `:immediate` entry cannot open an immediate lane; the call stages or refuses.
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

    public function test_approval_is_refused_when_the_staging_token_lost_its_grant_or_ai_actor(): void
    {
        $f = $this->fixture();
        $this->stripeOk();
        $run = $this->stage($f);
        McpToken::where('label', 'agentbot')->sole()->forceFill(['ai_actor' => false])->save();

        $result = app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $this->admin()->id);

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('ai_actor', (string) $result->message);
        $this->assertNothingWritten();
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
        $delivery = 'What the client receives: on approval this invoice is pushed to Stripe (the client&#039;s Stripe customer), and the PSA sends no email to the contact; if the push fails, staff get the usual push-failure alert.';
        $this->assertStringContainsString($delivery, $html);
        $this->assertLessThan(strpos($html, 'action="'.route('cockpit.approve', $run).'"'), strpos($html, $delivery), 'the delivery sentence renders above the approve button');
        // No tool text promises a send: the only "send" allowed is the negative "sends no email".
        $texts = strtolower(implode(' ', array_column(StaffPrepayInvoiceToolExecutor::definitions(), 'description')).' '.\App\Support\StagedActionLabels::humanLabel(StaffPrepayInvoiceToolExecutor::STAGED_TOOL).' '.$run->proposed_content);
        $this->assertSame(0, preg_match(self::SEND_WORDING, $texts), 'a tool text says send');
        foreach ([
            'Client: Example Studio Co. (#'.$f['client']->id.')',
            'Contact: Alex Example (#'.$f['person']->id.')',
            'Contact email: alex@example.test',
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

        foreach ($messages as $arm => $message) {
            $this->assertNotSame('', $message, $arm);
            $this->assertSame(0, preg_match(self::SEND_WORDING, strtolower($message)), "the {$arm} result says send: {$message}");
        }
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
}
