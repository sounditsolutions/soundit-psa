<?php

namespace Tests\Feature\Signing;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractLine;
use App\Models\RecurringInvoiceProfile;
use App\Models\Setting;
use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\ChangeOrderDiff;
use App\Services\Signing\ChangeOrderRefused;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Generating a draft change order. Synthetic data only. */
class ChangeOrderGenerateTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    private AgreementTemplate $template;

    private RecurringInvoiceProfile $profile;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        config(['signing.enabled' => true]);
        Storage::fake('local');
        // 23:30 on 20 December in Los Angeles, already the 21st in UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-21 07:30:00', 'UTC'));
        Setting::updateOrCreate(['key' => 'app_timezone'], ['value' => 'America/Los_Angeles']);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->contract = $this->newContract();
        $this->profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract->id, 'name' => 'Example profile', 'is_active' => true, 'next_run_date' => '2027-01-01',
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
        ]);
        foreach (['Example care', 'Example support'] as $position => $description) {
            $row = $this->profile->lines()->create([
                'description' => $description, 'unit_price' => '45.00', 'quantity_type' => 'fixed',
                'fixed_quantity' => '2.00', 'is_taxable' => false, 'sort_order' => $position,
            ]);
            $this->addLine(1, $position, ['description' => $description, 'source_profile_line_id' => $row->id]);
        }
        $this->template = AgreementTemplate::create([
            'name' => 'Example template', 'contract_type' => 'breakfix', 'kind' => 'agreement',
            'body' => '<h1>Example template body</h1>{{lines_table}}', 'is_active' => true,
            'requires_countersign' => true, 'signing_steps' => 1, 'apply_billing_on_sign' => true,
        ]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newContract(): Contract
    {
        return Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
    }

    private function addLine(int $version, int $position, array $with = []): ContractLine
    {
        return $this->contract->lines()->create($with + [
            'version' => $version, 'source' => 'backfill', 'description' => 'Example line '.$position, 'quantity_type' => 'fixed',
            'fixed_quantity' => '2.00', 'unit_price' => '45.00', 'is_taxable' => false, 'sort_order' => $position,
        ]);
    }

    private function service(): SigningService
    {
        return app(SigningService::class);
    }

    private function token(SignableDocument $document): string
    {
        $token = \Illuminate\Support\Str::random(48);
        $document->update(['status' => 'sent', 'sent_at' => now(), 'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);

        return $token;
    }

    /** The agreement, signed by the client and countersigned. */
    private function agreement(): SignableDocument
    {
        $document = $this->service()->generate($this->contract, $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $this->service()->sign($this->token($document), 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Example');
        $this->service()->countersign($document, $this->admin, '127.0.0.1', 'Example');

        return $document->fresh();
    }

    /** Copy the newest lines to the next version, changing the lines named by position (null removes one). */
    private function nextLines(array $changes = []): void
    {
        $version = (int) $this->contract->lines()->max('version');
        foreach ($this->contract->lines()->where('version', $version)->orderBy('sort_order')->get() as $line) {
            $change = array_key_exists($line->sort_order, $changes) ? $changes[$line->sort_order] : [];
            if ($change !== null) {
                $line->replicate()->fill(['version' => $version + 1] + $change)->save();
            }
        }
    }

    private function changeOrder(): SignableDocument
    {
        return $this->service()->generateChangeOrder($this->contract, ['name' => 'Alex Example', 'email' => 'alex@example.test'])->fresh();
    }

    private function assertRefuses(string $code): RuntimeException
    {
        $documents = DB::table('signable_documents')->orderBy('id')->get()->toJson();
        $files = Storage::disk('local')->allFiles();
        try {
            $this->changeOrder();
        } catch (RuntimeException $error) {
            $this->assertSame($code, $error->getMessage());
            $this->assertSame($documents, DB::table('signable_documents')->orderBy('id')->get()->toJson(), 'Nothing is stored');
            $this->assertSame($files, Storage::disk('local')->allFiles(), 'No file is left');
            if ($error instanceof ChangeOrderRefused) {
                $this->assertNotSame('', $error->reason);
                $this->assertStringNotContainsString($code, $error->reason);
            }

            return $error;
        }
        $this->fail('Not refused: '.$code);
    }

    /** A document row put straight into the table, to build chains the service would not make. */
    private function row(SignableDocument $like, array $with): SignableDocument
    {
        $values = $with + ['pdf_path' => 'signing/'.uniqid().'.pdf', 'token_hash' => null] + $like->getRawOriginal();
        unset($values['id']);

        return SignableDocument::findOrFail(DB::table('signable_documents')->insertGetId($values));
    }

    private function changeOrderRow(SignableDocument $agreement, int $version, ?int $parentId, string $status = 'countersigned'): SignableDocument
    {
        return $this->row($agreement, ['kind' => 'change_order', 'version' => $version, 'parent_document_id' => $parentId, 'status' => $status]);
    }

    private function diffOf(SignableDocument $changeOrder): array
    {
        return (new ChangeOrderDiff)->compare(SignableDocument::findOrFail($changeOrder->parent_document_id)->rendered_lines, $changeOrder->rendered_lines);
    }

    /** The stored PDF of the test renderer, without its tags. */
    private function pdfText(SignableDocument $document): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', Storage::disk('local')->get($document->pdf_path)))));
    }

    public function test_it_stores_the_full_resulting_lines_and_a_pdf_of_the_changes_only(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->actingAs($this->admin);
        $document = $this->changeOrder();
        $this->assertSame(['change_order', 1, 'draft', $agreement->id, $this->template->id, 2, true], [
            $document->kind, $document->version, $document->status, $document->parent_document_id,
            $document->agreement_template_id, $document->lines_version, $document->requires_countersign,
        ]);
        $this->assertSame($this->admin->id, $document->created_by);
        $this->assertCount(2, $document->rendered_lines);
        $this->assertSame(['48.00', '45.00'], array_column($document->rendered_lines, 'unit_price'));
        $this->assertSame(hash('sha256', $document->getRawOriginal('rendered_lines')), $document->rendered_lines_sha256);
        $pdf = Storage::disk('local')->get($document->pdf_path);
        $this->assertSame(hash('sha256', $pdf), $document->pdf_sha256);
        $this->assertSame('%PDF-example Change order 1 to agreement v1 This changes your signed agreement of Dec 20, 2026 (agreement v1). Only the lines below change. Everything else stays as signed. Line What changes Was Becomes Example care Rate 45.00 48.00', $this->pdfText($document));
        $this->assertSame('countersigned', $agreement->fresh()->status);
    }

    public function test_the_countersign_rule_comes_from_the_agreements_own_template(): void
    {
        $this->agreement();
        $this->template->update(['requires_countersign' => false]);
        AgreementTemplate::create(['name' => 'Other', 'contract_type' => 'breakfix', 'kind' => 'agreement', 'body' => 'x', 'is_active' => true, 'requires_countersign' => true]);
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $document = $this->changeOrder();
        $this->assertFalse($document->requires_countersign);
        $this->assertSame($this->template->id, $document->agreement_template_id);
    }

    public function test_pdf_text_is_escaped_and_empty_cells_are_blank(): void
    {
        $this->agreement();
        $this->nextLines([1 => null]);
        $this->addLine(2, 2, ['description' => '<b>Example</b>', 'source' => 'staff']);
        $pdf = Storage::disk('local')->get($this->changeOrder()->pdf_path);
        $this->assertStringContainsString('<tr><td>Example support</td><td>Removed line</td><td>Fixed · Quantity: 2.00 · Rate: 45.00 · Taxable: No</td><td></td></tr>', $pdf);
        $this->assertStringContainsString('<tr><td>&lt;b&gt;Example&lt;/b&gt;</td><td>Added line</td><td></td><td>Fixed · Quantity: 2.00 · Rate: 45.00 · Taxable: No</td></tr>', $pdf);
        $this->assertStringNotContainsString('Example care', $pdf);
        $this->assertStringNotContainsString('Example template body', $pdf);
    }

    public function test_the_was_and_becomes_cells_are_escaped(): void
    {
        $this->contract->lines()->where('sort_order', 0)->update(['description' => '<b>Example old</b>']);
        $this->agreement();
        $this->nextLines([0 => ['description' => '<i>Example new</i>']]);
        $pdf = Storage::disk('local')->get($this->changeOrder()->pdf_path);
        $this->assertStringContainsString('<td>Description</td><td>&lt;b&gt;Example old&lt;/b&gt;</td><td>&lt;i&gt;Example new&lt;/i&gt;</td></tr>', $pdf);
    }

    public function test_the_recipient_is_stored_as_given(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $document = $this->service()->generateChangeOrder($this->contract, ['name' => 'Sam Sample', 'email' => 'sam@example.test'])->fresh();
        $this->assertSame(['Sam Sample', 'sam@example.test'], [$document->recipient_name, $document->recipient_email]);
    }

    public function test_a_fixed_quantity_of_zero_is_saved_and_printed(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['fixed_quantity' => 0]]);
        $document = $this->changeOrder();
        $this->assertSame('0.00', $document->rendered_lines[0]['fixed_quantity']);
        $this->assertStringEndsWith('Example care Quantity 2.00 0.00', $this->pdfText($document));
    }

    public function test_a_fixed_quantity_billing_would_not_use_stores_nothing(): void
    {
        $this->agreement();
        $this->nextLines();
        foreach ([[2.5, 'billing would not use the quantity "2.50" as it is written'], [-1, 'billing would not use the quantity "-1.00" as it is written'], [null, 'the line has no quantity']] as [$quantity, $why]) {
            $this->contract->lines()->where('version', 2)->where('sort_order', 0)->update(['fixed_quantity' => $quantity]);
            $refusal = $this->assertRefuses('change_order_field_unsupported');
            $this->assertSame(['fixed_quantity', 'A change order cannot change the quantity on the line "Example care": '.$why.'.'], [$refusal->field, $refusal->reason]);
        }
    }

    public function test_the_real_renderer_accepts_the_layout(): void
    {
        $this->app->instance(PdfRenderer::class, new PdfRenderer);
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($this->changeOrder()->pdf_path));
    }

    public function test_a_second_change_order_builds_on_the_first_and_numbers_after_voided_ones(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->service()->void($this->changeOrder());
        $first = $this->changeOrder();
        $this->assertSame([2, $agreement->id], [$first->version, $first->parent_document_id]);
        $first->update(['status' => 'countersigned']);
        $this->nextLines([1 => ['unit_price' => '50.00']]);
        $second = $this->changeOrder();
        $this->assertSame([3, $first->id], [$second->version, $second->parent_document_id]);
        $this->assertSame([['Example support', 'Rate', '45.00', '50.00']], array_map(
            fn (array $row) => [$row['line'], $row['what'], $row['was'], $row['becomes']],
            (new ChangeOrderDiff)->table($this->diffOf($second)),
        ));
        // The PDF lists only what differs from the first change order, not what the client already signed there.
        $this->assertSame('%PDF-example Change order 3 to agreement v1 This changes your signed agreement of Dec 20, 2026 (agreement v1). Only the lines below change. Everything else stays as signed. Line What changes Was Becomes Example support Rate 45.00 50.00', $this->pdfText($second));
    }

    public function test_a_later_edit_of_the_contract_lines_does_not_move_the_diff(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $document = $this->changeOrder();
        $before = $this->diffOf($document);
        $this->contract->lines()->update(['unit_price' => '999.00', 'description' => 'Example edited']);
        $this->assertSame($before, $this->diffOf($document->fresh()));
        $this->assertSame('48.00', $before['lines'][0]['fields']['unit_price']['becomes']);
    }

    public function test_a_profile_save_that_sets_every_link_to_null_is_no_change(): void
    {
        $agreement = $this->agreement();
        $this->profile->lines()->delete();
        $this->nextLines();
        $this->assertSame([null, null], $this->contract->lines()->where('version', 2)->pluck('source_profile_line_id')->all());
        $this->assertNotNull($agreement->rendered_lines[0]['source_profile_line_id']);
        $this->assertSame('The contract lines are the same as the signed lines, so there is nothing to change.', $this->assertRefuses('change_order_no_changes')->reason);
        $this->contract->lines()->where('version', 2)->where('sort_order', 0)->update(['description' => 'Example reworded']);
        $this->assertSame(['changed' => 1, 'added' => 0, 'removed' => 0], $this->diffOf($this->changeOrder())['counts']);
    }

    public function test_an_agreement_frozen_before_pricing_mode_existed_shows_no_mode_change(): void
    {
        $agreement = $this->agreement();
        $lines = array_map(fn (array $line) => array_diff_key($line, ['pricing_mode' => 1]), $agreement->rendered_lines);
        $json = json_encode($lines);
        DB::table('signable_documents')->where('id', $agreement->id)->update(['rendered_lines' => $json, 'rendered_lines_sha256' => hash('sha256', $json)]);
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->assertSame(['unit_price'], array_keys($this->diffOf($this->changeOrder())['lines'][0]['fields']));
    }

    public function test_only_source_changes_refuses(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['source' => 'staff']]);
        $this->assertSame('source', $this->assertRefuses('change_order_field_unsupported')->field);
    }

    /** Cannot run on MariaDB: adding a column commits the test's transaction there, so the savepoint generate() rolls back to is gone. */
    public function test_an_invented_future_key_refuses(): void
    {
        $this->agreement();
        Schema::table('contract_lines', fn ($table) => $table->string('future_key')->nullable());
        $this->nextLines();
        $this->assertRefuses('change_order_no_changes');
        DB::table('contract_lines')->where('version', 2)->where('sort_order', 0)->update(['future_key' => 'x']);
        $this->assertSame('future_key', $this->assertRefuses('change_order_field_unsupported')->field);
    }

    public function test_generate_runs_the_rebuild_check_on_what_the_diff_reports(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00', 'is_taxable' => true]]);
        $this->app->instance(ChangeOrderDiff::class, new class extends ChangeOrderDiff
        {
            public function compare(array $was, array $becomes): array
            {
                $diff = parent::compare($was, $becomes);
                unset($diff['lines'][0]['fields']['is_taxable']);

                return $diff;
            }
        });
        $this->assertRefuses('change_order_diff_incomplete');
    }

    public function test_no_change_no_lines_and_signing_off_refuse(): void
    {
        $this->agreement();
        $this->assertRefuses('change_order_no_changes');
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        config(['signing.enabled' => false]);
        $this->assertRefuses('signing_disabled');
        config(['signing.enabled' => true]);
        $this->contract->lines()->delete();
        $this->assertRefuses('signing_lines_missing');
    }

    public function test_no_final_agreement_refuses(): void
    {
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $reason = 'This contract has no final agreement to change. An agreement is final once the client has signed it and, if that agreement needs a countersignature, it has been countersigned.';
        $this->assertSame($reason, $this->assertRefuses('chain_no_final_agreement')->reason);
        $draft = $this->service()->generate($this->contract, $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $this->assertSame($reason, $this->assertRefuses('chain_no_final_agreement')->reason);
        // The client has signed and our countersignature is still missing.
        $draft->update(['status' => 'signed']);
        $this->assertTrue($draft->fresh()->requires_countersign);
        $this->assertSame($reason, $this->assertRefuses('chain_no_final_agreement')->reason);
        // This agreement still needs it when its template stops asking for one.
        $this->template->update(['requires_countersign' => false]);
        $this->assertSame($reason, $this->assertRefuses('chain_no_final_agreement')->reason);
    }

    public function test_an_agreement_signed_without_a_countersignature_stays_final_when_its_template_later_needs_one(): void
    {
        $this->template->update(['requires_countersign' => false]);
        $agreement = $this->service()->generate($this->contract, $this->template->fresh(), ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $this->service()->sign($this->token($agreement), 'Alex Example', $agreement->pdf_sha256, '127.0.0.1', 'Example');
        $this->template->update(['requires_countersign' => true]);
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->assertSame($agreement->id, $this->changeOrder()->parent_document_id);
    }

    /**
     * The client's record is stored between the other two, then before both. "acceptance" is first in the index
     * on the role. An agreement never has that one; it is here so that the client's date needs the role.
     */
    #[DataProvider('signatureOrders')]
    public function test_the_pdf_shows_the_date_the_client_signed_and_not_ours(array $dates): void
    {
        $agreement = $this->service()->generate($this->contract, $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        foreach ($dates as $role => $signedAt) {
            $agreement->snapshots()->create([
                'role' => $role, 'lines' => $agreement->rendered_lines, 'lines_sha256' => $agreement->rendered_lines_sha256, 'pdf_sha256' => $agreement->pdf_sha256,
                'signer_name' => 'Example', 'signer_email' => 'example@example.test', 'typed_name' => 'Example', 'ip' => '127.0.0.1', 'user_agent' => 'Example', 'signed_at' => $signedAt,
            ]);
        }
        $agreement->update(['status' => 'countersigned']);
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->assertStringContainsString('your signed agreement of Dec 22, 2026 (agreement v1)', $this->pdfText($this->changeOrder()));
    }

    public static function signatureOrders(): array
    {
        return [
            'the client second' => [['acceptance' => '2026-12-18 20:00:00', 'client' => '2026-12-22 20:00:00', 'msp' => '2026-12-24 20:00:00']],
            'the client first' => [['client' => '2026-12-22 20:00:00', 'acceptance' => '2026-12-23 20:00:00', 'msp' => '2026-12-24 20:00:00']],
        ];
    }

    public function test_an_agreement_without_a_client_signature_record_refuses(): void
    {
        $this->service()->generate($this->contract, $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test'])->update(['status' => 'countersigned']);
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->assertSame('The agreement has no record of the client signing it, so its date cannot be shown. A change order cannot be made for this contract until that record is repaired.', $this->assertRefuses('change_order_signature_missing')->reason);
    }

    public function test_a_second_final_agreement_refuses(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->row($agreement, ['version' => 2]);
        $this->assertRefuses('chain_second_final_agreement');
    }

    public function test_a_fork_refuses(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $this->changeOrderRow($agreement, 1, $agreement->id);
        $second = $this->changeOrderRow($agreement, 2, $agreement->id);
        $this->assertRefuses('chain_fork');
        $second->update(['status' => 'draft']);
        $this->assertRefuses('chain_fork');
        $second->update(['status' => 'void']);
        $this->assertSame(3, $this->changeOrder()->version);
    }

    public function test_final_change_orders_that_do_not_lead_back_to_the_agreement_refuse(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $first = $this->changeOrderRow($agreement, 1, $agreement->id);
        $second = $this->changeOrderRow($agreement, 2, $first->id);
        DB::table('signable_documents')->where('id', $first->id)->update(['parent_document_id' => $second->id]);
        $this->assertRefuses('chain_orphan_final');
    }

    public function test_a_final_change_order_on_a_parent_that_is_not_final_refuses(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $open = $this->changeOrderRow($agreement, 1, $agreement->id, 'signed');
        $this->changeOrderRow($agreement, 2, $open->id);
        $this->assertRefuses('chain_parent_not_final');
    }

    public function test_a_broken_parent_link_refuses(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $voided = $this->changeOrderRow($agreement, 1, $agreement->id, 'void');
        $proposal = $this->row($agreement, ['kind' => 'proposal', 'status' => 'accepted']);
        $elsewhere = $this->row($agreement, ['contract_id' => $this->newContract()->id]);
        $changeOrder = $this->changeOrderRow($agreement, 2, null);
        foreach (['missing' => null, 'void' => $voided->id, 'a proposal' => $proposal->id, 'another contract' => $elsewhere->id] as $parentId) {
            DB::table('signable_documents')->where('id', $changeOrder->id)->update(['parent_document_id' => $parentId]);
            $this->assertRefuses('chain_broken_link');
        }
    }

    public function test_an_open_change_order_refuses_in_every_open_state(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $open = $this->changeOrder();
        foreach (['draft', 'sent', 'viewed', 'signed'] as $status) {
            $open->update(['status' => $status]);
            $this->assertSame('Another change order is still open. Void it first.', $this->assertRefuses('change_order_open')->reason);
        }
        $this->service()->void($open);
        $this->assertSame(2, $this->changeOrder()->version);
    }

    /** What the refusal tells staff to do works in every state it can meet: the card has the button, and its route voids. */
    #[DataProvider('openStates')]
    public function test_an_admin_can_void_an_open_change_order_from_the_contract_page_and_generate_again(string $status): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $open = $this->changeOrder();
        $open->update(['status' => $status]);
        $this->assertRefuses('change_order_open');
        $void = route('signing.action', [$this->contract, $open, 'void']);
        $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk()
            ->assertSeeInOrder(['action="'.$void.'"', '>Void</button>'], false);
        $this->post($void)->assertRedirect(route('contracts.show', $this->contract))->assertSessionMissing('signing_error');
        $this->assertSame('void', $open->fresh()->status);
        $this->assertSame([2, 'draft'], [($next = $this->changeOrder())->version, $next->status]);
    }

    public static function openStates(): array
    {
        return ['draft' => ['draft'], 'sent' => ['sent'], 'viewed' => ['viewed'], 'signed, not countersigned' => ['signed']];
    }

    public function test_parent_lines_that_do_not_match_their_hash_refuse(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        DB::table('signable_documents')->where('id', $agreement->id)->update(['rendered_lines' => str_replace('45.00', '44.00', $agreement->getRawOriginal('rendered_lines'))]);
        $this->assertRefuses('change_order_parent_hash_mismatch');
    }

    /** The starting point is the last change order, so its lines are the ones checked. */
    public function test_a_final_change_order_whose_lines_do_not_match_their_hash_refuses_the_next_one(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $first = $this->changeOrder();
        $first->update(['status' => 'countersigned']);
        $this->nextLines([1 => ['unit_price' => '50.00']]);
        DB::table('signable_documents')->where('id', $first->id)->update(['rendered_lines' => str_replace('48.00', '47.00', $first->getRawOriginal('rendered_lines'))]);
        $this->assertRefuses('change_order_parent_hash_mismatch');
    }

    public function test_a_failed_insert_removes_the_written_file(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $written = false;
        SignableDocument::creating(function () use (&$written) {
            $written = count(Storage::disk('local')->allFiles('signing')) === 2;
            throw new RuntimeException('synthetic_insert_failure');
        });
        $this->assertRefuses('synthetic_insert_failure');
        $this->assertTrue($written, 'The file existed before the insert failed');
    }

    public function test_a_failure_after_the_insert_takes_the_row_back(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $inserted = false;
        SignableDocument::created(function () use (&$inserted) {
            $inserted = DB::table('signable_documents')->where('kind', 'change_order')->exists();
            throw new RuntimeException('synthetic_failure_after_insert');
        });
        $this->assertRefuses('synthetic_failure_after_insert');
        $this->assertTrue($inserted, 'The row existed before the failure');
    }

    /** The disk writes part of the file and reports a failure. */
    public function test_a_pdf_that_could_not_be_written_refuses_and_leaves_no_file(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $disk = Storage::disk('local');
        $failing = \Mockery::mock($disk);
        $failing->shouldReceive('put')->once()->andReturnUsing(function (string $path) use ($disk): bool {
            $this->assertTrue($disk->put($path, '%PDF'));

            return false;
        });
        Storage::set('local', $failing);
        $this->assertRefuses('signing_pdf_write_failed');
    }

    public function test_send_sign_accept_and_countersign_refuse_a_change_order(): void
    {
        $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $document = $this->changeOrder();
        $this->mock(\App\Services\EmailService::class)->shouldNotReceive('sendNew');
        $this->assertServiceRefuses('change_order_send_not_built', fn () => $this->service()->send($document));
        $this->assertSame(['draft', null, null], [$document->fresh()->status, $document->fresh()->token_hash, $document->fresh()->sent_at]);
        $this->actingAs($this->admin)->post(route('signing.action', [$this->contract, $document, 'send']))
            ->assertStatus(409)->assertSee('A change order cannot be sent yet');
        $token = $this->token($document);
        foreach (['sign', 'accept'] as $method) {
            $this->assertServiceRefuses('signing_kind_mismatch', fn () => $this->service()->{$method}($token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Example'));
        }
        $document->update(['status' => 'signed']);
        $this->assertServiceRefuses('signing_countersign_unavailable', fn () => $this->service()->countersign($document, $this->admin, '127.0.0.1', 'Example'));
        $this->assertSame('signed', $document->fresh()->status);
        $this->assertCount(0, $document->snapshots);
    }

    private function assertServiceRefuses(string $code, callable $act): void
    {
        try {
            $act();
        } catch (RuntimeException $error) {
            $this->assertSame($code, $error->getMessage());

            return;
        }
        $this->fail('Not refused: '.$code);
    }

    public function test_the_parent_link_is_write_once_and_restricts_deletion(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $document = $this->changeOrder();
        try {
            $document->update(['parent_document_id' => null]);
            $this->fail('The parent link was changed');
        } catch (LogicException $error) {
            $this->assertSame('signing_document_evidence_immutable', $error->getMessage());
        }
        $this->assertSame($agreement->id, $document->fresh()->parent_document_id);
        DB::table('signing_snapshots')->delete();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('signable_documents')->where('id', $agreement->id)->delete();
    }

    public function test_the_migration_goes_down_and_up_and_keeps_existing_rows(): void
    {
        // A draft: SQLite rebuilds the table to drop a column, which a signature row pointing at it would block inside the test transaction.
        $agreement = $this->service()->generate($this->contract, $this->template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $migration = require database_path('migrations/2026_12_23_000001_add_parent_document_to_signable_documents.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('signable_documents', 'parent_document_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('signable_documents', 'parent_document_id'));
        $this->assertSame($agreement->rendered_lines_sha256, SignableDocument::findOrFail($agreement->id)->rendered_lines_sha256);
    }
}
