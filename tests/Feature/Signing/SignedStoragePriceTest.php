<?php

namespace Tests\Feature\Signing;

use App\Models\Asset;
use App\Models\ContractActivity;
use App\Models\InvoiceLine;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Services\BillingService;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\ProfileValues;
use App\Services\Signing\SigningService;
use App\Support\TieredPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A backup-storage line billed under a signed document bills the price in that
 * document, whatever happens to the product's volume card afterwards (#7694).
 * Line 0 is the storage line. Its own rate is 45.00, and a test that calls card()
 * before the agreement has it signed with that card instead.
 */
class SignedStoragePriceTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    private const CARD = [[100, '0.50'], [500, '0.40'], [null, '0.30']];

    private const CARD_AS_BANDS = [['up_to' => 100, 'unit_price' => 0.5], ['up_to' => 500, 'unit_price' => 0.4], ['up_to' => null, 'unit_price' => 0.3]];

    private Sku $sku;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContract();
        $this->sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $this->asset = Asset::factory()->create(['client_id' => $this->contract->client_id, 'is_active' => true]);
        $this->storageLine();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function storageLine(array $with = []): void
    {
        $values = $with + ['sku_id' => $this->sku->id, 'quantity_type' => 'per_backup_storage_gb'];
        $this->contract->lines()->where('sort_order', 0)->update($values);
        $this->editProfile(0, $values);
    }

    /** Replace the product's card, as saving the product does. */
    private function card(array $tiers): void
    {
        $this->sku->backupStorageTiers()->delete();
        foreach ($tiers as $order => [$upTo, $price]) {
            $this->sku->backupStorageTiers()->create(['up_to_gb' => $upTo, 'unit_price' => $price, 'sort_order' => $order]);
        }
    }

    /** What an invoice bills for the storage line at this many GB: [quantity, rate, amount, description]. */
    private function billed(int $gb): array
    {
        $this->asset->update(['backup_cloud_bytes' => $gb * 1024 ** 3]);
        $lines = array_values(array_filter(
            app(BillingService::class)->previewInvoice($this->profile->fresh())['lines'],
            fn (array $line) => str_starts_with($line['description'], 'Example care'),
        ));
        $this->assertCount(1, $lines, 'One rate for the whole quantity gives one line');

        return [(int) $lines[0]['quantity'], (float) $lines[0]['unit_price'], (float) $lines[0]['amount'], $lines[0]['description']];
    }

    private function bands(): mixed
    {
        return json_decode((string) $this->profileLine(0)['pricing_tiers'], true);
    }

    public static function laterCards(): array
    {
        return [
            'raised' => [[[100, '5.00'], [500, '4.00'], [null, '3.00']]],
            'lowered' => [[[100, '0.05'], [500, '0.04'], [null, '0.03']]],
            'other bounds' => [[[10, '0.50'], [null, '9.00']]],
            'removed' => [[]],
        ];
    }

    #[DataProvider('laterCards')]
    public function test_the_signed_card_is_billed_after_the_products_card_changes(array $later): void
    {
        $this->card(self::CARD);
        $this->agreement();
        $signed = [
            99 => [99, 0.5, 49.5, 'Example care'], 100 => [100, 0.5, 50.0, 'Example care'], 101 => [101, 0.4, 40.4, 'Example care'],
            500 => [500, 0.4, 200.0, 'Example care'], 501 => [501, 0.3, 150.3, 'Example care'],
        ];
        $this->assertSame($signed, array_combine(array_keys($signed), array_map($this->billed(...), array_keys($signed))));
        $this->card($later);
        $this->assertSame($signed, array_combine(array_keys($signed), array_map($this->billed(...), array_keys($signed))));
    }

    /** The document's card counts, not the one the product has at the moment of signing. */
    public function test_a_card_changed_between_generate_and_signing_is_not_used(): void
    {
        $this->card(self::CARD);
        $service = app(SigningService::class);
        $document = $service->generate($this->contract, $this->template, $this->recipient());
        $this->card([[null, '9.00']]);
        $token = Str::random(48);
        $this->markSent($document, ['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);
        $service->sign($token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Example');
        $this->assertSame($document->id, $this->applied($document)->changes['document_id'], 'Signing applied it');
        $this->assertSame(self::CARD_AS_BANDS, $this->bands());
        $this->assertSame([200, 0.4, 80.0, 'Example care'], $this->billed(200));
    }

    /** The real invoice, not only the preview. */
    public function test_the_generated_invoice_bills_the_signed_card(): void
    {
        $this->card(self::CARD);
        $this->agreement();
        $this->card([[null, '9.00']]);
        $this->asset->update(['backup_cloud_bytes' => 200 * 1024 ** 3]);
        Carbon::setTestNow(Carbon::parse('2027-01-01 18:00:00', 'UTC'));
        app(BillingService::class)->generateInvoice($this->profile->fresh());
        $line = InvoiceLine::where('description', 'Example care')->sole();
        $this->assertEquals([200, 0.4, 80], [$line->quantity, $line->unit_price, $line->amount]);
    }

    public function test_a_line_signed_with_no_card_keeps_its_flat_rate_when_the_product_gets_one(): void
    {
        $this->agreement();
        $this->assertSame([200, 45.0, 9000.0, 'Example care'], $this->billed(200));
        $this->card([[null, '90.00']]);
        $this->assertSame([200, 45.0, 9000.0, 'Example care'], $this->billed(200));
        $this->assertSame([['up_to' => null, 'unit_price' => 45]], $this->bands());
        $this->assertSame('volume', $this->profileLine(0)['pricing_mode']);
    }

    /** The stored rate is the first band's, as the profile form keeps it. */
    public function test_the_stored_rate_is_the_first_bands(): void
    {
        $this->card(self::CARD);
        $this->agreement();
        $this->assertEquals(0.5, $this->profileLine(0)['unit_price']);
        $this->assertSame(self::CARD_AS_BANDS, TieredPricing::normalize($this->bands()), 'A save of the profile form would store the same bands');
    }

    /** Lines whose own values already say the price are written as they were signed. */
    public function test_other_lines_get_no_bands(): void
    {
        $this->card(self::CARD);
        $line = ['description' => 'Example', 'quantity_type' => 'per_backup_storage_gb', 'fixed_quantity' => '1.00', 'unit_price' => '2.00', 'pricing_tiers' => null, 'pricing_mode' => 'graduated', 'is_taxable' => false, 'sku_id' => null];
        $price = fn (array $with): array => array_intersect_key(ProfileValues::of($with + $line), ['unit_price' => 1, 'pricing_tiers' => 1, 'pricing_mode' => 1]);
        $flat = ['unit_price' => '2.00', 'pricing_tiers' => null, 'pricing_mode' => 'graduated'];
        $own = [['up_to' => null, 'unit_price' => 3]];
        $card = [['up_to_gb' => null, 'unit_price' => '0.50']];
        $this->assertSame($flat, $price([]), 'A storage line with no product');
        foreach (['fixed', 'per_user', 'per_workstation'] as $basis) {
            $this->assertSame($flat, $price(['quantity_type' => $basis, 'sku_id' => $this->sku->id]), $basis);
        }
        $this->assertSame(['pricing_tiers' => $own] + $flat, array_replace(['pricing_tiers' => null], $price(['pricing_tiers' => $own, 'sku_id' => $this->sku->id, 'sku_volume_tiers' => $card])), 'Bands of its own');
    }

    public function test_a_signed_card_counts_though_the_line_names_no_product(): void
    {
        $values = ProfileValues::of([
            'description' => 'Example', 'quantity_type' => 'per_backup_storage_gb', 'unit_price' => '2.00', 'pricing_tiers' => null, 'is_taxable' => false,
            'sku_id' => null, 'sku_volume_tiers' => [['up_to_gb' => null, 'unit_price' => '0.50']],
        ]);
        $this->assertSame([0.5, [['up_to' => null, 'unit_price' => 0.5]], 'volume'], [$values['unit_price'], $values['pricing_tiers'], $values['pricing_mode']]);
    }

    /** Any card the product form can store bills the same from the line as from the product. */
    public function test_the_bands_price_every_quantity_as_the_card_did(): void
    {
        mt_srand(7694);
        $compared = 0;
        for ($run = 0; $run < 60; $run++) {
            $this->card(array_map(
                fn () => [mt_rand(0, 3) === 0 ? null : mt_rand(1, 12), number_format(mt_rand(0, 500) / 100, 2, '.', '')],
                range(1, mt_rand(1, 5)),
            ));
            $sku = $this->sku->fresh();
            $line = [
                'description' => 'Example', 'quantity_type' => 'per_backup_storage_gb', 'unit_price' => '2.00', 'pricing_tiers' => null, 'is_taxable' => false,
                'sku_id' => $sku->id, 'sku_volume_tiers' => SigningService::volumeCard(null, \App\Enums\QuantityType::PerBackupStorageGb, $sku),
            ];
            $bands = ProfileValues::of(json_decode(json_encode($line), true))['pricing_tiers'];
            for ($gb = 0; $gb <= 14; $gb++) {
                $this->assertSame($sku->priceForStorageGb($gb), TieredPricing::volume($bands, $gb)[0]['unit_price'], json_encode([$gb, $line['sku_volume_tiers']]));
                $compared++;
            }
        }
        $this->assertSame(900, $compared);
    }

    public static function unusableCards(): array
    {
        return [
            'a limit of zero' => [[['up_to_gb' => 0, 'unit_price' => '0.50'], ['up_to_gb' => null, 'unit_price' => '0.40']]],
            'a tier without a rate' => [[['up_to_gb' => 5, 'unit_price' => null], ['up_to_gb' => null, 'unit_price' => '0.40']]],
            'no usable tier' => [[['up_to_gb' => null, 'unit_price' => 'x']]],
            'a tier that is no list' => [['x', ['up_to_gb' => null, 'unit_price' => '0.40']]],
            'not a list' => ['x'],
        ];
    }

    /** Dropping a tier would bill a price nobody signed. */
    #[DataProvider('unusableCards')]
    public function test_a_signed_card_that_cannot_be_kept_whole_refuses_and_changes_no_billing_line(mixed $card): void
    {
        $this->card(self::CARD);
        $document = $this->agreementNotApplied();
        $lines = $document->rendered_lines;
        $lines[0]['sku_volume_tiers'] = $card;
        $this->freeze($document, $lines);
        $before = $this->profileLines();
        $this->assertSame('refused:frozen_volume_card_unusable', $this->billing()->afterFinal($document->fresh(), null));
        $this->assertSame($before, $this->profileLines());
        $this->assertSame('refused:frozen_volume_card_unusable', $this->billing()->rerun($document->fresh(), $this->admin)['status']);
    }

    /** The same for a change order of another field, whose parent froze the same card. */
    public function test_a_change_order_on_a_card_that_cannot_be_kept_whole_refuses_and_changes_no_billing_line(): void
    {
        $this->card(self::CARD);
        $agreement = $this->agreement();
        $change = $this->finalChangeOrder([0 => ['is_taxable' => true]]);
        foreach ([$agreement, $change] as $document) {
            $lines = $document->rendered_lines;
            $lines[0]['sku_volume_tiers'] = [['up_to_gb' => 0, 'unit_price' => '0.50'], ['up_to_gb' => null, 'unit_price' => '0.40']];
            $this->freeze($document, $lines);
        }
        $before = $this->profileLines();
        $this->assertSame('refused:frozen_volume_card_unusable', $this->billing()->afterFinal($change->fresh(), null));
        $this->assertSame($before, $this->profileLines());
        $this->assertSame('refused:frozen_volume_card_unusable', $this->billing()->rerun($change->fresh(), $this->admin)['status']);
    }

    /** A new flat rate must also reach the band that holds it, or billing would keep the old one. */
    public function test_a_change_order_moves_the_flat_rate_and_its_band(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        $this->assertSame([10, 48.0, 480.0, 'Example care'], $this->billed(10));
        $this->assertEquals(48, $this->profileLine(0)['unit_price']);
        $this->assertSame([], $this->applied($change)->changes['left_alone']);
    }

    public function test_a_change_order_that_removes_bands_leaves_the_signed_flat_rate(): void
    {
        $own = [['up_to' => 5, 'unit_price' => 50], ['up_to' => null, 'unit_price' => 40]];
        $this->storageLine(['pricing_tiers' => json_encode($own)]);
        $this->agreement();
        $this->assertSame($own, $this->bands());
        $this->assertSame('graduated', $this->profileLine(0)['pricing_mode']);
        $change = $this->finalChangeOrder([0 => ['pricing_tiers' => null]]);
        $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        $this->card([[null, '90.00']]);
        $this->assertSame([10, 45.0, 450.0, 'Example care'], $this->billed(10));
    }

    /** Changing something else on the line leaves its price alone, also where staff edited the bands. */
    public function test_a_change_order_of_the_tax_setting_leaves_the_bands(): void
    {
        $this->card(self::CARD);
        $this->agreement();
        $edited = json_encode([['up_to' => null, 'unit_price' => 7]]);
        $this->editProfile(0, ['pricing_tiers' => $edited]);
        $change = $this->finalChangeOrder([0 => ['is_taxable' => true]]);
        $this->assertSame('applied', $this->billing()->afterFinal($change, null));
        $this->assertSame($edited, $this->profileLine(0)['pricing_tiers']);
        $this->assertEquals(1, $this->profileLine(0)['is_taxable']);
        $this->assertSame(['pricing_tiers'], array_column($this->applied($change)->changes['left_alone'], 'field'));
    }

    /** The band holds the signed rate, so a line whose band staff removed no longer matches what was signed. */
    public function test_a_band_removed_by_hand_refuses_a_new_rate(): void
    {
        $this->agreement();
        $this->editProfile(0, ['pricing_tiers' => null, 'pricing_mode' => 'graduated']);
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->assertSame('refused:change_order_profile_drifted', $this->billing()->afterFinal($change, null));
    }

    public function test_restore_puts_the_line_back_on_the_products_card(): void
    {
        $this->card(self::CARD);
        $document = $this->agreement();
        $this->card([[null, '9.00']]);
        $this->assertSame('restored', $this->billing()->restore($document, $this->admin));
        $this->assertNull($this->profileLine(0)['pricing_tiers']);
        $this->assertSame('graduated', $this->profileLine(0)['pricing_mode']);
        $this->assertSame([10, 9.0, 90.0, 'Example care'], $this->billed(10));
    }

    /** The re-run of an agreement brings back the signed card, also after the product's card moved. */
    public function test_a_rerun_of_the_agreement_brings_the_signed_card(): void
    {
        $this->card(self::CARD);
        $document = $this->agreementNotApplied();
        $this->card([[null, '9.00']]);
        $plan = $this->billing()->rerun($document, $this->admin)['plan'];
        $this->assertSame(['unit_price', 'pricing_tiers', 'pricing_mode'], array_column(array_filter($plan['changes'], fn (array $change) => $change['line_id'] === $this->rows[0]), 'field'));
        $this->assertSame('applied', $this->billing()->rerun($document, $this->admin, $plan['code'])['status']);
        $this->assertSame(self::CARD_AS_BANDS, $this->bands());
    }

    public static function driftCases(): array
    {
        $own = json_encode([['up_to' => 5, 'unit_price' => 50], ['up_to' => null, 'unit_price' => 40]]);

        return [
            'a card with another first rate' => [self::CARD, [], ': unit_price, pricing_tiers, pricing_mode'],
            'a card whose first rate is the line\'s' => [[[100, '45.00'], [null, '40.00']], [], ': pricing_tiers, pricing_mode'],
            'flat with a product' => [[], [], ': pricing_tiers, pricing_mode'],
            'bands of its own' => [self::CARD, ['pricing_tiers' => $own], null],
            'no product' => [[], ['sku_id' => null], null],
        ];
    }

    /** What docs/INSTALL.md says contract-lines:drift prints for an applied storage line. */
    #[DataProvider('driftCases')]
    public function test_the_drift_report_lists_an_applied_storage_line_as_install_says(array $card, array $with, ?string $columns): void
    {
        $this->assertStringContainsString(
            'A backup-storage line that names a product and has no rate bands on its contract line is listed as changed once its signed billing has been applied (`pricing_tiers` and `pricing_mode`, and `unit_price` where the signed card\'s first rate differs from the line\'s)',
            file_get_contents(base_path('docs/INSTALL.md')),
        );
        $this->card($card);
        $this->storageLine($with);
        $this->assertStringContainsString('drift=0 ', $this->drift(), 'Nothing is listed before the apply');
        $this->agreement();
        $printed = $this->drift();
        $this->assertSame(1, ContractActivity::where('action', BillingApplyOnSign::APPLIED)->count(), 'Signing applied it');
        $this->assertStringContainsString($columns === null ? 'drift=0 ' : 'drift=1 ', $printed);
        preg_match_all('/\| changed(.*?) *\|/', $printed, $listed);
        $this->assertSame($columns === null ? [] : [$columns], $listed[1]);
    }

    private function drift(): string
    {
        Artisan::call('contract-lines:drift');

        return Artisan::output();
    }

    private function applied(SignableDocument $document): ContractActivity
    {
        return ContractActivity::where('action', BillingApplyOnSign::APPLIED)->orderByDesc('id')->get()
            ->first(fn (ContractActivity $row) => $row->changes['document_id'] === $document->id);
    }
}
