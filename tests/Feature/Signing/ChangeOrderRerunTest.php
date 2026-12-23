<?php

namespace Tests\Feature\Signing;

use App\Models\Asset;
use App\Models\Client;
use App\Models\ContractActivity;
use App\Models\Invoice;
use App\Models\LicenseType;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Models\User;
use App\Services\BillingService;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\ChangeOrderChain;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Restoring in chain order, and the admin's re-run (signing:apply-billing). Synthetic data only. */
class ChangeOrderRerunTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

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

    /** @return array{0: int, 1: string} exit code and output */
    private function runCommand(SignableDocument $document, ?string $code = null, ?User $user = null): array
    {
        $exit = Artisan::call('signing:apply-billing', ['document' => $document->id, '--user' => ($user ?? $this->admin)->id] + ($code === null ? [] : ['--apply-as-printed' => $code]));

        return [$exit, Artisan::output()];
    }

    /** The command's output as its lines, so a sentence is compared entire. */
    private function lines(string $output): array
    {
        return explode("\n", rtrim($output, "\n"));
    }

    /** Print the list and return its code; prove printing wrote nothing. */
    private function printed(SignableDocument $document, ?string &$output = null): string
    {
        $before = [$this->profileLines(), ContractActivity::count()];
        [$exit, $output] = $this->runCommand($document);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, [$this->profileLines(), ContractActivity::count()], 'Printing writes nothing');
        $this->assertSame(1, preg_match('/--apply-as-printed=(\S+)/', $output, $match), $output);

        return $match[1];
    }

    private function assertRerunApplies(SignableDocument $document): void
    {
        [$exit, $output] = $this->runCommand($document, $this->printed($document));
        $this->assertSame(0, $exit, $output);
        $this->assertSame('status=applied', last($this->lines($output)));
    }

    private function assertRerunRefuses(string $reason, SignableDocument $document, ?string $code = null): string
    {
        $before = [$this->profileLines(), ContractActivity::count()];
        [$exit, $output] = $this->runCommand($document, $code);
        $this->assertSame(1, $exit, $output);
        $this->assertSame(['status=refused reason='.$reason, 'Nothing was written.'], array_slice($this->lines($output), -2));
        $this->assertSame($before, [$this->profileLines(), ContractActivity::count()], 'A refused re-run writes nothing');

        return $output;
    }

    /** A code that is not this list's: the whole output is the list as it is now without its code, and the refusal. */
    private function assertCodeRefused(SignableDocument $document, string $code): string
    {
        $this->printed($document, $printed);
        $before = [$this->profileLines(), ContractActivity::count()];
        [$exit, $output] = $this->runCommand($document, $code);
        $this->assertSame(1, $exit, $output);
        $this->assertSame([
            ...array_slice($this->lines($printed), 0, -1),
            'status=refused reason=rerun_code_does_not_match',
            'Nothing was written.',
            'That is not the code for this document\'s list of changes as it is now. Run this again without --apply-as-printed, read the list, and use the code printed with it.',
        ], $this->lines($output));
        $this->assertSame($before, [$this->profileLines(), ContractActivity::count()], 'A refused re-run writes nothing');

        return $output;
    }

    private function newestRecord(string $action = BillingApplyOnSign::APPLIED): ContractActivity
    {
        return ContractActivity::where('action', $action)->orderByDesc('id')->firstOrFail();
    }

    private function applied(array $changes): SignableDocument
    {
        $document = $this->finalChangeOrder($changes);
        $this->assertSame('applied', $this->billing()->afterFinal($document, null));

        return $document;
    }

    /** The lines without updated_at, which every write moves. */
    private function values(): array
    {
        return array_map(fn (array $row) => array_diff_key($row, ['updated_at' => 1]), $this->profileLines());
    }

    // ---- restore ----

    public function test_only_the_newest_applied_document_restores_and_then_the_one_before(): void
    {
        $original = $this->values();
        $this->contract->lines()->where('sort_order', 0)->update(['unit_price' => '46.00']);
        $agreement = $this->agreement();
        $signed = $this->values();
        $change = $this->applied([0 => ['unit_price' => '48.00']]);
        $lines = $this->profileLines();
        $this->assertSame('refused:restore_later_apply_stands', $this->billing()->restore($agreement, $this->admin));
        $this->assertSame($lines, $this->profileLines());
        $appliedRecord = $this->newestRecord();
        $this->assertSame('restored', $this->billing()->restore($change, $this->admin));
        $this->assertEquals($signed, $this->values());
        $this->assertSame($appliedRecord->id, $this->newestRecord(BillingApplyOnSign::RESTORED)->changes['applied_record_id']);
        $this->assertSame('restored', $this->billing()->restore($agreement, $this->admin));
        $this->assertEquals($original, $this->values());
    }

    private function anHourLater(): void
    {
        Carbon::setTestNow(now()->addHour());
    }

    /** On a clock that moves: restoring the change order moves updated_at, and that alone must not stop the next restore. */
    public function test_both_documents_restore_in_turn_while_the_clock_moves(): void
    {
        $original = $this->values();
        $this->contract->lines()->where('sort_order', 0)->update(['unit_price' => '46.00']);
        $this->anHourLater();
        $agreement = $this->agreement();
        $signed = $this->values();
        $this->anHourLater();
        $change = $this->applied([0 => ['unit_price' => '48.00']]);
        $this->anHourLater();
        $this->assertSame('restored', $this->billing()->restore($change, $this->admin));
        $this->assertEquals($signed, $this->values());
        $this->anHourLater();
        $this->assertSame('restored', $this->billing()->restore($agreement, $this->admin));
        $this->assertEquals($original, $this->values());
    }

    /** updated_at is the only column left out: a hand edit to any other still refuses, until it is put back. */
    public function test_a_hand_edit_still_stops_a_restore_until_it_is_put_back(): void
    {
        $agreement = $this->agreement();
        $sku = $this->storage(null);
        $licence = LicenseType::create(['vendor' => 'example', 'vendor_sku_id' => 'example-1', 'name' => 'Example licence'])->id;
        $edits = [
            'license_type_id' => $licence, 'usage_license_type_id' => $licence, 'base_license_type_id' => $licence,
            'halo_id' => 7, 'sku_id' => $sku->id, 'included_per_base_unit' => 3, 'overage_divisor' => 2, 'description' => 'Example hand edit',
            'unit_price' => '46.00', 'pricing_tiers' => '[{"up_to":null,"unit_price":1}]', 'pricing_mode' => 'volume', 'unit_cost_override' => '3.21',
            'prepaid_time_override' => 5, 'quantity_type' => 'per_user', 'fixed_quantity' => '5.00', 'is_taxable' => 1, 'sort_order' => 8,
            'created_at' => '2026-01-01 00:00:00',
        ];
        $row = $this->profileLine(0);
        // The rest name the row or its owner.
        $this->assertSame([], array_values(array_diff(array_keys($row), array_keys($edits), ['id', 'profile_id', 'updated_at'])));
        foreach ($edits as $column => $value) {
            $this->anHourLater();
            $this->editProfile(0, [$column => $value, 'updated_at' => now()]);
            $this->assertSame('refused:restore_line_changed', $this->billing()->restore($agreement, $this->admin), $column);
            $this->editProfile(0, [$column => $row[$column], 'updated_at' => now()]);
        }
        $this->assertSame('restored', $this->billing()->restore($agreement, $this->admin));
    }

    /** A loop of parent links, which only hand-made rows can form, must end. The alarm turns an endless loop into a failure. */
    public function test_a_loop_of_parent_links_ends(): void
    {
        $agreement = $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        DB::table('signable_documents')->where('id', $agreement->id)->update(['parent_document_id' => $change->id]);
        $chain = ChangeOrderChain::locked($this->contract->id);
        $this->assertTrue(function_exists('pcntl_alarm'), 'pcntl is needed to stop an endless loop');
        $async = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn () => throw new RuntimeException('The loop of parent links did not end'));
        pcntl_alarm(5);
        try {
            $after = $chain->after($agreement);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
        $this->assertSame([$change->id, $agreement->id], array_column($after, 'id'));
    }

    /** Even a chain that is broken in the middle keeps the order: a change order two steps on still stands. */
    public function test_a_later_apply_two_steps_on_also_blocks_a_restore(): void
    {
        $agreement = $this->agreement();
        $first = $this->applied([0 => ['unit_price' => '48.00']]);
        $this->applied([0 => ['unit_price' => '51.00']]);
        ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::RESTORED, 'changes' => ['document_id' => $first->id], 'created_at' => now()]);
        $this->assertSame('refused:restore_later_apply_stands', $this->billing()->restore($agreement, $this->admin));
    }

    public function test_a_restore_after_a_rerun_returns_to_the_hand_edited_profile(): void
    {
        $this->agreement();
        $change = $this->applied([0 => ['unit_price' => '48.00']]);
        $this->assertSame('restored', $this->billing()->restore($change, $this->admin));
        $this->editProfile(0, ['unit_price' => '46.50', 'unit_cost_override' => '3.21']);
        $this->editProfile(1, ['is_taxable' => 1]);
        $edited = $this->values();
        $this->assertRerunApplies($change);
        $this->assertNotEquals($edited, $this->values());
        $this->assertSame('restored', $this->billing()->restore($change, $this->admin));
        $this->assertEquals($edited, $this->values(), 'The state just before the re-run, not before the first apply');
        $this->assertSame('refused:restore_already_done', $this->billing()->restore($change, $this->admin));
    }

    public function test_records_that_do_not_alternate_refuse_to_restore(): void
    {
        $agreement = $this->agreement();
        $record = $this->newestRecord();
        $again = fn (string $action) => ContractActivity::create(['contract_id' => $this->contract->id, 'action' => $action, 'changes' => $record->changes, 'created_at' => now()]);
        $second = $again(BillingApplyOnSign::APPLIED);
        $this->assertSame('refused:restore_record_missing', $this->billing()->restore($agreement, $this->admin));
        $second->delete();
        $again(BillingApplyOnSign::RESTORED);
        $again(BillingApplyOnSign::RESTORED);
        $again(BillingApplyOnSign::APPLIED);
        $this->assertSame('refused:restore_record_missing', $this->billing()->restore($agreement, $this->admin));
        ContractActivity::where('action', BillingApplyOnSign::APPLIED)->delete();
        $this->assertSame('refused:restore_record_missing', $this->billing()->restore($agreement, $this->admin));
        ContractActivity::where('action', BillingApplyOnSign::RESTORED)->delete();
        $this->assertSame('refused:restore_record_missing', $this->billing()->restore($agreement, $this->admin));
    }

    // ---- the re-run: what it prints and writes ----

    public function test_it_prints_the_dates_and_every_change_then_writes_every_line(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        // A drift refusal at signing, with hand edits on lines the change order does not touch.
        $this->editProfile(0, ['unit_price' => '46.00', 'fixed_quantity' => '5.00']);
        $this->editProfile(1, ['pricing_tiers' => json_encode([['up_to' => null, 'unit_price' => 3]]), 'pricing_mode' => 'volume', 'fixed_quantity' => '9.00']);
        $this->editProfile(2, ['is_taxable' => 0, 'unit_cost_override' => '3.21']);
        $this->assertSame('refused:change_order_profile_drifted', $this->billing()->afterFinal($change, null));
        $before = $this->profileLines();

        $code = $this->printed($change, $output);
        $list = [
            'Last billing run: 2026-12-01. Document sent: 2026-12-15.',
            'This writes the signed values to every line of the recurring profile. It overwrites changes made by hand on any line.',
            'Line '.$this->rows[0].' "Example care", rate: 46 -> 48.00',
            'Line '.$this->rows[0].' "Example care", quantity: 5 -> 2.00',
            'Line '.$this->rows[1].' "Example endpoints", rate bands: Up to unlimited: 3 -> Up to 10: 12; Up to unlimited: 9',
            'Line '.$this->rows[1].' "Example endpoints", pricing mode: volume -> graduated',
            'Line '.$this->rows[2].' "Example support", taxable: no -> yes',
            'Nothing was written. To write exactly these changes, run this again with --apply-as-printed='.$code,
        ];
        $printed = explode("\n", trim($output));
        sort($printed);
        $sorted = $list;
        sort($sorted);
        $this->assertSame($sorted, $printed, 'Every change and nothing else');
        $this->assertLessThan(strpos($output, 'Line '), strpos($output, 'It overwrites changes made by hand on any line.'), 'The warning stands above the list');

        [$exit, $output] = $this->runCommand($change, $code);
        $this->assertSame(0, $exit, $output);
        $written = $this->lines($output);
        $this->assertSame('status=applied', array_pop($written));
        sort($written);
        $listed = array_slice($list, 0, -1);
        sort($listed);
        $this->assertSame($listed, $written, 'The writing run prints the list too');
        $after = $before;
        $after[0] = ['unit_price' => 48, 'fixed_quantity' => 2] + $after[0];
        $after[1] = ['pricing_tiers' => '[{"up_to":10,"unit_price":12},{"up_to":null,"unit_price":9}]', 'pricing_mode' => 'graduated'] + $after[1];
        $after[2] = ['is_taxable' => 1] + $after[2];
        $this->assertEquals($after, $this->profileLines());
        $record = $this->newestRecord();
        $this->assertSame($this->admin->id, $record->user_id);
        $this->assertEquals([$change->id, $before, $after, '2026-12-01', false], [
            $record->changes['document_id'], $record->changes['before'], $record->changes['after'], $record->changes['last_run_date'], $record->changes['run_since_sent'],
        ]);
        $this->assertNull(BillingApplyOnSign::refusalFor($change), 'The refusal is cleared from the card');
        [$exit, $output] = $this->runCommand($change, $code);
        $this->assertSame([0, ['status=replayed', 'Billing for this document is already applied. Nothing was written.']], [$exit, $this->lines($output)]);
        $this->assertCount(2, ContractActivity::where('action', BillingApplyOnSign::APPLIED)->get());
    }

    /** No applied, restored or refused record at all: the same rules as after a refusal. */
    public function test_a_final_document_with_no_billing_record_applies(): void
    {
        $this->template->update(['apply_billing_on_sign' => false]);
        $agreement = $this->agreement();
        $this->template->update(['apply_billing_on_sign' => true]);
        $this->assertSame([BillingApplyOnSign::SENT], ContractActivity::pluck('action')->all());
        $this->editProfile(0, ['unit_price' => '40.00']);
        $this->assertCodeRefused($agreement, '20261201-0123456789abcdef');
        $this->profile->update(['is_active' => false]);
        $this->assertRerunRefuses('profile_inactive', $agreement);
        $this->profile->update(['is_active' => true]);
        $this->assertRerunApplies($agreement);
        $this->assertEquals(45, $this->profileLine(0)['unit_price']);

        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertRerunApplies($change);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
    }

    public function test_a_profile_that_already_holds_every_value_is_said_so_and_recorded(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['unit_price' => '48.00']);
        $lines = $this->profileLines();
        $code = $this->printed($change, $output);
        $this->assertCodeRefused($change, '20261201-0123456789abcdef');
        $this->assertSame([
            'Last billing run: 2026-12-01. Document sent: 2026-12-15.',
            'This writes the signed values to every line of the recurring profile. It overwrites changes made by hand on any line.',
            'The profile already holds every signed value, so no value would change. Billing would be recorded as applied.',
            'Nothing was written. To write exactly these changes, run this again with --apply-as-printed='.$code,
        ], $this->lines($output));
        $this->assertSame(0, $this->runCommand($change, $code)[0]);
        $this->assertSame($lines, $this->profileLines());
        $this->assertSame($change->id, $this->newestRecord()->changes['document_id']);
    }

    public function test_a_description_that_looks_like_console_styling_is_printed_whole(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['description' => 'Example <info>new</info> care']]);
        $this->editProfile(0, ['description' => 'Example <error>old</error> care']);
        $this->printed($change, $output);
        $this->assertStringContainsString('description: Example <error>old</error> care -> Example <info>new</info> care', $output);
    }

    // ---- the code ----

    private function driftedChangeOrder(): SignableDocument
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['unit_price' => '46.00']);

        return $change;
    }

    public function test_a_code_from_before_a_value_moved_refuses(): void
    {
        $change = $this->driftedChangeOrder();
        $code = $this->printed($change);
        $this->editProfile(0, ['unit_price' => '47.00']);
        $this->assertCodeRefused($change, $code);
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->editProfile(2, ['is_taxable' => 0]);
        $this->assertCodeRefused($change, $code);
    }

    public function test_a_code_from_before_the_last_run_date_moved_refuses(): void
    {
        $change = $this->driftedChangeOrder();
        $code = $this->printed($change);
        foreach (['2026-12-02', '2026-12-15', null] as $date) {
            $this->profile->fresh()->update(['last_run_date' => $date]);
            $this->assertCodeRefused($change, $code);
        }
        $never = $this->printed($change, $output);
        $this->assertSame('Last billing run: never. Document sent: 2026-12-15.', $this->lines($output)[0]);
        $this->profile->fresh()->update(['last_run_date' => '2026-12-01']);
        $this->assertCodeRefused($change, $never);
    }

    public function test_a_code_from_before_the_sent_date_moved_refuses(): void
    {
        $change = $this->driftedChangeOrder();
        $code = $this->printed($change);
        DB::table('signable_documents')->where('id', $change->id)->update(['sent_at' => '2026-12-14 18:00:00']);
        $this->assertCodeRefused($change, $code);
    }

    public function test_a_made_up_code_on_a_first_run_refuses(): void
    {
        $change = $this->driftedChangeOrder();
        foreach (['yes', '', '1', '20261201-0123456789abcdef', '20261201-'] as $code) {
            $output = $this->assertCodeRefused($change, $code);
            $this->assertStringContainsString('Line '.$this->rows[0], $output, 'The list is printed first');
        }
    }

    /** A made-up code that names another date: nothing moved, so the refusal must not say that something did. */
    public function test_a_made_up_code_with_another_date_refuses_with_the_same_words(): void
    {
        $change = $this->driftedChangeOrder();
        foreach (['20261130-0123456789abcdef', 'never-0123456789abcdef'] as $code) {
            $output = $this->assertCodeRefused($change, $code);
            $this->assertSame([
                'Last billing run: 2026-12-01. Document sent: 2026-12-15.',
                'This writes the signed values to every line of the recurring profile. It overwrites changes made by hand on any line.',
                'Line '.$this->rows[0].' "Example care", rate: 46 -> 48.00',
                'status=refused reason=rerun_code_does_not_match',
                'Nothing was written.',
                'That is not the code for this document\'s list of changes as it is now. Run this again without --apply-as-printed, read the list, and use the code printed with it.',
            ], $this->lines($output));
        }
    }

    public function test_a_code_for_one_document_does_not_pass_another(): void
    {
        $change = $this->driftedChangeOrder();
        $code = $this->printed($change);
        // The same lines, dates and changes, but another document in its place.
        $twin = (array) DB::table('signable_documents')->where('id', $change->id)->first();
        unset($twin['id']);
        DB::table('signable_documents')->where('id', $change->id)->update(['status' => 'void']);
        $twin = SignableDocument::findOrFail(DB::table('signable_documents')->insertGetId(['version' => 2] + $twin));
        ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::SENT,
            'changes' => ['document_id' => $twin->id, 'client_id' => $this->contract->client_id], 'created_at' => now()]);
        $this->assertCodeRefused($twin, $code);
        $this->assertRerunApplies($twin);
    }

    public function test_a_code_for_other_stored_lines_refuses(): void
    {
        $change = $this->driftedChangeOrder();
        $code = $this->printed($change);
        // The same values written another way: the list is the same, the document's lines are not.
        $json = json_encode($change->rendered_lines, JSON_PRETTY_PRINT);
        DB::table('signable_documents')->where('id', $change->id)->update(['rendered_lines' => $json, 'rendered_lines_sha256' => hash('sha256', $json)]);
        $this->assertCodeRefused($change, $code);
    }

    // ---- what the re-run allows and signing does not ----

    public function test_added_removed_and_recounted_lines_apply_once_the_profile_has_them(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([
            0 => ['unit_price' => '48.00'], 1 => ['quantity_type' => 'per_user'], 2 => null, 3 => ['description' => 'Example new line', 'unit_price' => '20.00'],
        ]);
        $this->assertStringStartsWith('refused:', $this->billing()->afterFinal($change, null));
        $this->assertRerunRefuses('paired_line_identity_changed', $change);
        $this->editProfile(1, ['quantity_type' => 'per_user']);
        $this->assertRerunRefuses('unpaired_frozen_line', $change);
        $new = $this->profile->lines()->create(['description' => 'Example new line', 'unit_price' => '1.00', 'quantity_type' => 'fixed', 'fixed_quantity' => '1.00', 'is_taxable' => false, 'sort_order' => 3]);
        $this->assertRerunRefuses('unpaired_profile_line', $change);
        DB::table('recurring_invoice_profile_lines')->where('id', $this->rows[2])->delete();
        $this->assertRerunApplies($change);
        $this->assertSame('20.00', $new->fresh()->unit_price);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
    }

    public function test_a_changed_volume_card_applies_only_while_the_product_has_that_card(): void
    {
        $sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.50']);
        $storage = ['sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb'];
        $this->contract->lines()->where('sort_order', 0)->update($storage);
        $this->editProfile(0, $storage);
        $this->agreement();
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $change = $this->finalChangeOrder([]);
        $this->assertSame('refused:change_unappliable_volume_tiers', $this->billing()->afterFinal($change, null));
        $sku->backupStorageTiers()->update(['unit_price' => '0.70']);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $this->assertRerunApplies($change);
    }

    /** A storage product with this volume card, or with none. */
    private function storage(?string $rate): Sku
    {
        $sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        if ($rate !== null) {
            $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => $rate]);
        }

        return $sku;
    }

    /** A final change order that adds a storage line, with staff's matching row already on the profile. */
    private function addedStorageLine(Sku $sku): SignableDocument
    {
        $this->agreement();
        $line = ['description' => 'Example storage', 'sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb', 'unit_price' => '2.00'];
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00'], 3 => $line]);
        $this->profile->lines()->create(['unit_price' => '1.00', 'fixed_quantity' => '1.00', 'is_taxable' => false, 'sort_order' => 3] + $line);

        return $change;
    }

    public function test_an_added_line_applies_while_the_product_still_has_the_signed_card(): void
    {
        $change = $this->addedStorageLine($this->storage('0.50'));
        $this->assertEquals([['up_to_gb' => null, 'unit_price' => 0.5]], $change->rendered_lines[3]['sku_volume_tiers']);
        $this->assertRerunApplies($change);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
    }

    public function test_an_added_line_whose_product_card_moved_refuses_and_writes_nothing(): void
    {
        $sku = $this->storage('0.50');
        $change = $this->addedStorageLine($sku);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
        $this->assertEquals(45, $this->profileLine(0)['unit_price']);
    }

    public function test_an_added_line_signed_with_a_card_refuses_once_the_product_has_none(): void
    {
        $sku = $this->storage('0.50');
        $change = $this->addedStorageLine($sku);
        $this->assertEquals([['up_to_gb' => null, 'unit_price' => 0.5]], $change->rendered_lines[3]['sku_volume_tiers']);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->delete();
        $before = $this->profileLines();
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
        $this->assertSame($before, $this->profileLines());
    }

    public function test_an_added_line_with_no_card_applies(): void
    {
        $change = $this->addedStorageLine($this->storage(null));
        $this->assertArrayNotHasKey('sku_volume_tiers', $change->rendered_lines[3]);
        $this->assertRerunApplies($change);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
    }

    public function test_an_added_line_signed_with_no_card_refuses_once_the_product_has_one(): void
    {
        $sku = $this->storage(null);
        $change = $this->addedStorageLine($sku);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        $before = $this->profileLines();
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
        $this->assertSame($before, $this->profileLines());
    }

    /** Line 0 becomes a storage line on this product; the agreement is signed with the card the product has now. */
    private function agreementOnStorage(Sku $sku): void
    {
        $storage = ['sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb'];
        $this->contract->lines()->where('sort_order', 0)->update($storage);
        $this->editProfile(0, $storage);
        $this->agreement();
    }

    /** Refused at signing and in the re-run, with no billing line written. */
    private function assertStaleCardRefusesBothWays(SignableDocument $change): void
    {
        $before = $this->profileLines();
        $this->assertSame('refused:change_unappliable_volume_tiers', $this->billing()->afterFinal($change, null));
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $this->assertSame($before, $this->profileLines());
    }

    public function test_a_changed_rate_signed_with_no_card_refuses_once_the_product_has_one(): void
    {
        $sku = $this->storage(null);
        $this->agreementOnStorage($sku);
        $change = $this->finalChangeOrder([0 => ['unit_price' => '2.00']]);
        $this->assertArrayNotHasKey('sku_volume_tiers', $change->rendered_lines[0]);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        $this->assertStaleCardRefusesBothWays($change);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
    }

    /** Removing a line's own bands leaves it to the product's card, though its rate stays the same. */
    #[DataProvider('bothWays')]
    public function test_removed_bands_signed_with_no_card_refuse_once_the_product_has_one(bool $atSigning): void
    {
        $sku = $this->storage(null);
        $bands = [['up_to' => null, 'unit_price' => 2]];
        $this->contract->lines()->where('sort_order', 0)->sole()->update(['pricing_tiers' => $bands]);
        $this->editProfile(0, ['pricing_tiers' => json_encode($bands)]);
        $this->agreementOnStorage($sku);
        $change = $this->finalChangeOrder([0 => ['pricing_tiers' => null]]);
        $this->assertArrayNotHasKey('sku_volume_tiers', $change->rendered_lines[0]);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        $before = $this->profileLines();
        if ($atSigning) {
            $this->assertSame('refused:change_unappliable_volume_tiers', $this->billing()->afterFinal($change, null));
        } else {
            $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
            $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
        }
        $this->assertSame($before, $this->profileLines());
    }

    /** Bands changed to other bands: the line's own bands still win over the product's card, so no unsigned card is used. */
    #[DataProvider('bothWays')]
    public function test_a_line_that_keeps_bands_of_its_own_applies_though_the_product_has_a_card(bool $atSigning): void
    {
        $sku = $this->storage(null);
        $bands = fn (int $rate): array => [['up_to' => null, 'unit_price' => $rate]];
        $this->contract->lines()->where('sort_order', 0)->sole()->update(['pricing_tiers' => $bands(2)]);
        $this->editProfile(0, ['pricing_tiers' => json_encode($bands(2))]);
        $this->agreementOnStorage($sku);
        $change = $this->finalChangeOrder([0 => ['pricing_tiers' => $bands(3)]]);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        if ($atSigning) {
            $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        } else {
            $this->assertRerunApplies($change);
        }
        $this->assertSame($bands(3), json_decode($this->profileLine(0)['pricing_tiers'], true));
    }

    /** The change order moves a line onto the storage basis and staff do the same on the profile, as the re-run needs. */
    public function test_a_basis_changed_to_storage_with_no_card_refuses_once_the_product_has_one(): void
    {
        $sku = $this->storage(null);
        $this->contract->lines()->where('sort_order', 0)->update(['sku_id' => $sku->id]);
        $this->editProfile(0, ['sku_id' => $sku->id]);
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['quantity_type' => 'per_backup_storage_gb']]);
        $this->assertSame('refused:change_unappliable_quantity_type', $this->billing()->afterFinal($change, null));
        $this->editProfile(0, ['quantity_type' => 'per_backup_storage_gb']);
        $code = $this->printed($change);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change, $code);
        $sku->backupStorageTiers()->delete();
        $this->assertRerunApplies($change);
    }

    #[DataProvider('bothWays')]
    public function test_a_changed_rate_signed_with_no_card_applies_while_the_product_has_none(bool $atSigning): void
    {
        $this->agreementOnStorage($this->storage(null));
        $change = $this->finalChangeOrder([0 => ['unit_price' => '2.00']]);
        if ($atSigning) {
            $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        } else {
            $this->assertRerunApplies($change);
        }
        $this->assertEquals(2, $this->profileLine(0)['unit_price']);
    }

    #[DataProvider('bothWays')]
    public function test_a_changed_line_whose_rate_did_not_change_is_not_checked(bool $atSigning): void
    {
        $sku = $this->storage(null);
        $this->agreementOnStorage($sku);
        $change = $this->finalChangeOrder([0 => ['is_taxable' => true]]);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        if ($atSigning) {
            $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        } else {
            $this->assertRerunApplies($change);
        }
        $this->assertEquals(1, $this->profileLine(0)['is_taxable']);
    }

    public static function bothWays(): array
    {
        return ['at signing' => [true], 're-run' => [false]];
    }

    /** Why such lines are refused: billing prices such a line from the product's card, not from its own rate. */
    public function test_billing_prices_a_line_signed_with_no_card_from_the_card_the_product_has_now(): void
    {
        $sku = $this->storage(null);
        $this->assertRerunApplies($this->addedStorageLine($sku));
        Asset::factory()->create(['client_id' => $this->contract->client_id, 'is_active' => true, 'backup_cloud_bytes' => 100 * 1024 ** 3]);
        $price = fn (): array => collect(app(BillingService::class)->previewInvoice($this->profile->fresh())['lines'])
            ->where('description', 'Example storage')->map(fn (array $line) => [(float) $line['quantity'], (float) $line['unit_price']])->values()->all();
        $this->assertSame([[100.0, 2.0]], $price());
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
        $this->assertSame([[100.0, 0.6]], $price());
    }

    /** The facts INSTALL states about change_unappliable_volume_tiers: it refuses, a newer change order cannot be applied, and it cannot be voided. */
    public function test_a_change_order_with_a_stale_card_cannot_be_applied_passed_over_or_voided(): void
    {
        $sku = $this->storage('0.50');
        $change = $this->addedStorageLine($sku);
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $before = $this->profileLines();
        $this->assertRerunRefuses('change_unappliable_volume_tiers', $change);

        $newer = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->assertSame('refused:chain_parent_not_applied', $this->billing()->afterFinal($newer, null));
        $this->assertRerunRefuses('chain_parent_not_applied', $newer);

        try {
            app(SigningService::class)->void($change);
            $this->fail('A final change order was voided');
        } catch (RuntimeException $refusal) {
            $this->assertSame('signing_void_unavailable', $refusal->getMessage());
        }
        $this->assertSame('signed', $change->fresh()->status);
        $this->assertSame($before, $this->profileLines());
    }

    public function test_install_says_what_each_refusal_means(): void
    {
        $rows = array_values(array_filter(file(base_path('docs/INSTALL.md')), fn (string $row) => str_starts_with($row, '| Apply billing by hand |')));
        $this->assertCount(1, $rows);
        $this->assertStringEndsWith(
            ' If it refuses with billing_run_due, a billing run is due for the profile; a profile more than one billing cycle behind keeps refusing until billing has caught up.'
            .' If it refuses with change_unappliable_volume_tiers, the product\'s volume rate card is no longer the one the client signed. This command will not apply it, and billing stays as it was. Do not change the product\'s card to make it pass: the card is shared, and every client billed from it would be billed from the old card. A new change order cannot be applied while this one is unapplied, and a final document cannot be voided, so this needs a developer.'
            ." It refuses with the same code when the change order added a line, or changed a line's rate, rate bands, quantity basis or volume rate card, and that line was signed with no volume rate card but billing would now price it from the product's card, a card the client never signed. Do not remove the product's card to make it pass: every other client billed from it would lose it. This needs a developer too. |\n",
            $rows[0],
        );
    }

    /**
     * This change order added or changed none of these cards, so a moved product
     * card does not stop it: line 0 changes in another field, line 1 stays as it
     * was, line 2 is removed.
     */
    public function test_unchanged_and_removed_lines_are_not_checked_against_the_products_card(): void
    {
        $sku = $this->storage('0.50');
        $storage = ['sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb', 'pricing_tiers' => null];
        foreach ([0, 1, 2] as $position) {
            $this->contract->lines()->where('sort_order', $position)->update($storage);
            $this->editProfile($position, $storage);
        }
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['is_taxable' => true], 2 => null]);
        DB::table('recurring_invoice_profile_lines')->where('id', $this->rows[2])->delete();
        $sku->backupStorageTiers()->update(['unit_price' => '0.60']);
        $this->assertRerunApplies($change);
        $this->assertEquals(1, $this->profileLine(0)['is_taxable']);
    }

    // ---- what the card says after billing_run_due ----

    public static function kinds(): array
    {
        return ['agreement' => ['agreement'], 'change order' => ['change_order']];
    }

    /** A document refused at signing because a billing run is due, today unless a date is given. It signs 46.00 on the first line. */
    private function refusedWhileARunIsDue(string $kind, string $due = '2026-12-15'): SignableDocument
    {
        if ($kind === 'agreement') {
            $this->contract->lines()->where('sort_order', 0)->update(['unit_price' => '46.00']);
            $this->profile->update(['next_run_date' => $due]);
            $document = $this->agreement();
        } else {
            $this->agreement();
            $document = $this->finalChangeOrder([0 => ['unit_price' => '46.00']]);
            $this->profile->update(['next_run_date' => $due]);
            $this->assertSame('refused:billing_run_due', $this->billing()->afterFinal($document, null));
        }
        $this->assertSame($kind, $document->kind);
        $this->assertSame('billing_run_due', BillingApplyOnSign::refusalFor($document));
        $this->assertEquals(45, $this->profileLine(0)['unit_price']);

        return $document;
    }

    #[DataProvider('kinds')]
    public function test_the_card_says_what_to_do_after_a_billing_run_due_refusal(string $kind): void
    {
        $this->assertTheCardSaysARunWasDue($this->refusedWhileARunIsDue($kind));
    }

    private function assertTheCardSaysARunWasDue(SignableDocument $document): void
    {
        $sentence = 'Billing was not changed because a billing run was due for this profile. Once no billing run is due for it, an administrator can apply the signed values with signing:apply-billing. It lists every change before it writes anything.';
        $this->assertSame($sentence, BillingApplyOnSign::refusalHelpFor($document));
        $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk()
            ->assertSee('<small class="d-block text-danger">'.$sentence.'</small>', false);
    }

    /** Two cycles behind: one run makes one invoice and the profile is still due, so only the second run clears the way. */
    #[DataProvider('kinds')]
    public function test_a_profile_two_cycles_behind_still_refuses_after_one_run(string $kind): void
    {
        $document = $this->refusedWhileARunIsDue($kind, '2026-11-01');
        $run = fn (): array => array_column(app(BillingService::class)->generateInvoicesForDueProfiles(), 'status');
        $this->assertSame(['created'], $run());
        $this->assertSame(1, Invoice::count());
        $this->assertRerunRefuses('billing_run_due', $document);
        $this->assertTheCardSaysARunWasDue($document);
        $this->assertSame(['created'], $run());
        $this->assertRerunApplies($document);
        $this->assertEquals(46, $this->profileLine(0)['unit_price']);
    }

    /** That sentence: not while a run is due. */
    #[DataProvider('kinds')]
    public function test_a_rerun_refuses_while_the_billing_run_is_due(string $kind): void
    {
        $document = $this->refusedWhileARunIsDue($kind);
        $this->assertRerunRefuses('billing_run_due', $document);
        $this->profile->update(['next_run_date' => '2027-01-01']);
        $code = $this->printed($document);
        $this->profile->update(['next_run_date' => '2026-12-15']);
        $this->assertRerunRefuses('billing_run_due', $document, $code);
    }

    /** One cycle behind: billing's own run leaves no run due, and then the re-run applies with the code. */
    #[DataProvider('kinds')]
    public function test_a_rerun_applies_with_the_code_once_the_due_run_has_made_its_invoice(string $kind): void
    {
        $document = $this->refusedWhileARunIsDue($kind);
        $this->assertSame(['created'], array_column(app(BillingService::class)->generateInvoicesForDueProfiles(), 'status'));
        $this->assertEquals(45, Invoice::sole()->lines()->where('description', 'Example care')->sole()->unit_price, 'The run bills what the profile held');
        $code = $this->printed($document);
        $this->assertSame(0, $this->runCommand($document, $code)[0]);
        $this->assertEquals(46, $this->profileLine(0)['unit_price']);
        $this->assertNull(BillingApplyOnSign::refusalHelpFor($document));
    }

    public function test_a_billing_run_since_the_document_was_sent_needs_the_code_and_is_recorded(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->profile->update(['last_run_date' => '2026-12-15']);
        $this->assertSame('refused:invoiced_since_sent', $this->billing()->afterFinal($change, null));
        $code = $this->printed($change, $output);
        $this->assertSame([
            'Last billing run: 2026-12-15. Document sent: 2026-12-15.',
            'A billing run on 2026-12-15 came on or after the day this document was sent (2026-12-15).',
            'This writes the signed values to every line of the recurring profile. It overwrites changes made by hand on any line.',
        ], array_slice($this->lines($output), 0, 3));
        $this->assertSame(0, $this->runCommand($change, $code)[0]);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
        $this->assertSame(['2026-12-15', true], [$this->newestRecord()->changes['last_run_date'], $this->newestRecord()->changes['run_since_sent']]);
    }

    public function test_a_restored_document_applies_again_here_but_not_at_signing(): void
    {
        $this->agreement();
        $change = $this->applied([0 => ['unit_price' => '48.00']]);
        $this->assertSame('restored', $this->billing()->restore($change, $this->admin));
        $this->assertSame('replayed', $this->billing()->afterFinal($change, null));
        $this->assertEquals(45, $this->profileLine(0)['unit_price']);
        $this->assertRerunApplies($change);
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
    }

    public function test_two_change_orders_that_block_each_other_are_rerun_in_order(): void
    {
        $this->agreement();
        $first = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $second = $this->finalChangeOrder([0 => ['unit_price' => '51.00']]);
        $this->assertSame('refused:chain_not_newest', $this->billing()->afterFinal($first, null));
        $this->assertSame('refused:chain_parent_not_applied', $this->billing()->afterFinal($second, null));
        $this->assertRerunRefuses('chain_parent_not_applied', $second);
        $this->assertRerunApplies($first);
        $this->assertRerunApplies($second);
        $this->assertEquals(51, $this->profileLine(0)['unit_price']);
        // Only a hand-made record can leave the first unapplied under an applied second.
        ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::RESTORED, 'changes' => ['document_id' => $first->id], 'created_at' => now()]);
        $this->assertRerunRefuses('chain_later_applied', $first);
    }

    public function test_an_agreement_is_not_rerun_while_a_later_change_order_is_applied(): void
    {
        $agreement = $this->agreement();
        $this->applied([0 => ['unit_price' => '48.00']]);
        // Only a hand-made record can leave the agreement unapplied under an applied change order.
        ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::RESTORED, 'changes' => ['document_id' => $agreement->id], 'created_at' => now()]);
        $this->assertRerunRefuses('chain_later_applied', $agreement);
    }

    // ---- everything else stays live ----

    public function test_every_other_refusal_stands_with_and_without_a_code(): void
    {
        $agreement = $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $code = $this->printed($change);
        $set = fn (string $table, int $id, array $values) => DB::table($table)->where('id', $id)->update($values);
        $sent = ContractActivity::where('action', BillingApplyOnSign::SENT)->orderByDesc('id')->first();
        $option = json_encode(array_map(fn (array $line) => ['term' => '12 months'] + $line, $change->rendered_lines));
        $cases = [
            ['billing_run_due', 'recurring_invoice_profiles', $this->profile->id, ['next_run_date' => '2026-12-15']],
            ['profile_inactive', 'recurring_invoice_profiles', $this->profile->id, ['is_active' => 0]],
            ['rendered_lines_hash_mismatch', 'signable_documents', $change->id, ['rendered_lines_sha256' => str_repeat('0', 64)]],
            ['change_order_parent_hash_mismatch', 'signable_documents', $agreement->id, ['rendered_lines_sha256' => str_repeat('0', 64)]],
            ['option_line_unchosen', 'signable_documents', $change->id, ['rendered_lines' => $option, 'rendered_lines_sha256' => hash('sha256', $option)]],
            ['sent_at_missing', 'signable_documents', $change->id, ['sent_at' => null]],
            ['document_not_final', 'signable_documents', $change->id, ['status' => 'viewed']],
            ['chain_no_final_agreement', 'signable_documents', $agreement->id, ['status' => 'void']],
            ['chain_broken_link', 'signable_documents', $change->id, ['parent_document_id' => null]],
            ['client_at_send_unknown', 'contract_activities', $sent->id, ['action' => 'example_other']],
            ['client_changed_since_send', 'contracts', $this->contract->id, ['client_id' => Client::factory()->create()->id]],
            ['contract_unavailable', 'contracts', $this->contract->id, ['deleted_at' => now()]],
            ['template_does_not_apply_billing', 'agreement_templates', $this->template->id, ['apply_billing_on_sign' => 0]],
        ];
        foreach ($cases as [$reason, $table, $id, $values]) {
            $was = array_intersect_key((array) DB::table($table)->where('id', $id)->first(), $values);
            $set($table, $id, $values);
            $this->assertRerunRefuses($reason, $change);
            $this->assertRerunRefuses($reason, $change, $code);
            $set($table, $id, $was);
        }
        $second = \App\Models\RecurringInvoiceProfile::create(['contract_id' => $this->contract->id, 'name' => 'Example second', 'is_active' => true,
            'next_run_date' => '2027-01-01', 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30]);
        $this->assertRerunRefuses('profile_count', $change, $code);
        $second->delete();
        config(['signing.enabled' => false]);
        $this->assertRerunRefuses('signing_disabled', $change, $code);
        config(['signing.enabled' => true]);
        $this->assertSame(0, $this->runCommand($change, $code)[0], 'With everything back, the same code applies');
    }

    public function test_an_agreement_beside_a_second_final_one_refuses_as_at_signing(): void
    {
        $this->template->update(['apply_billing_on_sign' => false]);
        $agreement = $this->agreement();
        $this->template->update(['apply_billing_on_sign' => true]);
        $row = (array) DB::table('signable_documents')->where('id', $agreement->id)->first();
        unset($row['id']);
        DB::table('signable_documents')->insert(['version' => 9] + $row);
        $this->assertRerunRefuses('multiple_final_documents', $agreement);
    }

    public function test_only_an_admin_and_only_an_existing_document(): void
    {
        $change = $this->driftedChangeOrder();
        $tech = User::factory()->create(['role' => 'tech']);
        [$exit, $output] = $this->runCommand($change, null, $tech);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('reason=rerun_forbidden', $output);
        $this->assertStringNotContainsString('Line ', $output, 'Nothing is printed for anyone else');
        $this->assertSame(['status' => 'refused:rerun_forbidden'], $this->billing()->rerun($change, $tech));
        // The last four would be read as this admin if the text were only cast to a number.
        $id = $this->admin->id;
        foreach (['', '0', 'abc', '999999', $id.'x', ' '.$id, '0'.$id, $id."\n"] as $user) {
            $this->artisan('signing:apply-billing', ['document' => $change->id, '--user' => $user])->expectsOutputToContain('reason=rerun_forbidden')->assertFailed();
        }
        $this->artisan('signing:apply-billing', ['document' => 999999, '--user' => $this->admin->id])->expectsOutputToContain('reason=document_missing')->assertFailed();
        foreach ([$change->id.'x', ' '.$change->id, '0'.$change->id, $change->id."\n"] as $document) {
            $this->artisan('signing:apply-billing', ['document' => $document, '--user' => $id])->expectsOutputToContain('reason=document_missing')->assertFailed();
        }
        $this->artisan('signing:apply-billing', ['document' => 999999, '--user' => $tech->id])->expectsOutputToContain('reason=rerun_forbidden')->assertFailed();
    }

    /** Beside one final agreement, an accepted proposal passes every other check, so only its kind stops it. */
    public function test_an_accepted_proposal_is_not_rerun(): void
    {
        $document = $this->driftedChangeOrder();
        $code = $this->printed($document);
        DB::table('signable_documents')->where('id', $document->id)->update(['kind' => 'proposal', 'status' => 'accepted', 'parent_document_id' => null]);
        $this->assertTrue($document->fresh()->isFinal());
        $this->assertRerunRefuses('document_not_final', $document);
        $this->assertRerunRefuses('document_not_final', $document, $code);
    }

    public function test_the_help_says_what_the_code_is_and_that_hand_edits_are_overwritten(): void
    {
        $command = Artisan::all()['signing:apply-billing'];
        $this->assertSame('Apply a final signed document to its recurring profile. Prints every change and writes nothing until it is run again with the printed code. Overwrites hand edits on every line.', $command->getDescription());
        $this->assertSame('id of the admin running this, recorded as the actor (must be an admin)', $command->getDefinition()->getOption('user')->getDescription());
        $this->assertSame('the code printed with the list. It is a check that the list was printed, not a secret', $command->getDefinition()->getOption('apply-as-printed')->getDescription());
    }
}
