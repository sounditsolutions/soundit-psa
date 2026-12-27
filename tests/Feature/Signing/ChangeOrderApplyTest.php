<?php

namespace Tests\Feature\Signing;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\ProfileValues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Applying a final change order to the recurring profile at signing. Synthetic data only. */
class ChangeOrderApplyTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    private const BANDS = [['up_to' => 10, 'unit_price' => 12], ['up_to' => null, 'unit_price' => 7]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContract();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function apply(SignableDocument $document): string
    {
        return $this->billing()->afterFinal($document, null);
    }

    private function record(SignableDocument $document, string $action = BillingApplyOnSign::APPLIED): ?ContractActivity
    {
        return ContractActivity::where('action', $action)->orderByDesc('id')->get()
            ->first(fn (ContractActivity $row) => $row->changes['document_id'] === $document->id);
    }

    /** The apply refuses with this reason, writes no line and no apply record, and records the refusal. */
    private function assertRefused(string $reason, SignableDocument $document): void
    {
        $before = $this->profileLines();
        $this->assertSame('refused:'.$reason, $this->apply($document));
        $this->assertSame($before, $this->profileLines(), 'A refusal writes no billing line');
        $this->assertNull($this->record($document));
        $this->assertSame($reason, $this->record($document, BillingApplyOnSign::REFUSED)->changes['reason']);
    }

    /** A document row put straight into the table, to build chains the service would not make. */
    private function row(SignableDocument $like, array $with): SignableDocument
    {
        $values = $with + ['pdf_path' => 'signing/'.uniqid().'.pdf', 'token_hash' => null] + $like->getRawOriginal();
        unset($values['id']);

        return SignableDocument::findOrFail(DB::table('signable_documents')->insertGetId($values));
    }

    private function setDocument(SignableDocument $document, array $values): void
    {
        DB::table('signable_documents')->where('id', $document->id)->update($values);
    }

    /** Change a frozen line, keeping the document's hash consistent. */
    private function setFrozen(SignableDocument $document, int $position, array $values): void
    {
        $lines = $document->fresh()->rendered_lines;
        $lines[$position] = $values + $lines[$position];
        $this->freeze($document, $lines);
    }

    private function otherContract(): Contract
    {
        return Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example other contract',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
    }

    public function test_it_writes_only_the_changed_fields_and_records_every_row(): void
    {
        $agreement = $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00', 'fixed_quantity' => '3.00'], 1 => ['pricing_tiers' => self::BANDS]]);
        $before = $this->profileLines();
        $this->assertSame('applied', $this->apply($document));

        $after = $before;
        $after[0] = ['unit_price' => 48, 'fixed_quantity' => 3] + $after[0];
        $after[1] = ['pricing_tiers' => json_encode(self::BANDS)] + $after[1];
        $this->assertEquals($after, $this->profileLines());
        $record = $this->record($document);
        $this->assertEquals($before, $record->changes['before']);
        $this->assertEquals($after, $record->changes['after']);
        $this->assertSame([], $record->changes['left_alone']);
        $this->assertNull($record->user_id);
        $this->assertNotNull($this->record($agreement));
        $this->assertSame('replayed', $this->apply($document));
    }

    /** Fields the client did not change are never written, even with the value they already mean. */
    public function test_the_update_names_only_the_changed_columns(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $updates = [];
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with($query->sql, 'update "recurring_invoice_profile_lines"')) {
                $updates[] = $query->sql;
            }
        });
        $this->assertSame('applied', $this->apply($document));
        $this->assertSame(['update "recurring_invoice_profile_lines" set "unit_price" = ?, "updated_at" = ? where "id" = ?'], $updates);
    }

    public static function drifts(): array
    {
        $bands = json_encode([['up_to' => null, 'unit_price' => 1]]);
        $rate = ['unit_price' => '48.00'];
        $tiers = ['pricing_tiers' => self::BANDS];
        $mode = ['pricing_mode' => 'volume'];

        return [
            'rate, rate edited' => [0, $rate, ['unit_price' => '46.00'], 'unit_price'],
            'rate, only bands edited' => [0, $rate, ['pricing_tiers' => $bands], 'pricing_tiers'],
            'rate, only mode edited' => [0, $rate, ['pricing_mode' => 'volume'], 'pricing_mode'],
            'bands, only rate edited' => [1, $tiers, ['unit_price' => '13.00'], 'unit_price'],
            'bands, bands edited' => [1, $tiers, ['pricing_tiers' => $bands], 'pricing_tiers'],
            'bands, only mode edited' => [1, $tiers, ['pricing_mode' => 'volume'], 'pricing_mode'],
            'mode, only rate edited' => [1, $mode, ['unit_price' => '13.00'], 'unit_price'],
            'mode, only bands edited' => [1, $mode, ['pricing_tiers' => $bands], 'pricing_tiers'],
            'mode, already edited to the new mode' => [1, $mode, ['pricing_mode' => 'volume'], 'pricing_mode'],
            'quantity, quantity edited' => [0, ['fixed_quantity' => '3.00'], ['fixed_quantity' => '5.00'], 'fixed_quantity'],
            'description, description edited' => [0, ['description' => 'Example new care'], ['description' => 'Example hand edit'], 'description'],
            'taxable, taxable edited' => [0, ['is_taxable' => true], ['is_taxable' => 1], 'is_taxable'],
        ];
    }

    #[DataProvider('drifts')]
    public function test_a_hand_edit_in_the_changed_group_refuses(int $position, array $change, array $edit, string $field): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([$position => $change]);
        $this->editProfile($position, $edit);
        $this->assertRefused('change_order_profile_drifted', $document);
        $line = ['Example care', 'Example endpoints'][$position];
        $this->assertSame(['line' => $line, 'field' => $field], array_intersect_key($this->record($document, BillingApplyOnSign::REFUSED)->changes, ['line' => 1, 'field' => 1]));
    }

    public function test_a_hand_edit_outside_the_changed_groups_is_kept_and_listed(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['fixed_quantity' => '5.00', 'is_taxable' => 1, 'description' => 'Example hand edit']);
        $this->editProfile(1, ['pricing_mode' => 'volume', 'fixed_quantity' => '9.00']);
        $this->assertSame('applied', $this->apply($document));
        $line = $this->profileLine(0);
        $this->assertEquals([48, 5, 1, 'Example hand edit'], [$line['unit_price'], $line['fixed_quantity'], $line['is_taxable'], $line['description']]);
        $this->assertSame('volume', $this->profileLine(1)['pricing_mode']);
        // A counted line's stored quantity is never written or compared.
        $this->assertEquals([
            ['line' => 'Example care', 'field' => 'fixed_quantity', 'signed' => '2.00', 'profile' => 5],
            ['line' => 'Example care', 'field' => 'description', 'signed' => 'Example care', 'profile' => 'Example hand edit'],
            ['line' => 'Example care', 'field' => 'is_taxable', 'signed' => false, 'profile' => 1],
            ['line' => 'Example endpoints', 'field' => 'pricing_mode', 'signed' => 'graduated', 'profile' => 'volume'],
        ], $this->record($document)->changes['left_alone']);
    }

    /** Quantity, description and taxable setting are three groups: a hand edit in one does not stop a change of another. */
    #[DataProvider('singleFieldChanges')]
    public function test_a_change_of_one_single_field_keeps_a_hand_edit_of_the_other_two(string $field, mixed $signed): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => [$field => $signed]]);
        $edits = array_diff_key(['fixed_quantity' => '5.00', 'description' => 'Example hand edit', 'is_taxable' => 1], [$field => true]);
        $this->editProfile(0, $edits);
        $this->assertSame('applied', $this->apply($document));
        $line = $this->profileLine(0);
        foreach ([$field => $signed] + $edits as $name => $value) {
            $this->assertEquals($value, $line[$name], $name);
        }
        $this->assertEqualsCanonicalizing(array_keys($edits), array_column($this->record($document)->changes['left_alone'], 'field'));
    }

    public static function singleFieldChanges(): array
    {
        return [['fixed_quantity', '3.00'], ['description', 'Example care, reworded'], ['is_taxable', true]];
    }

    public function test_a_reworded_line_with_no_link_applies_to_its_own_row(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([2 => ['description' => 'Example support, reworded', 'unit_price' => '85.00']]);
        // The profile's own order says nothing about which row is which.
        $this->editProfile(0, ['sort_order' => 2]);
        $this->editProfile(2, ['sort_order' => 0]);
        $this->assertSame('applied', $this->apply($document));
        $this->assertSame('Example support, reworded', $this->profileLine(2)['description']);
        $this->assertEquals(85, $this->profileLine(2)['unit_price']);
        $this->assertSame('Example care', $this->profileLine(0)['description']);
        $this->assertEquals(45, $this->profileLine(0)['unit_price']);
    }

    public function test_a_parent_line_that_does_not_pair_refuses_and_position_never_pairs_it(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(2, ['description' => 'Example hand edit']);
        $this->assertRefused('unpaired_frozen_line', $document);
    }

    public function test_the_other_pairing_refusals_stand(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $extra = $this->profile->lines()->create(['description' => 'Example extra', 'unit_price' => '1.00', 'quantity_type' => 'fixed', 'fixed_quantity' => '1.00', 'is_taxable' => false, 'sort_order' => 9]);
        $this->assertRefused('unpaired_profile_line', $document);
        $extra->update(['description' => 'Example support']);
        $this->assertRefused('ambiguous_pairing', $document);
        $extra->delete();
        // The basis belongs to the quantity: a row whose basis was edited never reaches the drift check.
        $this->editProfile(0, ['quantity_type' => 'per_user']);
        $this->assertRefused('paired_line_identity_changed', $document);
    }

    public function test_a_second_change_order_is_checked_against_the_first_ones_values(): void
    {
        $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame('applied', $this->apply($first));
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->assertSame($first->id, $second->parent_document_id);
        // Back at the agreement's rate: that is drift from what the first change order signed.
        $this->editProfile(0, ['unit_price' => '45.00']);
        $this->assertRefused('change_order_profile_drifted', $second);
        $this->editProfile(0, ['unit_price' => '48.00']);
        $this->assertSame('applied', $this->apply($second));
        $this->assertEquals(51, $this->profileLine(0)['unit_price']);
    }

    public function test_changes_billing_cannot_make_at_signing_refuse_whole(): void
    {
        $this->agreement();
        $rate = [0 => ['unit_price' => '48.00']];
        foreach ([
            'change_unappliable_quantity_type' => $rate + [2 => ['quantity_type' => 'per_user']],
            'line_added_needs_staff' => $rate + [3 => ['description' => 'Example new line']],
            'line_removed_needs_staff' => $rate + [2 => null],
        ] as $reason => $changes) {
            $document = $this->finalChangeOrder($changes);
            $this->assertRefused($reason, $document);
            $this->setDocument($document, ['status' => 'void']);
            $this->contract->lines()->where('version', $document->lines_version)->delete();
        }
    }

    public function test_a_changed_volume_card_refuses(): void
    {
        $sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.50']);
        $storage = ['sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb'];
        $this->contract->lines()->where('sort_order', 0)->update($storage);
        $this->editProfile(0, $storage);
        $this->agreement();
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $this->assertRefused('change_unappliable_volume_tiers', $this->finalChangeOrder([]));
    }

    public function test_the_frozen_line_and_hash_checks_run_on_both_documents(): void
    {
        $agreement = $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $lines = $document->rendered_lines;
        foreach ([[$document, 'rendered_lines_hash_mismatch'], [$agreement, 'change_order_parent_hash_mismatch']] as [$which, $reason]) {
            $hash = $which->rendered_lines_sha256;
            $this->setDocument($which, ['rendered_lines_sha256' => hash('sha256', 'other')]);
            $this->assertRefused($reason, $document);
            $this->setDocument($which, ['rendered_lines_sha256' => $hash]);
        }
        $this->setFrozen($document, 1, ['term' => '12 months']);
        $this->assertRefused('option_line_unchosen', $document);
        $this->setFrozen($document, 1, ['term' => null, 'sort_order' => 0]);
        $this->assertRefused('change_order_position_repeated', $document);
        $this->assertCount(3, $lines);
    }

    public function test_the_agreements_other_refusals_apply_to_a_change_order(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        foreach ([
            'profile_inactive' => ['is_active' => false],
            'billing_run_due' => ['next_run_date' => '2026-12-15'],
            'invoiced_since_sent' => ['last_run_date' => '2026-12-15'],
        ] as $reason => $values) {
            $was = $this->profile->fresh()->only(array_keys($values));
            $this->profile->fresh()->update($values);
            $this->assertRefused($reason, $document);
            $this->profile->fresh()->update($was);
        }
        $client = $this->contract->client_id;
        DB::table('contracts')->where('id', $this->contract->id)->update(['client_id' => Client::factory()->create()->id]);
        $this->assertRefused('client_changed_since_send', $document);
        DB::table('contracts')->where('id', $this->contract->id)->update(['client_id' => $client]);
        $this->assertSame('applied', $this->apply($document));
    }

    public function test_a_change_order_is_skipped_when_open_when_signing_is_off_or_the_template_does_not_bill(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $before = $this->profileLines();
        $this->setDocument($document, ['status' => 'viewed']);
        $this->assertSame('skipped', $this->apply($document->fresh()));
        $this->assertSame('refused:document_not_final', $this->apply($document), 'A stale final copy is checked again under lock');
        $this->setDocument($document, ['status' => 'signed']);
        $this->template->update(['apply_billing_on_sign' => false]);
        $this->assertSame('skipped', $this->apply($document));
        $this->template->update(['apply_billing_on_sign' => true]);
        config(['signing.enabled' => false]);
        $this->assertSame('skipped', $this->apply($document));
        $this->assertSame($before, $this->profileLines());
    }

    public function test_chain_second_final_agreement(): void
    {
        $agreement = $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $second = $this->row($agreement, ['version' => 9]);
        $this->assertRefused('chain_second_final_agreement', $document);
        $this->setDocument($second, ['status' => 'void']);
        $this->setDocument($agreement, ['status' => 'void']);
        $this->assertRefused('chain_no_final_agreement', $document);
    }

    public function test_chain_fork_counts_open_and_final_but_not_void(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $other = $this->row($document, ['version' => 9]);
        foreach (['draft', 'sent', 'signed'] as $status) {
            $this->setDocument($other, ['status' => $status]);
            $this->assertRefused('chain_fork', $document);
        }
        $this->setDocument($other, ['status' => 'void']);
        $this->assertSame('applied', $this->apply($document));
    }

    public function test_chain_orphan_final(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        // A final change order that points at itself never leads back to the agreement.
        $orphan = $this->row($document, ['version' => 9, 'parent_document_id' => null]);
        $this->setDocument($orphan, ['parent_document_id' => $orphan->id]);
        $this->assertRefused('chain_orphan_final', $document);
    }

    public function test_chain_parent_not_final(): void
    {
        $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->setDocument($first, ['status' => 'viewed']);
        $this->assertRefused('chain_parent_not_final', $second);
    }

    public function test_chain_broken_link(): void
    {
        $agreement = $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $void = $this->row($agreement, ['version' => 7, 'status' => 'void']);
        $elsewhere = $this->row($agreement, ['contract_id' => $this->otherContract()->id]);
        $proposal = $this->row($agreement, ['kind' => 'proposal', 'status' => 'accepted']);
        foreach ([null, $void->id, $elsewhere->id, $proposal->id] as $parent) {
            $this->setDocument($document, ['parent_document_id' => $parent]);
            $this->assertRefused('chain_broken_link', $document);
        }
    }

    public function test_chain_not_newest(): void
    {
        $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->assertRefused('chain_not_newest', $first);
    }

    public function test_chain_parent_not_applied(): void
    {
        $this->profile->update(['is_active' => false]);
        $agreement = $this->agreement();
        $this->profile->update(['is_active' => true]);
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertRefused('chain_parent_not_applied', $document);
        $this->assertSame('applied', $this->apply($agreement));
        $this->assertSame('restored', $this->billing()->restore($agreement, $this->admin));
        $this->assertRefused('chain_parent_not_applied', $document);
    }

    private function card(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk();
    }

    public function test_the_card_lists_what_was_left_alone_and_the_stream_does_not(): void
    {
        $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame('applied', $this->apply($first));
        $this->card()->assertDontSee('were left as they are');
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->editProfile(1, ['pricing_mode' => 'volume', 'is_taxable' => 1, 'pricing_tiers' => '[]']);
        $this->assertSame('applied', $this->apply($second));
        $sentence = 'Billing applied. These profile values already differed from what was signed and were left as they are: '
            .'Example endpoints, rate bands: signed Up to 10: 12; Up to unlimited: 9, profile none; '
            .'Example endpoints, pricing mode: signed graduated, profile volume; '
            .'Example endpoints, taxable: signed no, profile yes.';
        $this->assertSame($sentence, BillingApplyOnSign::leftAloneFor($second));
        $this->card()->assertSee('<small class="d-block">'.$sentence.'</small>', false);
        $shown = BillingApplyOnSign::streamChanges(BillingApplyOnSign::APPLIED, $this->record($second)->changes);
        $this->assertArrayNotHasKey('left_alone', $shown);
        $this->assertArrayHasKey('after', $shown);
        $this->assertSame('restored', $this->billing()->restore($second, $this->admin));
        $this->card()->assertDontSee('were left as they are');
    }

    public function test_the_card_says_what_to_do_after_a_drift_refusal(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertRefused('change_order_profile_drifted', $document);
        $sentence = 'The recurring profile no longer matches the signed document this change order was made from on Example care, rate. An administrator can re-run billing for this change order (signing:apply-billing). First make sure the profile has the same lines as this signed change order, with the same products, quantity basis and wording.';
        $this->assertSame($sentence, BillingApplyOnSign::refusalHelpFor($document));
        $this->card()->assertSee('<small class="d-block text-danger">'.$sentence.'</small>', false);
        $shown = BillingApplyOnSign::streamChanges(BillingApplyOnSign::REFUSED, $this->record($document, BillingApplyOnSign::REFUSED)->changes);
        $this->assertSame(['document_id', 'reason'], array_keys($shown));
    }

    public function test_after_two_hand_edit_refusals_the_card_names_the_newest(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00'], 1 => ['pricing_mode' => 'volume']]);
        $signed = $this->profileLine(0)['unit_price'];
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertRefused('change_order_profile_drifted', $document);
        $this->card()->assertSee('was made from on Example care, rate. An administrator', false);
        $this->editProfile(0, ['unit_price' => $signed]);
        $this->editProfile(1, ['pricing_mode' => 'volume']);
        $this->assertRefused('change_order_profile_drifted', $document);
        $this->card()->assertSee('was made from on Example endpoints, pricing mode. An administrator', false)
            ->assertDontSee('was made from on Example care', false);
    }

    /** Only a due billing run and a hand edit have advice on the card. Every other reason is shown alone. */
    public function test_another_refusal_shows_its_reason_and_no_advice(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame(1, $this->profile->newQuery()->whereKey($this->profile->id)->update(['is_active' => false]));
        $this->assertRefused('profile_inactive', $document);
        $this->assertNull(BillingApplyOnSign::refusalHelpFor($document));
        $this->card()->assertSee('signed, billing not applied: profile_inactive')->assertDontSee('signing:apply-billing');
        $code = file_get_contents(app_path('Services/Signing/BillingApplyOnSign.php')).file_get_contents(app_path('Services/Signing/ChangeOrderChain.php')).file_get_contents(app_path('Services/Signing/ChangeOrderDiff.php'));
        preg_match_all("/(?:BillingApplyRefused|ChangeOrderRefused)\\('([a-z_]+)'/", $code, $found);
        $others = array_diff(array_unique($found[1]), ['billing_run_due', 'change_order_profile_drifted']);
        $this->assertContains('ambiguous_pairing', $others);
        foreach ($others as $reason) {
            ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::REFUSED, 'changes' => ['document_id' => $document->id, 'reason' => $reason], 'created_at' => now()]);
            $this->assertSame($reason, BillingApplyOnSign::refusalFor($document));
            $this->assertNull(BillingApplyOnSign::refusalHelpFor($document), $reason);
        }
    }

    /** The profile holds the agreement's rate, but this change order was made from the first change order. */
    public function test_the_drift_sentence_is_true_when_the_parent_is_a_change_order(): void
    {
        $agreement = $this->agreement();
        $first = $this->finalChangeOrder([1 => ['pricing_tiers' => self::BANDS]]);
        $this->assertSame('applied', $this->apply($first));
        $second = $this->finalChangeOrder([1 => ['pricing_mode' => 'volume']]);
        $this->assertSame($first->id, $second->parent_document_id);
        $this->editProfile(1, ['pricing_tiers' => json_encode($agreement->rendered_lines[1]['pricing_tiers'])]);
        $this->assertRefused('change_order_profile_drifted', $second);
        $sentence = 'The recurring profile no longer matches the signed document this change order was made from on Example endpoints, rate bands. An administrator can re-run billing for this change order (signing:apply-billing). First make sure the profile has the same lines as this signed change order, with the same products, quantity basis and wording.';
        $this->assertSame($sentence, BillingApplyOnSign::refusalHelpFor($second));
        $this->card()->assertSee('<small class="d-block text-danger">'.$sentence.'</small>', false);
    }

    // ---- a value cleared by hand ----

    public static function changesBesideClearedBands(): array
    {
        return ['new bands' => [['pricing_tiers' => self::BANDS]], 'the pricing mode alone' => [['pricing_mode' => 'volume']]];
    }

    /** Staff cleared the rate bands: that is a hand edit in the group the change order changes. */
    #[DataProvider('changesBesideClearedBands')]
    public function test_bands_cleared_by_hand_refuse_a_change_of_the_bands_or_of_the_mode_alone(array $change): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([1 => $change]);
        $this->editProfile(1, ['pricing_tiers' => null]);
        $this->assertRefused('change_order_profile_drifted', $document);
        $detail = $this->record($document, BillingApplyOnSign::REFUSED)->changes;
        $this->assertSame(['Example endpoints', 'pricing_tiers'], [$detail['line'], $detail['field']]);
    }

    public function test_bands_cleared_by_hand_on_another_line_are_kept_and_listed_on_the_card(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(1, ['pricing_tiers' => null]);
        $this->assertSame('applied', $this->apply($document));
        $this->assertNull($this->profileLine(1)['pricing_tiers']);
        $this->card()->assertSee('were left as they are: Example endpoints, rate bands: signed Up to 10: 12; Up to unlimited: 9, profile none.</small>', false);
    }

    // ---- refusals that another refusal could stand in for ----

    public function test_a_document_whose_contract_changed_between_the_two_reads_refuses(): void
    {
        $document = $this->agreementNotApplied();
        $other = $this->otherContract()->id;
        $moved = false;
        DB::listen(function ($query) use (&$moved, $document, $other): void {
            if (! $moved && str_starts_with($query->sql, 'select * from "contracts"')) {
                $moved = true;
                $this->setDocument($document, ['contract_id' => $other]);
            }
        });
        $before = $this->profileLines();
        $this->assertSame('refused:document_not_final', $this->apply($document));
        $this->assertTrue($moved);
        $this->assertSame($before, $this->profileLines());
    }

    public function test_a_document_with_no_contract_refuses(): void
    {
        $document = $this->agreementNotApplied();
        $this->setDocument($document, ['contract_id' => null]);
        $before = $this->profileLines();
        $this->assertSame('refused:document_not_final', $this->apply($document->fresh()));
        $this->assertSame($before, $this->profileLines());
    }

    public function test_a_sent_record_that_names_no_client_refuses(): void
    {
        $document = $this->agreementNotApplied();
        ContractActivity::where('action', BillingApplyOnSign::SENT)->sole()->update(['changes' => ['document_id' => $document->id]]);
        $this->assertRefused('client_at_send_unknown', $document);
    }

    public function test_a_document_with_no_lines_refuses_even_beside_a_profile_with_none(): void
    {
        $document = $this->agreementNotApplied();
        $this->freeze($document, []);
        $this->assertRefused('frozen_lines_unrecognised', $document);
        DB::table('recurring_invoice_profile_lines')->delete();
        $this->assertRefused('frozen_lines_unrecognised', $document);
    }

    public function test_a_frozen_line_without_a_description_or_without_a_rate_refuses(): void
    {
        $document = $this->agreementNotApplied();
        $lines = $document->rendered_lines;
        foreach (['description', 'unit_price'] as $key) {
            $this->freeze($document, [array_diff_key($lines[0], [$key => 1])] + $lines);
            $this->assertRefused('frozen_lines_unrecognised', $document);
        }
    }

    /** A description frozen as a number means its text, and an empty taxable value means not taxable: written so, and then no longer a change. */
    public function test_a_description_stored_as_a_number_and_an_empty_taxable_value_are_written_as_column_values(): void
    {
        $document = $this->agreementNotApplied();
        $this->setFrozen($document, 0, ['description' => 42]);
        $this->setFrozen($document, 2, ['is_taxable' => null]);
        $this->assertSame('applied', $this->apply($document));
        $this->assertSame(['42', 0], [$this->profileLine(0)['description'], $this->profileLine(2)['is_taxable']]);
        $this->assertSame('restored', $this->billing()->restore($document, $this->admin));
        $this->editProfile(0, ['description' => '42']);
        $this->assertSame(['is_taxable'], array_column($this->billing()->rerun($document, $this->admin)['plan']['changes'], 'field'));
    }

    public function test_the_records_name_the_profile_and_not_the_contract(): void
    {
        $this->assertNotSame($this->contract->id, $this->profile->id);
        $agreement = $this->agreement();
        $this->assertSame($this->profile->id, $this->record($agreement)->changes['profile_id']);
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame('applied', $this->apply($document));
        $this->assertSame($this->profile->id, $this->record($document)->changes['profile_id']);
        $this->assertSame('restored', $this->billing()->restore($document, $this->admin));
        $this->assertSame($this->profile->id, $this->record($document, BillingApplyOnSign::RESTORED)->changes['profile_id']);
        $this->assertSame('applied', $this->billing()->rerun($document, $this->admin, $this->billing()->rerun($document, $this->admin)['plan']['code'])['status']);
        $this->assertSame($this->profile->id, $this->record($document)->changes['profile_id']);
    }

    // ---- the card ----

    public function test_the_card_escapes_a_description_in_the_help_line_and_in_the_list(): void
    {
        $this->contract->lines()->where('sort_order', 0)->update(['description' => 'Example <b id="x">care</b>']);
        $this->agreement();
        $escaped = 'Example &lt;b id=&quot;x&quot;&gt;care&lt;/b&gt;';
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['is_taxable' => 1]);
        $this->assertSame('applied', $this->apply($first));
        $this->card()->assertSee('were left as they are: '.$escaped.', taxable: signed no, profile yes.', false)->assertDontSee('<b id="x">', false);
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertRefused('change_order_profile_drifted', $second);
        $this->card()->assertSee('was made from on '.$escaped.', rate.', false)->assertDontSee('<b id="x">', false);
    }

    public function test_the_card_shows_no_refusal_for_a_document_that_is_no_longer_final(): void
    {
        $this->agreement();
        $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertRefused('change_order_profile_drifted', $document);
        $this->card()->assertSee('signed, billing not applied: change_order_profile_drifted');
        $this->setDocument($document, ['status' => 'viewed']);
        $this->card()->assertDontSee('billing not applied')->assertDontSee('signing:apply-billing');
    }

    public function test_each_document_shows_its_own_state(): void
    {
        $agreement = $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(1, ['is_taxable' => 1]);
        $this->assertSame('applied', $this->apply($first));
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertRefused('change_order_profile_drifted', $second);
        $this->assertSame([null, null, 'change_order_profile_drifted'], array_map(BillingApplyOnSign::refusalFor(...), [$agreement, $first, $second]));
        $this->assertSame([true, false, true], array_map(fn (SignableDocument $document) => BillingApplyOnSign::leftAloneFor($document) === null, [$agreement, $first, $second]));
        $page = $this->card()->getContent();
        $this->assertSame([1, 1], [substr_count($page, 'signed, billing not applied'), substr_count($page, 'were left as they are')]);
    }

    /** Empty bands, bands billing cannot use, and a rate of zero, as staff read them. */
    public function test_the_card_words_empty_bands_unusable_bands_and_a_rate_of_zero(): void
    {
        $this->assertSame(['none', 'none'], [ProfileValues::text('pricing_tiers', null), ProfileValues::text('pricing_tiers', [])]);
        $this->agreement();
        $document = $this->finalChangeOrder([2 => ['unit_price' => '85.00']]);
        $this->editProfile(0, ['unit_price' => 0]);
        $unusable = '[{"up_to":0,"unit_price":1},{"up_to":null,"unit_price":9}]';
        $this->editProfile(1, ['pricing_tiers' => $unusable]);
        $this->assertSame('applied', $this->apply($document));
        $this->assertSame('Billing applied. These profile values already differed from what was signed and were left as they are: '
            .'Example care, rate: signed 45.00, profile 0; '
            .'Example endpoints, rate bands: signed Up to 10: 12; Up to unlimited: 9, profile '.$unusable.'.', BillingApplyOnSign::leftAloneFor($document));
    }
}
