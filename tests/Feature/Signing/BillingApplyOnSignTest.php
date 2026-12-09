<?php

namespace Tests\Feature\Signing;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * S3a apply-on-sign (card rules A-H, changes 1-4, Option A). Synthetic data only.
 */
class BillingApplyOnSignTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    private AgreementTemplate $template;

    private RecurringInvoiceProfile $profile;

    private RecurringInvoiceProfileLine $fixedLine;

    private RecurringInvoiceProfileLine $meteredLine;

    private User $admin;

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 18:00:00', 'UTC'));
        config(['signing.enabled' => true]);
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->contract = Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example agreement',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
        $this->profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract->id, 'name' => 'Example profile', 'is_active' => true,
            'next_run_date' => '2027-01-01', 'last_run_date' => '2026-12-01',
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
        ]);
        $this->fixedLine = $this->profile->lines()->create([
            'description' => 'Example managed support', 'unit_price' => '125.00', 'unit_cost_override' => '43.21',
            'quantity_type' => 'fixed', 'fixed_quantity' => '1.00', 'is_taxable' => true, 'sort_order' => 0,
        ]);
        $this->meteredLine = $this->profile->lines()->create([
            'description' => 'Example endpoint care', 'unit_price' => '10.00', 'prepaid_time_override' => 15,
            'quantity_type' => 'per_workstation', 'fixed_quantity' => '7.00', 'is_taxable' => true, 'sort_order' => 1,
        ]);
        $this->contract->lines()->create([
            'version' => 1, 'source' => 'example', 'source_profile_line_id' => $this->fixedLine->id,
            'description' => 'Example managed support', 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00',
            'unit_price' => '150.00', 'is_taxable' => false, 'sort_order' => 0,
        ]);
        $this->contract->lines()->create([
            'version' => 1, 'source' => 'example', 'description' => 'Example endpoint care',
            'quantity_type' => 'per_workstation', 'fixed_quantity' => '3.00', 'unit_price' => '12.00',
            'pricing_tiers' => [['up_to' => 10, 'unit_price' => 12.0], ['up_to' => null, 'unit_price' => 9.0]],
            'is_taxable' => false, 'sort_order' => 1,
        ]);
        $this->template = AgreementTemplate::create([
            'name' => 'Example template', 'contract_type' => 'breakfix', 'kind' => 'agreement',
            'body' => '<h1>DRAFT — Agreement</h1>{{lines_table}}', 'is_active' => true,
            'requires_countersign' => false, 'signing_steps' => 1, 'apply_billing_on_sign' => true,
        ]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
        $this->mock(\App\Services\EmailService::class)->shouldReceive('sendNew')->andReturnUsing(function ($to, $subject, $body) {
            preg_match('~/sign/([A-Za-z0-9]{48})~', $body, $matches);
            $this->token = $matches[1];

            return new \App\Models\Email;
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): SigningService
    {
        return app(SigningService::class);
    }

    private function generate(?AgreementTemplate $template = null): SignableDocument
    {
        return $this->service()->generate($this->contract, $template ?? $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
    }

    private function sent(?AgreementTemplate $template = null): SignableDocument
    {
        $document = $this->generate($template);
        $this->actingAs($this->admin);
        $this->service()->send($document);

        return $document->fresh();
    }

    /** Generate, send and client-sign (FINAL when the template needs no countersign). */
    private function signed(?callable $beforeSign = null): SignableDocument
    {
        $document = $this->sent();
        if ($beforeSign) {
            $beforeSign($document);
        }
        $this->service()->sign($this->token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Synthetic agent');

        return $document->fresh();
    }

    private function lines(): array
    {
        return DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function actions(?string $action = null): array
    {
        return ContractActivity::query()->orderBy('id')->when($action, fn ($q) => $q->where('action', $action))->get()
            ->map(fn ($row) => [$row->action, $row->changes, $row->user_id])->all();
    }

    private function refusalReason(): ?string
    {
        $row = ContractActivity::where('action', BillingApplyOnSign::REFUSED)->orderByDesc('id')->first();

        return $row?->changes['reason'];
    }

    /** Sign with the setup changed by $change, and prove the named refusal wrote nothing to billing. */
    private function assertRefused(string $reason, callable $change): SignableDocument
    {
        $linesBefore = null;
        $document = $this->signed(function (SignableDocument $document) use ($change, &$linesBefore) {
            $change($document);
            $linesBefore = $this->lines();
        });
        $this->assertSame($reason, $this->refusalReason());
        $this->assertSame($linesBefore, $this->lines(), 'A refusal writes no billing line');
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
        $this->assertTrue($document->isFinal(), 'The signature stands');

        return $document;
    }

    public function test_client_signature_applies_frozen_lines_in_place_with_one_record(): void
    {
        $before = $this->lines();
        $document = $this->signed();
        $this->assertSame('signed', $document->status);
        $after = $this->lines();
        $this->assertSame(array_column($before, 'id'), array_column($after, 'id'), 'UPDATE in place: no line deleted or added');
        [$fixed, $metered] = $after;
        $this->assertSame('150.00', number_format((float) $fixed['unit_price'], 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $fixed['fixed_quantity'], 2, '.', ''));
        $this->assertSame(0, (int) $fixed['is_taxable']);
        $this->assertSame('43.21', number_format((float) $fixed['unit_cost_override'], 2, '.', ''), 'unit_cost_override never touched');
        $this->assertSame('12.00', number_format((float) $metered['unit_price'], 2, '.', ''));
        $this->assertSame('7.00', number_format((float) $metered['fixed_quantity'], 2, '.', ''), 'A metered quantity is never written');
        $this->assertSame([['up_to' => 10, 'unit_price' => 12], ['up_to' => null, 'unit_price' => 9]], json_decode($metered['pricing_tiers'], true));
        $this->assertSame(15, (int) $metered['prepaid_time_override']);
        $this->assertSame(1, (int) $metered['sort_order']);
        $records = ContractActivity::where('action', BillingApplyOnSign::APPLIED)->get();
        $this->assertCount(1, $records);
        $record = $records->first();
        $this->assertNull($record->user_id, 'A client signature acts as the system');
        $this->assertSame($document->id, $record->changes['document_id']);
        $this->assertSame($document->version, $record->changes['document_version']);
        $this->assertSame($this->contract->client_id, $record->changes['client_id']);
        $this->assertSame($this->profile->id, $record->changes['profile_id']);
        $this->assertEquals($before, $record->changes['before']);
        $this->assertEquals($after, $record->changes['after']);
        $this->assertNull($this->refusalReason());
    }

    public function test_metered_line_fixed_quantity_is_not_written_even_when_frozen_differs(): void
    {
        $this->signed();
        $this->assertSame('7.00', number_format((float) $this->meteredLine->fresh()->fixed_quantity, 2, '.', ''));
        $this->assertSame('12.00', $this->meteredLine->fresh()->unit_price);
    }

    public function test_countersign_applies_with_the_countersigning_user_and_client_sign_alone_does_not(): void
    {
        $this->template->update(['requires_countersign' => true]);
        $before = $this->lines();
        $document = $this->signed();
        $this->assertFalse($document->isFinal());
        $this->assertSame($before, $this->lines(), 'Not FINAL: nothing applies');
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
        $this->service()->countersign($document, $this->admin, '127.0.0.1', 'Synthetic agent');
        $record = ContractActivity::where('action', BillingApplyOnSign::APPLIED)->sole();
        $this->assertSame($this->admin->id, $record->user_id);
        $this->assertSame('150.00', $this->fixedLine->fresh()->unit_price);
    }

    public function test_replay_is_a_noop_decided_from_the_record(): void
    {
        $document = $this->signed();
        DB::table('recurring_invoice_profile_lines')->where('id', $this->fixedLine->id)->update(['unit_price' => '99.00']);
        $lines = $this->lines();
        $this->assertSame('replayed', app(BillingApplyOnSign::class)->afterFinal($document, null));
        $this->assertSame($lines, $this->lines());
        $this->assertCount(1, $this->actions(BillingApplyOnSign::APPLIED));
        $this->assertSame([], $this->actions(BillingApplyOnSign::REFUSED));
    }

    public function test_template_switch_off_writes_nothing(): void
    {
        $this->template->update(['apply_billing_on_sign' => false]);
        $before = $this->lines();
        $this->signed();
        $this->assertSame($before, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
        $this->assertSame([], $this->actions(BillingApplyOnSign::REFUSED));
    }

    public function test_signing_disabled_writes_nothing(): void
    {
        $document = $this->signed(fn () => $this->template->update(['apply_billing_on_sign' => false]));
        $this->template->update(['apply_billing_on_sign' => true]);
        config(['signing.enabled' => false]);
        $before = $this->lines();
        $this->assertSame('skipped', app(BillingApplyOnSign::class)->afterFinal($document, null));
        $this->assertSame($before, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
    }

    public function test_not_final_document_never_applies(): void
    {
        $document = $this->signed(fn () => $this->template->update(['apply_billing_on_sign' => false]));
        $this->template->update(['apply_billing_on_sign' => true]);
        DB::table('signable_documents')->where('id', $document->id)->update(['status' => 'viewed']);
        $before = $this->lines();
        $this->assertSame('skipped', app(BillingApplyOnSign::class)->afterFinal($document->fresh(), null));
        $this->assertSame($before, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
        $this->assertSame([], $this->actions(BillingApplyOnSign::REFUSED));
    }

    public function test_record_write_failure_rolls_back_every_line_update(): void
    {
        ContractActivity::creating(function (ContractActivity $row) {
            if ($row->action === BillingApplyOnSign::APPLIED) {
                throw new RuntimeException('synthetic_record_failure');
            }
        });
        $before = null;
        $document = $this->signed(function () use (&$before) {
            $before = $this->lines();
        });
        $this->assertSame($before, $this->lines(), 'Line updates and the record commit together or not at all');
        $this->assertSame('apply_error', $this->refusalReason());
        $this->assertSame('signed', $document->status);
    }

    public function test_proposal_acceptance_never_applies(): void
    {
        $proposal = AgreementTemplate::create([
            'name' => 'Example proposal', 'contract_type' => 'breakfix', 'kind' => 'proposal',
            'body' => '<h1>DRAFT — Proposal</h1>{{lines_table}}', 'is_active' => true,
            'requires_countersign' => false, 'signing_steps' => 1, 'apply_billing_on_sign' => true,
        ]);
        $document = $this->sent($proposal);
        $before = $this->lines();
        $this->service()->accept($this->token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Synthetic agent');
        $this->assertTrue($document->fresh()->isFinal());
        $this->assertSame('skipped', app(BillingApplyOnSign::class)->afterFinal($document->fresh(), null));
        $this->assertSame($before, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
        $this->assertSame([], $this->actions(BillingApplyOnSign::REFUSED));
    }

    public function test_send_writes_one_signing_sent_row_with_the_client_and_sender(): void
    {
        $document = $this->sent();
        $this->assertSame([[BillingApplyOnSign::SENT, ['document_id' => $document->id, 'client_id' => $this->contract->client_id], $this->admin->id]], $this->actions());
        $this->assertSame('sent', $document->status);
    }

    public function test_signing_sent_row_failure_leaves_the_document_unsent(): void
    {
        $document = $this->generate();
        ContractActivity::creating(function (ContractActivity $row) {
            if ($row->action === BillingApplyOnSign::SENT) {
                throw new RuntimeException('synthetic_activity_failure');
            }
        });
        $this->actingAs($this->admin);
        try {
            $this->service()->send($document);
            $this->fail('Send accepted without its signing_sent row');
        } catch (RuntimeException $error) {
            $this->assertSame('synthetic_activity_failure', $error->getMessage());
        }
        $document->refresh();
        $this->assertSame('draft', $document->status);
        $this->assertNull($document->sent_at);
        $this->assertNull($document->token_hash);
        $this->assertSame([], $this->actions());
    }

    public function test_refuses_client_at_send_unknown_when_no_row(): void
    {
        $this->assertRefused('client_at_send_unknown', fn (SignableDocument $d) => ContractActivity::where('action', BillingApplyOnSign::SENT)->delete());
    }

    public function test_refuses_client_at_send_unknown_when_two_rows(): void
    {
        $this->assertRefused('client_at_send_unknown', fn (SignableDocument $d) => ContractActivity::create([
            'contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::SENT,
            'changes' => ['document_id' => $d->id, 'client_id' => $this->contract->client_id], 'created_at' => now(),
        ]));
    }

    public function test_refuses_client_changed_since_send(): void
    {
        $this->assertRefused('client_changed_since_send', fn () => DB::table('contracts')->where('id', $this->contract->id)
            ->update(['client_id' => Client::factory()->create()->id]));
    }

    public function test_refuses_rendered_lines_hash_mismatch(): void
    {
        $this->assertRefused('rendered_lines_hash_mismatch', function (SignableDocument $d) {
            $lines = $d->rendered_lines;
            $lines[0]['unit_price'] = '1.00';
            DB::table('signable_documents')->where('id', $d->id)->update(['rendered_lines' => json_encode($lines)]);
        });
        $this->assertSame('125.00', $this->fixedLine->fresh()->unit_price);
    }

    public function test_refuses_multiple_final_documents(): void
    {
        $this->assertRefused('multiple_final_documents', function (SignableDocument $d) {
            $row = (array) DB::table('signable_documents')->where('id', $d->id)->first();
            unset($row['id']);
            DB::table('signable_documents')->insert(['version' => 99, 'status' => 'countersigned', 'token_hash' => null] + $row);
        });
    }

    public function test_refuses_no_profile(): void
    {
        $this->assertRefused('profile_count', fn () => RecurringInvoiceProfile::query()->delete());
    }

    public function test_refuses_two_profiles(): void
    {
        $this->assertRefused('profile_count', fn () => RecurringInvoiceProfile::create([
            'contract_id' => $this->contract->id, 'name' => 'Second profile', 'is_active' => false,
            'next_run_date' => '2027-01-01', 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
        ]));
    }

    public function test_refuses_inactive_profile(): void
    {
        $this->assertRefused('profile_inactive', fn () => $this->profile->update(['is_active' => false]));
    }

    public function test_refuses_invoiced_since_sent(): void
    {
        $this->assertRefused('invoiced_since_sent', fn () => $this->profile->update(['last_run_date' => '2026-12-15']));
    }

    public function test_applies_when_last_run_is_the_day_before_send(): void
    {
        $this->profile->update(['last_run_date' => '2026-12-14']);
        $this->signed();
        $this->assertCount(1, $this->actions(BillingApplyOnSign::APPLIED));
    }

    public function test_refuses_paired_line_identity_changed(): void
    {
        $this->assertRefused('paired_line_identity_changed', fn () => $this->fixedLine->update(['quantity_type' => 'per_server']));
    }

    public function test_refuses_paired_line_sku_changed(): void
    {
        $sku = \App\Models\Sku::create(['name' => 'Example SKU', 'sku_code' => 'EX-S3A', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $this->assertRefused('paired_line_identity_changed', fn () => $this->fixedLine->update(['sku_id' => $sku->id]));
    }

    public function test_refuses_ambiguous_pairing_and_never_picks_the_first(): void
    {
        $this->assertRefused('ambiguous_pairing', fn () => $this->profile->lines()->create([
            'description' => 'Example endpoint care', 'unit_price' => '10.00',
            'quantity_type' => 'per_workstation', 'fixed_quantity' => '1.00', 'is_taxable' => true, 'sort_order' => 2,
        ]));
    }

    public function test_refuses_unpaired_profile_line(): void
    {
        $this->assertRefused('unpaired_profile_line', fn () => $this->profile->lines()->create([
            'description' => 'Example extra service', 'unit_price' => '5.00',
            'quantity_type' => 'fixed', 'fixed_quantity' => '1.00', 'is_taxable' => true, 'sort_order' => 2,
        ]));
        $this->assertSame(3, RecurringInvoiceProfileLine::count(), 'Nothing is deleted');
    }

    public function test_refuses_unpaired_frozen_line(): void
    {
        $this->assertRefused('unpaired_frozen_line', fn () => $this->meteredLine->update(['description' => 'Example renamed care']));
        $this->assertSame(2, RecurringInvoiceProfileLine::count(), 'Nothing is added');
    }

    public function test_refuses_option_line_unchosen(): void
    {
        $this->contract->lines()->where('description', 'Example endpoint care')->update(['term' => '12 months']);
        $this->assertRefused('option_line_unchosen', fn () => null);
    }

    public function test_refuses_option_group_line_unchosen(): void
    {
        $this->contract->lines()->where('description', 'Example endpoint care')->update(['option_group' => 'Example tier']);
        $this->assertRefused('option_line_unchosen', fn () => null);
    }

    public function test_apply_throws_and_the_signature_stands_with_an_ordinary_success_page(): void
    {
        $document = $this->sent();
        DB::listen(function ($query) {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update "recurring_invoice_profile_lines"')) {
                throw new RuntimeException('synthetic_apply_failure');
            }
        });
        $before = $this->lines();
        $response = $this->post('/sign/'.$this->token, ['typed_name' => 'Alex Example', 'pdf_sha256' => $document->pdf_sha256]);
        $response->assertOk()->assertViewIs('signing.signed');
        $response->assertDontSee('billing');
        $document->refresh();
        $this->assertSame('signed', $document->status);
        $this->assertTrue($document->isFinal());
        $this->assertCount(1, $document->snapshots);
        $this->assertSame($before, $this->lines());
        $this->assertSame('apply_error', $this->refusalReason());
        $this->assertSame([], $this->actions(BillingApplyOnSign::APPLIED));
    }

    public function test_apply_runs_after_the_sign_transaction_has_committed(): void
    {
        $document = $this->sent();
        $levels = [];
        $base = DB::transactionLevel();
        $this->app->instance(BillingApplyOnSign::class, new class($levels) extends BillingApplyOnSign
        {
            public function __construct(public array &$levels) {}

            public function afterFinal(SignableDocument $document, ?int $actorUserId): string
            {
                $this->levels[] = [DB::transactionLevel(), SignableDocument::find($document->id)->status];

                throw new RuntimeException('synthetic_apply_failure');
            }
        });
        $this->service()->sign($this->token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Synthetic agent');
        $this->assertSame([[$base, 'signed']], $levels, 'apply runs outside the sign transaction');
        $this->assertSame('signed', $document->fresh()->status);
        $this->assertCount(1, $document->fresh()->snapshots);
    }

    public function test_staff_page_shows_signed_billing_not_applied_with_the_reason(): void
    {
        $this->assertRefused('profile_inactive', fn () => $this->profile->update(['is_active' => false]));
        $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))
            ->assertOk()->assertSee('signed, billing not applied: profile_inactive');
    }

    public function test_profile_and_lines_are_read_under_lock_inside_the_apply_transaction(): void
    {
        $document = $this->signed(fn () => $this->template->update(['apply_billing_on_sign' => false]));
        $this->template->update(['apply_billing_on_sign' => true]);
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        $base = $connection->transactionLevel();
        // SQLite omits FOR UPDATE; record the lock flag the query carried at compile time.
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public array $reads = [];

            public function compileSelect(Builder $query)
            {
                $this->reads[] = [$query->from, $query->lock, $query->getConnection()->transactionLevel()];

                return parent::compileSelect($query);
            }
        };
        $connection->setQueryGrammar($grammar);
        try {
            $this->assertSame('applied', app(BillingApplyOnSign::class)->afterFinal($document, null));
        } finally {
            $connection->setQueryGrammar($original);
        }
        $reads = array_values(array_filter($grammar->reads, fn ($read) => in_array($read[0], ['recurring_invoice_profiles', 'recurring_invoice_profile_lines'], true)));
        $this->assertNotEmpty($reads);
        $this->assertSame('recurring_invoice_profiles', $reads[0][0], 'The profile is read before its lines');
        foreach ($reads as $read) {
            $this->assertSame([true, $base + 1], [$read[1], $read[2]], $read[0].' read without a lock or outside the apply transaction');
        }
    }

    public function test_restore_puts_before_rows_back_and_records_it(): void
    {
        $before = $this->lines();
        $document = $this->signed();
        $this->assertNotEquals($before, $this->lines());
        $this->assertSame('restored', app(BillingApplyOnSign::class)->restore($document, $this->admin));
        $restored = $this->lines();
        foreach ($before as $i => $row) {
            unset($row['updated_at'], $restored[$i]['updated_at']);
            $this->assertEquals($row, $restored[$i]);
        }
        $row = ContractActivity::where('action', BillingApplyOnSign::RESTORED)->sole();
        $this->assertSame($this->admin->id, $row->user_id);
        $this->assertSame(['document_id' => $document->id, 'profile_id' => $this->profile->id], $row->changes);
        $this->assertSame('replayed', app(BillingApplyOnSign::class)->afterFinal($document->fresh(), null), 'A restored document does not apply again');
    }

    public function test_restore_refuses_when_a_line_id_is_gone(): void
    {
        $document = $this->signed();
        DB::table('recurring_invoice_profile_lines')->where('id', $this->meteredLine->id)->delete();
        $lines = $this->lines();
        $this->assertSame('refused:restore_line_gone', app(BillingApplyOnSign::class)->restore($document, $this->admin));
        $this->assertSame($lines, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::RESTORED));
    }

    public function test_restore_refuses_when_a_line_changed_after_the_apply(): void
    {
        $document = $this->signed();
        DB::table('recurring_invoice_profile_lines')->where('id', $this->meteredLine->id)->update(['fixed_quantity' => '8.00']);
        $lines = $this->lines();
        $this->assertSame('refused:restore_line_changed', app(BillingApplyOnSign::class)->restore($document, $this->admin));
        $this->assertSame($lines, $this->lines());
        $this->assertSame([], $this->actions(BillingApplyOnSign::RESTORED));
    }

    public function test_restore_command_is_admin_only_and_tells_staff_the_rows_are_in_the_record(): void
    {
        $document = $this->signed();
        $tech = User::factory()->create(['role' => 'tech']);
        $this->artisan('signing:restore-billing', ['document' => $document->id, '--user' => $tech->id])
            ->expectsOutputToContain('restore_forbidden')->assertFailed();
        DB::table('recurring_invoice_profile_lines')->where('id', $this->fixedLine->id)->update(['description' => 'Example edited later']);
        $this->artisan('signing:restore-billing', ['document' => $document->id, '--user' => $this->admin->id])
            ->expectsOutputToContain('put them back by hand')->assertFailed();
        DB::table('recurring_invoice_profile_lines')->where('id', $this->fixedLine->id)->update(['description' => 'Example managed support']);
        $this->artisan('signing:restore-billing', ['document' => $document->id, '--user' => $this->admin->id])
            ->expectsOutputToContain('status=restored')->assertSuccessful();
    }

    public function test_record_with_cost_fields_reaches_no_portal_page(): void
    {
        \App\Models\Setting::setValue('portal_enabled', '1');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $this->signed();
        $this->assertCount(1, $this->actions(BillingApplyOnSign::APPLIED));
        $person = \App\Models\Person::create([
            'client_id' => $this->contract->client_id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'alex-portal@example.test',
            'is_active' => true, 'portal_enabled' => true, 'company_wide_access' => true,
        ]);
        foreach ([route('portal.dashboard'), route('portal.contracts.index'), route('portal.contracts.show', $this->contract)] as $url) {
            $response = $this->actingAs($person, 'portal')->get($url);
            $response->assertOk();
            foreach (['43.21', 'unit_cost_override', BillingApplyOnSign::APPLIED, BillingApplyOnSign::SENT, 'Billing Applied'] as $needle) {
                $response->assertDontSee($needle, false);
            }
        }
    }

    public function test_staff_activity_stream_shows_the_new_actions_without_error(): void
    {
        $this->assertRefused('profile_inactive', fn () => $this->profile->update(['is_active' => false]));
        $this->profile->update(['is_active' => true]);
        $document = SignableDocument::sole();
        DB::table('contract_activities')->where('action', BillingApplyOnSign::REFUSED)->delete();
        $this->assertSame('applied', app(BillingApplyOnSign::class)->afterFinal($document, null));
        app(BillingApplyOnSign::class)->restore($document, $this->admin);
        ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::REFUSED,
            'changes' => ['document_id' => $document->id, 'reason' => 'profile_inactive'], 'created_at' => now()]);
        $stream = app(\App\Services\ActivityStreamService::class)->getStream();
        $actions = $stream->filter(fn ($item) => $item->model instanceof ContractActivity)->map(fn ($item) => $item->model->action)->all();
        foreach ([BillingApplyOnSign::SENT, BillingApplyOnSign::APPLIED, BillingApplyOnSign::RESTORED, BillingApplyOnSign::REFUSED] as $action) {
            $this->assertContains($action, $actions);
        }
        $page = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        foreach (['Signing Sent', 'Billing Applied On Sign', 'Billing Apply Restored', 'Billing Apply Refused'] as $label) {
            $page->assertSee($label);
        }
        $this->actingAs($this->admin)->get(route('clients.show', $this->contract->client_id))->assertOk();
    }
}
