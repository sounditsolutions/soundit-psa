<?php

namespace Tests\Feature\Signing;

use App\Models\ContractActivity;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * An agreement's apply and restore give the results they gave before change
 * orders could be applied. To run it on the code before that, copy it there with
 * the BuildsChangeOrders trait it uses; the pinned rows were read on that code.
 */
class AgreementApplyUnchangedTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One row as text, every column the apply may write and the ones it must leave. */
    private function text(array $row): string
    {
        return implode(' | ', [
            $row['description'], $row['quantity_type'], var_export($row['fixed_quantity'], true), var_export($row['unit_price'], true),
            var_export($row['pricing_tiers'], true), $row['pricing_mode'], (int) $row['is_taxable'], var_export($row['unit_cost_override'], true),
            $row['sort_order'], $row['updated_at'],
        ]);
    }

    public function test_apply_and_restore_of_an_agreement_give_the_pinned_rows(): void
    {
        $this->buildContract();
        // Every line starts away from what is signed: a fixed line, a line with bands, and a fixed line paired by content.
        $this->editProfile(0, ['description' => 'Example old care', 'fixed_quantity' => '9.00', 'unit_price' => '1.50', 'is_taxable' => 1, 'pricing_mode' => 'volume', 'unit_cost_override' => '3.21']);
        $this->editProfile(1, ['fixed_quantity' => '7.00', 'unit_price' => '2.50', 'pricing_tiers' => '[{"up_to": null, "unit_price": "3.00"}]', 'is_taxable' => 1]);
        $this->editProfile(2, ['unit_price' => '4.50', 'pricing_tiers' => '[]', 'fixed_quantity' => '6.00', 'is_taxable' => 0]);
        $this->contract->lines()->where('sort_order', 1)->update(['pricing_mode' => 'volume', 'fixed_quantity' => '3.00']);
        $this->contract->lines()->where('sort_order', 2)->update(['fixed_quantity' => '2.50']);
        $before = $this->profileLines();

        Carbon::setTestNow(Carbon::parse('2026-12-15 19:00:00', 'UTC'));
        $document = $this->agreement();

        $applied = [
            'Example care | fixed | 2 | 45 | NULL | graduated | 0 | 3.21 | 0 | 2026-12-15 19:00:00',
            'Example endpoints | per_workstation | 7 | 12 | \'[{"up_to":10,"unit_price":12},{"up_to":null,"unit_price":9}]\' | volume | 0 | NULL | 1 | 2026-12-15 19:00:00',
            'Example support | fixed | 2.5 | 80 | NULL | graduated | 1 | NULL | 2 | 2026-12-15 19:00:00',
        ];
        $this->assertSame($applied, array_map($this->text(...), $this->profileLines()));
        $record = ContractActivity::where('action', BillingApplyOnSign::APPLIED)->sole();
        $this->assertSame(['document_id', 'document_version', 'client_id', 'profile_id', 'before', 'after'], array_keys($record->changes));
        $this->assertNull($record->user_id);
        $this->assertEquals($before, $record->changes['before']);
        $this->assertSame($applied, array_map($this->text(...), $record->changes['after']));

        Carbon::setTestNow(Carbon::parse('2026-12-15 20:00:00', 'UTC'));
        $this->assertSame('restored', app(BillingApplyOnSign::class)->restore($document, $this->admin));
        $restored = array_map(fn (array $row) => ['updated_at' => '2026-12-15 20:00:00'] + $row, $before);
        $this->assertEquals($restored, $this->profileLines(), 'Every column is back, and only updated_at is new');
        $this->assertSame($this->admin->id, ContractActivity::where('action', BillingApplyOnSign::RESTORED)->sole()->user_id);
    }
}
