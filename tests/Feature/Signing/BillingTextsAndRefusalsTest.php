<?php

namespace Tests\Feature\Signing;

use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\ChangeOrderRefused;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * What staff read when a change order cannot be made or billing for a signed document is refused or printed, and which
 * rate bands stop a restore. Synthetic data only.
 */
class BillingTextsAndRefusalsTest extends TestCase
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

    // ---- the sentences about the line of change orders ----

    /** A document row put straight into the table, to build chains the service would not make. */
    private function row(SignableDocument $like, array $with): SignableDocument
    {
        $values = $with + ['pdf_path' => 'signing/'.uniqid().'.pdf', 'token_hash' => null] + $like->getRawOriginal();
        unset($values['id']);

        return SignableDocument::findOrFail(DB::table('signable_documents')->insertGetId($values));
    }

    private function changeOrderRow(SignableDocument $agreement, int $version, ?int $parentId, string $status = 'signed'): SignableDocument
    {
        return $this->row($agreement, ['kind' => 'change_order', 'version' => $version, 'parent_document_id' => $parentId, 'status' => $status]);
    }

    private function assertGenerateSays(string $code, string $sentence): void
    {
        try {
            app(SigningService::class)->generateChangeOrder($this->contract, $this->recipient());
        } catch (ChangeOrderRefused $refusal) {
            $this->assertSame([$code, $sentence], [$refusal->getMessage(), $refusal->reason]);

            return;
        }
        $this->fail('A change order was made');
    }

    public function test_two_signed_agreements_are_named_in_the_refusal(): void
    {
        $this->row($this->agreement(), ['version' => 2]);
        $this->assertGenerateSays('chain_second_final_agreement', 'This contract has more than one signed agreement, so it is not clear which one to change.');
    }

    public function test_two_change_orders_on_one_document_are_named_in_the_refusal(): void
    {
        $agreement = $this->agreement();
        $this->changeOrderRow($agreement, 1, $agreement->id);
        $this->changeOrderRow($agreement, 2, $agreement->id);
        $this->assertGenerateSays('chain_fork', 'Two change orders change the same document, so it is not clear which one comes next.');
    }

    public function test_a_change_order_that_leads_nowhere_is_named_in_the_refusal(): void
    {
        $agreement = $this->agreement();
        $first = $this->changeOrderRow($agreement, 1, $agreement->id);
        $second = $this->changeOrderRow($agreement, 2, $first->id);
        DB::table('signable_documents')->where('id', $first->id)->update(['parent_document_id' => $second->id]);
        $this->assertGenerateSays('chain_orphan_final', 'A final change order does not lead back to the signed agreement.');
    }

    /** The number in both sentences is the version of the change order with the bad link, 30 here, and not of its parent or of the newest one. */
    public function test_a_parent_that_is_not_final_and_a_broken_link_name_the_change_order(): void
    {
        $agreement = $this->agreement();
        $parent = $this->changeOrderRow($agreement, 70, $agreement->id, 'sent');
        $this->changeOrderRow($agreement, 30, $parent->id);
        $this->changeOrderRow($agreement, 90, $agreement->id);
        $this->assertGenerateSays('chain_parent_not_final', 'Change order 30 is final, but the document it changes is not.');
        $parent->update(['status' => 'void']);
        $this->assertGenerateSays('chain_broken_link', 'Change order 30 does not point to a usable agreement or change order on this contract.');
    }

    // ---- INSTALL and the help ----

    private function installRow(string $name): string
    {
        $rows = array_values(array_filter(file(base_path('docs/INSTALL.md')), fn (string $row) => str_starts_with($row, '| '.$name.' |')));
        $this->assertCount(1, $rows, $name);

        return $rows[0];
    }

    /** ChangeOrderRerunTest compares the rest of these two rows. */
    public function test_install_says_how_billing_is_applied_and_restored_by_hand(): void
    {
        $this->assertStringStartsWith(
            '| Undo an apply | `php artisan signing:restore-billing <document id> --user=<admin id>` puts the profile lines that were there at that document\'s newest apply back',
            $this->installRow('Undo an apply'),
        );
        $row = $this->installRow('Apply billing by hand');
        $this->assertStringStartsWith(
            '| Apply billing by hand | `php artisan signing:apply-billing <document id> --user=<admin id>` is for a final agreement or change order whose billing was refused or restored, or was never recorded.'
            .' The admin named in `--user` runs it themselves; nobody runs it in someone else\'s name. The first run writes nothing.'
            .' It prints the last billing run date, the sent date, every value it would change (old and new) and a code.'
            .' Read the list, then run it again with `--apply-as-printed=<code>`. It brings every line',
            $row,
        );
        $this->assertStringContainsString(
            ' and the quantity of a counted line. If anything on the list has moved since it was printed, it refuses and writes nothing.'
            .' The profile must already have the same lines as the document: add, remove or reword rows on the profile first.'
            .' The code only shows that the list was printed; it is not a secret. If it refuses with billing_run_due,',
            $row,
        );
    }

    public function test_the_help_names_the_document_argument(): void
    {
        $this->assertSame('signable document id', Artisan::all()['signing:apply-billing']->getDefinition()->getArgument('document')->getDescription());
    }

    // ---- the command ----

    /** @return array{0: int, 1: string} exit code and output of a run with --quiet */
    private function quietly(SignableDocument $document, array $with = []): array
    {
        $exit = Artisan::call('signing:apply-billing', $with + ['document' => $document->id, '--user' => $this->admin->id, '--quiet' => true]);

        return [$exit, Artisan::output()];
    }

    /** The stored profile lines, profiles, contract records, documents, contracts and contract lines. */
    private function stored(): array
    {
        return [
            $this->profileLines(),
            DB::table('recurring_invoice_profiles')->orderBy('id')->get()->toArray(),
            DB::table('contract_activities')->orderBy('id')->get()->toArray(),
            DB::table('signable_documents')->orderBy('id')->get()->toArray(),
            DB::table('contracts')->orderBy('id')->get()->toArray(),
            DB::table('contract_lines')->orderBy('id')->get()->toArray(),
        ];
    }

    /** Each quiet run is read beside the same run that prints, so an empty output is not just a run that had nothing to say. */
    public function test_quiet_prints_nothing_and_the_exit_code_tells_a_refusal_from_the_rest(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $before = $this->stored();
        $loud = fn (array $with = []): array => [Artisan::call('signing:apply-billing', $with + ['document' => $change->id, '--user' => $this->admin->id]), Artisan::output()];

        // No document has this id, so the reason shows that the user is checked first.
        $noAdmin = ['document' => 999999, '--user' => 0];
        $this->assertSame([1, ''], $this->quietly($change, $noAdmin));
        $this->assertSame([1, "status=refused reason=rerun_forbidden\nNothing was written.\n"], $loud($noAdmin));

        $wrongCode = ['--apply-as-printed' => '20261201-0123456789abcdef'];
        $this->assertSame([1, ''], $this->quietly($change, $wrongCode));
        [$exit, $output] = $loud($wrongCode);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("status=refused reason=rerun_code_does_not_match\nNothing was written.\n", $output);

        $this->assertSame([0, ''], $this->quietly($change), 'The list');
        [$exit, $output] = $loud();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('"Example care", rate: ', $output);
        $this->assertEquals($before, $this->stored(), 'None of these writes');

        $code = ['--apply-as-printed' => $this->billing()->rerun($change, $this->admin)['plan']['code']];
        DB::beginTransaction();
        [$exit, $output] = $loud($code);
        DB::rollBack();
        $this->assertSame(0, $exit);
        $this->assertStringEndsWith("\nstatus=applied\n", $output);
        $this->assertEquals($before, $this->stored(), 'The apply that printed is rolled back');
        $this->assertSame([0, ''], $this->quietly($change, $code), 'The apply');
        $this->assertEquals(48, $this->profileLine(0)['unit_price'], 'It wrote, and said nothing');

        $applied = $this->stored();
        $this->assertSame([0, ''], $this->quietly($change), 'Already applied');
        $this->assertSame([0, "status=replayed\nBilling for this document is already applied. Nothing was written.\n"], $loud());
        $this->assertEquals($applied, $this->stored(), 'Neither of these two writes');
    }

    /** @return array<string, array{string}> */
    public static function spelledCodeLengths(): array
    {
        return [
            'no digits' => ['\u{}'], 'one digit' => ['\u{A}'], 'two digits' => ['\u{41}'], 'three digits' => ['\u{00A}'], 'four digits' => ['\u{000A}'], 'five digits' => ['\u{E0001}'], 'small letters' => ['\u{e0001}'],
            'six digits' => ['\u{10FFFF}'], 'seven digits' => ['\u{000000A}'], 'nine digits' => ['\u{00000000A}'], 'eight digits' => ['\u{0000000A}'], 'no end' => ['\u{'], 'no end, then text' => ['\u{41 and more'],
        ];
    }

    #[DataProvider('spelledCodeLengths')]
    public function test_a_spelled_code_of_any_length_is_marked_in_the_list(string $spelled): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->editProfile(0, ['description' => 'Example care'.$spelled]);
        $this->assertSame(0, Artisan::call('signing:apply-billing', ['document' => $change->id, '--user' => $this->admin->id]));
        $marked = 'Example care\u{005C}'.substr($spelled, 1);
        $this->assertContains('Line '.$this->rows[0].' "'.$marked.'", description: '.$marked.' -> Example care', explode("\n", Artisan::output()));
    }

    // ---- the signing card ----

    private function card(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk();
    }

    /** The card reads the refusal as it was recorded. It does not compare the profile again. */
    public function test_the_card_still_names_the_newest_hand_edit_after_that_edit_was_undone(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00'], 1 => ['pricing_mode' => 'volume']]);
        [$rate, $mode] = [$this->profileLine(0)['unit_price'], $this->profileLine(1)['pricing_mode']];
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->assertSame('refused:change_order_profile_drifted', $this->billing()->afterFinal($change, null));
        $this->editProfile(0, ['unit_price' => $rate]);
        $this->editProfile(1, ['pricing_mode' => 'volume']);
        $this->assertSame('refused:change_order_profile_drifted', $this->billing()->afterFinal($change, null));
        // The older edit is back and the newest is gone, so a fresh comparison would name line 0.
        $this->editProfile(0, ['unit_price' => '46.00']);
        $this->editProfile(1, ['pricing_mode' => $mode]);
        $this->card()->assertSee('was made from on Example endpoints, pricing mode. An administrator', false)
            ->assertDontSee('was made from on Example care', false);
    }

    /**
     * The reasons written as text under app/Services/Signing in one of the three forms searched for below, apart from the
     * two that have advice. A reason put together in another way is not found; example_new_reason stands for those.
     */
    private function reasonsWithoutAdvice(): array
    {
        $code = implode('', array_map(fn (\SplFileInfo $file): string => file_get_contents($file->getPathname()), File::allFiles(app_path('Services/Signing'))));
        $found = [];
        foreach (["/(?:BillingApplyRefused|ChangeOrderRefused)\\(\\s*'([a-z_]+)'/", "/recordRefusal\\([^;]*?'([a-z_]+)'/", "/'refused:([a-z_]+)'/"] as $pattern) {
            $this->assertGreaterThan(0, preg_match_all($pattern, $code, $match), $pattern);
            $found = [...$found, ...$match[1]];
        }

        // "unknown" is what the card prints for a record that names no reason. No code gives example_new_reason.
        return array_values(array_diff(array_unique([...$found, 'unknown', 'example_new_reason']), ['billing_run_due', 'change_order_profile_drifted']));
    }

    public function test_the_card_shows_every_other_reason_alone(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $reasons = $this->reasonsWithoutAdvice();
        foreach (['apply_error', 'ambiguous_pairing', 'chain_fork', 'rerun_forbidden', 'profile_inactive'] as $known) {
            $this->assertContains($known, $reasons);
        }
        foreach ($reasons as $reason) {
            ContractActivity::where('action', BillingApplyOnSign::REFUSED)->delete();
            ContractActivity::create(['contract_id' => $this->contract->id, 'action' => BillingApplyOnSign::REFUSED,
                'changes' => ['document_id' => $change->id] + ($reason === 'unknown' ? [] : ['reason' => $reason]), 'created_at' => now()]);
            $html = $this->card()->getContent();
            // The whole cell, so advice in any other element of it is seen as well.
            $this->assertSame(1, preg_match_all('/<td>((?:(?!<\/td>).)*billing not applied(?:(?!<\/td>).)*)<\/td>/s', $html, $cells), $reason);
            $this->assertSame('signed signed, billing not applied: '.$reason, trim(preg_replace('/\s+/', ' ', strip_tags($cells[1][0]))));
            $this->assertStringNotContainsString('signing:apply-billing', $html, $reason);
        }
    }

    /** An error nobody planned for: the write of the line is stopped before it reaches the database. */
    public function test_an_unexpected_error_is_shown_as_apply_error_without_advice(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $before = $this->profileLines();
        $stop = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$stop): void {
            if ($stop && str_starts_with(str_replace(['"', '`'], '', $sql), 'update recurring_invoice_profile_lines')) {
                throw new RuntimeException('example stop');
            }
        });
        $this->assertSame('refused:apply_error', $this->billing()->afterFinal($change, null));
        $stop = false;
        $this->assertSame($before, $this->profileLines());
        $this->assertNull(BillingApplyOnSign::refusalHelpFor($change));
        $this->card()->assertSee('signed, billing not applied: apply_error')->assertDontSee('signing:apply-billing')->assertDontSee('example stop');
    }

    // ---- a restore compares rate bands as they are stored ----

    /** @return array<string, array{callable(string): string}> */
    public static function sameBandsWrittenDifferently(): array
    {
        return [
            'one more space' => [fn (string $bands): string => preg_replace('/,/', ' ,', $bands, 1)],
            'the keys in the other order' => [fn (string $bands): string => json_encode(array_map(fn (array $band): array => array_reverse($band, true), json_decode($bands, true)))],
        ];
    }

    #[DataProvider('sameBandsWrittenDifferently')]
    public function test_the_same_bands_written_differently_stop_a_restore(callable $rewrite): void
    {
        $agreement = $this->agreement();
        $bands = $this->profileLine(1)['pricing_tiers'];
        $rewritten = $rewrite($bands);
        $this->assertNotSame($bands, $rewritten);
        $this->assertEquals(json_decode($bands, true), json_decode($rewritten, true), 'The same bands');
        $this->editProfile(1, ['pricing_tiers' => $rewritten]);
        $this->assertSame($rewritten, $this->profileLine(1)['pricing_tiers'], 'Stored as written');
        $this->assertSame('refused:restore_line_changed', $this->billing()->restore($agreement, $this->admin));
        $this->editProfile(1, ['pricing_tiers' => $bands]);
        $this->assertSame('restored', $this->billing()->restore($agreement, $this->admin));
    }
}
