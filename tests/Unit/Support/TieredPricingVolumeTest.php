<?php

namespace Tests\Unit\Support;

use App\Enums\PricingMode;
use App\Models\RecurringInvoiceProfileLine;
use App\Support\TieredPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T-A1 (peem3qD2 design note D): TieredPricing::volume() against the worked
 * "Users Gold" table (note A5). Contract table "1: $144, 2+: $96, 5+: $80,
 * 10+: $64" stored as cumulative bounds. Every figure is exact money.
 */
class TieredPricingVolumeTest extends TestCase
{
    private const USERS_GOLD = [
        ['up_to' => 1, 'unit_price' => 144.00],
        ['up_to' => 4, 'unit_price' => 96.00],
        ['up_to' => 9, 'unit_price' => 80.00],
        ['up_to' => null, 'unit_price' => 64.00],
    ];

    /** @return array<string, array{int, float, float, float}> qty, volume rate, volume total, graduated total */
    public static function usersGold(): array
    {
        return [
            'q=0' => [0, 144.00, 0.00, 0.00],
            'q=1' => [1, 144.00, 144.00, 144.00],
            'q=4' => [4, 96.00, 384.00, 432.00],
            'q=5' => [5, 80.00, 400.00, 512.00],
            'q=9' => [9, 80.00, 720.00, 832.00],
            'q=10' => [10, 64.00, 640.00, 896.00],
            'q=11' => [11, 64.00, 704.00, 960.00],
        ];
    }

    private static function sum(array $segments): float
    {
        return round(array_sum(array_map(fn ($s) => $s['quantity'] * $s['unit_price'], $segments)), 2);
    }

    #[DataProvider('usersGold')]
    public function test_users_gold_volume_and_graduated_totals_match_the_note(int $qty, float $rate, float $volumeTotal, float $graduatedTotal): void
    {
        $segments = TieredPricing::volume(self::USERS_GOLD, $qty);

        $this->assertCount(1, $segments, 'volume yields exactly one segment');
        $this->assertSame($qty, $segments[0]['quantity']);
        $this->assertSame($rate, $segments[0]['unit_price']);
        $this->assertSame($volumeTotal, self::sum($segments));

        // The same list under graduated is today's money, unchanged.
        $this->assertSame($graduatedTotal, TieredPricing::total(self::USERS_GOLD, $qty));
    }

    public function test_the_cliff_nine_users_cost_more_than_ten(): void
    {
        $this->assertSame(720.00, self::sum(TieredPricing::volume(self::USERS_GOLD, 9)));
        $this->assertSame(640.00, self::sum(TieredPricing::volume(self::USERS_GOLD, 10)));
    }

    public function test_zero_quantity_mirrors_breakdowns_record_of_coverage_segment(): void
    {
        $expected = [['quantity' => 0, 'unit_price' => 144.0, 'from' => 0, 'to' => 0]];

        $this->assertSame($expected, TieredPricing::volume(self::USERS_GOLD, 0));
        $this->assertSame($expected, TieredPricing::volume(self::USERS_GOLD, -3));
        $this->assertSame(TieredPricing::breakdown(self::USERS_GOLD, 0), TieredPricing::volume(self::USERS_GOLD, 0));
    }

    /** Every bound and bound+1: the tier changes exactly after up_to. */
    public function test_each_bound_and_the_unit_after_it(): void
    {
        $cases = [
            1 => [144.00, 1, 1], 2 => [96.00, 2, 4],
            4 => [96.00, 2, 4], 5 => [80.00, 5, 9],
            9 => [80.00, 5, 9], 10 => [64.00, 10, null],
        ];

        foreach ($cases as $qty => [$rate, $from, $to]) {
            $this->assertSame(
                [['quantity' => $qty, 'unit_price' => $rate, 'from' => $from, 'to' => $to]],
                TieredPricing::volume(self::USERS_GOLD, $qty),
                "q={$qty}",
            );
        }
    }

    public function test_a_one_tier_list_bills_everything_at_its_rate(): void
    {
        $this->assertSame(
            [['quantity' => 37, 'unit_price' => 12.5, 'from' => 1, 'to' => null]],
            TieredPricing::volume([['up_to' => 5, 'unit_price' => 12.5]], 37),
        );
    }

    public function test_unsorted_input_is_priced_as_sorted(): void
    {
        $shuffled = [self::USERS_GOLD[3], self::USERS_GOLD[1], self::USERS_GOLD[0], self::USERS_GOLD[2]];

        foreach ([1, 4, 5, 9, 10, 11] as $qty) {
            $this->assertSame(TieredPricing::volume(self::USERS_GOLD, $qty), TieredPricing::volume($shuffled, $qty), "q={$qty}");
        }
    }

    public function test_duplicate_bounds_after_normalize_pick_the_first_listed(): void
    {
        // normalize() keeps both tiers with up_to 4 (stable sort, PHP 8), the
        // first listed first, so volume bills q<=4 at the first one's rate.
        $tiers = [
            ['up_to' => 4, 'unit_price' => 96.00],
            ['up_to' => 4, 'unit_price' => 90.00],
            ['up_to' => null, 'unit_price' => 64.00],
        ];

        $this->assertSame(384.00, self::sum(TieredPricing::volume($tiers, 4)));
        $this->assertSame(320.00, self::sum(TieredPricing::volume($tiers, 5)));
    }

    public function test_no_valid_tiers_yields_nothing(): void
    {
        $this->assertSame([], TieredPricing::volume([], 4));
        $this->assertSame([], TieredPricing::volume([['up_to' => 3]], 4));
    }

    public function test_the_line_accessor_reads_null_and_unknown_as_graduated(): void
    {
        $line = new RecurringInvoiceProfileLine;
        $this->assertSame(PricingMode::Graduated, $line->pricingMode());

        $line->setRawAttributes(['pricing_mode' => 'something-else']);
        $this->assertSame(PricingMode::Graduated, $line->pricingMode());

        $line->setRawAttributes(['pricing_mode' => 'volume']);
        $this->assertSame(PricingMode::Volume, $line->pricingMode());
    }
}
