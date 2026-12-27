<?php

namespace Tests\Feature\Signing;

use App\Models\LicenseType;
use App\Models\Setting;
use App\Models\SignableDocument;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What the signing card says after a document's billing was undone. Synthetic data only. */
class BillingUndoneNoticeTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    private const SENTENCE = 'Billing for this document was undone on Dec 19, 2026. Each recurring profile line that this document had changed was put back to its values from before. No line was removed from the profile.';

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

    public static function kinds(): array
    {
        return ['agreement' => ['agreement'], 'change order' => ['change_order']];
    }

    /** A document of this kind whose billing was applied on Dec 15. */
    private function applied(string $kind): SignableDocument
    {
        $document = $this->agreement();
        if ($kind === 'change_order') {
            $document = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
            $this->assertSame('applied', $this->billing()->afterFinal($document, null));
        }
        $this->assertSame($kind, $document->kind);

        return $document;
    }

    /** Restores at this time and leaves the clock a day later, so that the date of today is not the date of the restore. */
    private function restoreAt(SignableDocument $document, string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        $this->assertSame('restored', $this->billing()->restore($document, $this->admin));
        Carbon::setTestNow(Carbon::parse($utc, 'UTC')->addDay());
    }

    private function rerun(SignableDocument $document): void
    {
        $code = $this->billing()->rerun($document, $this->admin)['plan']['code'];
        $this->assertSame('applied', $this->billing()->rerun($document, $this->admin, $code)['status']);
    }

    private function card(): string
    {
        return $this->actingAs($this->admin)->get(route('contracts.show', $this->contract))->assertOk()->getContent();
    }

    #[DataProvider('kinds')]
    public function test_the_card_says_so_only_while_the_restore_is_the_newest_record(string $kind): void
    {
        $document = $this->applied($kind);
        $this->assertNull(BillingApplyOnSign::undoneFor($document));
        $this->assertStringNotContainsString('was undone', $this->card());

        $this->restoreAt($document, '2026-12-19 18:00:00');
        $this->assertSame(self::SENTENCE, BillingApplyOnSign::undoneFor($document));
        $page = $this->card();
        $this->assertStringContainsString('<small class="d-block">'.self::SENTENCE.'</small>', $page);
        // One row says it. For the change order, the agreement's row is on the page too and does not.
        $this->assertSame(1, substr_count($page, 'was undone'));

        $this->rerun($document);
        $this->assertNull(BillingApplyOnSign::undoneFor($document));
        $this->assertStringNotContainsString('was undone', $this->card());

        $this->restoreAt($document, '2026-12-21 18:00:00');
        $this->assertStringContainsString('was undone on Dec 21, 2026.', $this->card());
    }

    public function test_the_date_is_shown_in_the_app_timezone(): void
    {
        $document = $this->applied('agreement');
        Setting::setValue('app_timezone', 'America/Los_Angeles');
        $this->restoreAt($document, '2027-01-06 03:00:00');
        $sentence = str_replace('Dec 19, 2026', 'Jan 5, 2027', self::SENTENCE);
        $this->assertSame($sentence, BillingApplyOnSign::undoneFor($document));
        $this->assertStringContainsString($sentence, $this->card());
    }

    #[DataProvider('kinds')]
    public function test_an_apply_and_a_restore_leave_the_licence_types_as_they_are(string $kind): void
    {
        $columns = ['license_type_id', 'usage_license_type_id', 'base_license_type_id'];
        $types = DB::table('recurring_invoice_profile_lines')->orderBy('id')->get($columns)->toArray();
        $line = $this->profile->lines()->findOrFail($this->rows[1]);
        $ids = array_map(fn (string $name): int => LicenseType::create(['name' => $name, 'vendor' => 'test', 'vendor_sku_id' => $name])->id, ['Example type A', 'Example type B']);
        $line->update(['license_type_id' => $ids[0]]);
        $line->writeLicenseTypeSetRows(['count' => $ids]);
        $types[1]->license_type_id = $ids[0];
        $stored = fn (): array => [
            DB::table('recurring_invoice_profile_lines')->orderBy('id')->get($columns)->toArray(),
            $line->fresh()->licenseTypeSet('count'),
        ];
        $this->assertEquals([$types, $ids], $stored());
        $document = $this->applied($kind);
        $this->assertEquals([$types, $ids], $stored());
        $this->restoreAt($document, '2026-12-19 18:00:00');
        $this->assertEquals([$types, $ids], $stored());
    }

    #[DataProvider('kinds')]
    public function test_the_page_the_client_opens_does_not_say_it(string $kind): void
    {
        $document = $this->applied($kind);
        $this->restoreAt($document, '2026-12-19 18:00:00');
        // A link that is live again, on a document that has the restore record.
        $token = Str::random(48);
        DB::table('signable_documents')->where('id', $document->id)->update([
            'status' => 'sent', 'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay(),
        ]);
        $this->assertSame(self::SENTENCE, BillingApplyOnSign::undoneFor($document->fresh()));
        $this->get(route('signing.public', $token))
            ->assertOk()->assertViewIs('signing.public')
            ->assertDontSee('undone')->assertDontSee('put back');
    }
}
