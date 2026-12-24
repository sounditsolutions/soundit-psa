<?php

namespace Tests\Feature\Signing;

use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** The signing card's notice for a final document whose billing has no recorded result. Synthetic data only. */
class MissingBillingResultTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    private const NOTICE = 'Signed. No billing result was recorded. Check the recurring profile against this document. An administrator can re-run billing for this document (signing:apply-billing).';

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

    /** How many times the notice is on the contract page. */
    private function notices(): int
    {
        $page = $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk()->getContent();

        return substr_count($page, '<small class="d-block text-danger">'.self::NOTICE.'</small>');
    }

    private function records(): int
    {
        return ContractActivity::whereIn('action', BillingApplyOnSign::STREAM_ACTIONS)->count();
    }

    public function test_a_final_document_with_no_record_shows_the_notice_and_drawing_it_writes_nothing(): void
    {
        $document = $this->agreementNotApplied();
        $this->assertSame(0, $this->records());
        $before = [ContractActivity::count(), $this->profileLines()];
        $this->assertTrue(BillingApplyOnSign::resultMissing($document));
        $this->assertSame(1, $this->notices());
        $this->assertSame($before, [ContractActivity::count(), $this->profileLines()]);
    }

    /** The case no record or log can cover: the process ends after the signature commits. */
    public function test_a_process_that_stops_before_the_apply_leaves_the_notice(): void
    {
        $this->app->instance(BillingApplyOnSign::class, new class extends BillingApplyOnSign
        {
            public function afterFinal(SignableDocument $document, ?int $actorUserId): string
            {
                return 'stopped';
            }
        });
        $this->assertTrue($this->agreement()->isFinal());
        $this->assertSame(1, $this->notices());
    }

    public function test_a_refusal_that_can_be_neither_recorded_nor_logged_leaves_the_notice(): void
    {
        ContractActivity::creating(function (ContractActivity $row): void {
            if (in_array($row->action, [BillingApplyOnSign::APPLIED, BillingApplyOnSign::REFUSED], true)) {
                throw new RuntimeException('synthetic_record_failure');
            }
        });
        Log::shouldReceive('warning')->atLeast()->once()->andThrow(new RuntimeException('synthetic_logger_failure'));
        $before = $this->profileLines();
        $this->assertTrue($this->agreement()->isFinal(), 'The signature stands');
        $this->assertSame($before, $this->profileLines());
        $this->assertSame(0, $this->records());
        Log::swap(new \Psr\Log\NullLogger);
        $this->assertSame(1, $this->notices());
    }

    public function test_an_applied_document_shows_no_notice_and_neither_does_a_restored_one(): void
    {
        $document = $this->agreement();
        $this->assertSame(1, $this->records());
        $this->assertSame(0, $this->notices());
        $this->assertSame('restored', $this->billing()->restore($document, $this->admin));
        $this->assertSame(0, $this->notices());
    }

    public function test_a_refused_document_shows_its_refusal_and_not_the_notice(): void
    {
        $this->profile->update(['is_active' => false]);
        $document = $this->agreement();
        $this->assertSame('profile_inactive', BillingApplyOnSign::refusalFor($document));
        $this->assertFalse(BillingApplyOnSign::resultMissing($document));
        $this->assertSame(0, $this->notices());
        $this->get(route('contracts.show', $this->contract))->assertSee('signed, billing not applied: profile_inactive');
    }

    public function test_a_template_that_does_not_apply_billing_shows_no_notice(): void
    {
        $this->agreementNotApplied();
        $this->template->update(['apply_billing_on_sign' => false]);
        $this->assertSame(0, $this->notices());
    }

    /** The whole card is hidden while signing is off, so the rule is asked too. */
    public function test_signing_off_shows_no_notice(): void
    {
        $document = $this->agreementNotApplied();
        config(['signing.enabled' => false]);
        $this->assertFalse(BillingApplyOnSign::resultMissing($document));
        $this->assertSame(0, $this->notices());
    }

    public static function notFinal(): array
    {
        return ['draft' => ['draft', 0], 'sent' => ['sent', 0], 'viewed' => ['viewed', 0], 'void' => ['void', 0], 'waiting for our signature' => ['signed', 1]];
    }

    #[DataProvider('notFinal')]
    public function test_a_document_that_is_not_final_shows_no_notice(string $status, int $countersign): void
    {
        $document = $this->agreementNotApplied();
        DB::table('signable_documents')->where('id', $document->id)->update(['status' => $status, 'requires_countersign' => $countersign]);
        $this->assertFalse($document->fresh()->isFinal());
        $this->assertSame(0, $this->notices());
    }

    public function test_an_accepted_proposal_shows_no_notice(): void
    {
        $document = $this->agreementNotApplied();
        DB::table('signable_documents')->where('id', $document->id)->update(['kind' => 'proposal', 'status' => 'accepted']);
        $this->assertTrue($document->fresh()->isFinal());
        $this->assertSame(0, $this->notices());
    }

    /** The agreement's own record does not hide a change order that has none. */
    public function test_a_change_order_with_no_record_shows_the_notice_beside_an_applied_agreement(): void
    {
        $agreement = $this->agreement();
        $this->assertSame(0, $this->notices());
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertFalse(BillingApplyOnSign::resultMissing($agreement));
        $this->assertTrue(BillingApplyOnSign::resultMissing($change));
        $this->assertSame(1, $this->notices());
        $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        $this->assertSame(0, $this->notices());
    }

    /** The way out the notice names works for the document it is shown on. */
    public function test_the_command_the_notice_names_applies_the_document_and_clears_it(): void
    {
        $document = $this->agreementNotApplied();
        $this->editProfile(0, ['unit_price' => '44.00']);
        $this->assertSame(1, $this->notices());
        $code = $this->billing()->rerun($document, $this->admin)['plan']['code'];
        $this->artisan('signing:apply-billing', ['document' => $document->id, '--user' => $this->admin->id, '--apply-as-printed' => $code])->assertSuccessful();
        $this->assertSame(45.0, (float) $this->profileLine(0)['unit_price']);
        $this->assertSame(0, $this->notices());
    }
}
