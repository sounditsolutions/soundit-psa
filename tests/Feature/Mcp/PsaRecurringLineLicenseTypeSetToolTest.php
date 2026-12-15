<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\LicenseTypeSetFixtures;
use Tests\TestCase;

/**
 * set_recurring_profile_line_pricing, licence-type sets (card peem3qD2, PR3,
 * note G3): license_type_ids, usage_license_type_ids, base_license_type_ids.
 * Written in the same transaction and row lock as the pricing, shown in
 * before/after/changed and in the audit diff; omitting an array leaves that
 * set alone; a bad id or a repeat is refused with nothing written; the fence,
 * stale stamp and kill switch hold for set-only calls.
 */
class PsaRecurringLineLicenseTypeSetToolTest extends TestCase
{
    use LicenseTypeSetFixtures;
    use RefreshDatabase;

    private const TOOL = 'set_recurring_profile_line_pricing';

    private const PIVOT = 'recurring_invoice_profile_line_license_types';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function token(): string
    {
        return McpConfig::rotateStaffToken(allowedTools: [self::TOOL, 'get_recurring_profile'], label: 'billing-writer');
    }

    private function callTool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }

    private function decoded(TestResponse $response): array
    {
        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }

    /** @return array{0: Client, 1: RecurringInvoiceProfileLine, 2: array<string, int>} */
    private function fixture(string $quantityType = 'per_license_type'): array
    {
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $c = $this->setType('Seat C');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $this->seats($client, $c, 2);
        $profile = $this->setProfile($this->setContract($client));
        $attrs = $quantityType === 'overage'
            ? ['quantity_type' => 'overage', 'included_per_base_unit' => 1, 'overage_divisor' => 1]
            : ['quantity_type' => $quantityType];
        $sets = $quantityType === 'overage' ? ['usage' => [$a->id], 'base' => [$c->id]] : ['count' => [$a->id]];
        $line = $this->setLine($profile, $attrs + ['unit_price' => 10.00], $sets);
        Carbon::setTestNow('2026-12-20 12:05:00');

        return [$client, $line->fresh(), ['a' => $a->id, 'b' => $b->id, 'c' => $c->id]];
    }

    private function args(Client $client, RecurringInvoiceProfileLine $line, array $extra): array
    {
        return array_merge([
            'client_id' => $client->id, 'profile_id' => $line->profile_id, 'line_id' => $line->id,
            'expected_updated_at' => $line->updated_at->toIso8601String(), 'reason' => 'T-1 bundle switch',
        ], $extra);
    }

    /** The line's row and set rows, raw. */
    private function stored(RecurringInvoiceProfileLine $line): array
    {
        return [
            (array) DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->first(),
            DB::table(self::PIVOT)->where('profile_line_id', $line->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function assertRefusedUntouched(TestResponse $response, array $before, RecurringInvoiceProfileLine $line, string $needle): void
    {
        $this->assertTrue((bool) $response->json('result.isError'), 'refused');
        $this->assertStringContainsString($needle, (string) $response->json('result.content.0.text'));
        $this->assertSame($before, $this->stored($line), 'nothing written');
        $this->assertSame(0, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count(), 'no audit row');
    }

    public function test_a_set_only_call_writes_the_set_the_legacy_column_and_the_audit_and_moves_the_bill(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $token = $this->token();

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['b'], $ids['a']]])));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '10.00', 'license_type_ids' => [$ids['a']]], $result['before']);
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '10.00', 'license_type_ids' => [$ids['b'], $ids['a']]], $result['after']);
        $this->assertSame(['license_type_ids'], $result['changed']);
        $this->assertSame('80.00', $result['preview_line_total_before']);
        $this->assertSame('130.00', $result['preview_line_total_after']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $result['message']);

        $fresh = $line->fresh();
        $this->assertSame([$ids['b'], $ids['a']], $fresh->licenseTypeSet('count'));
        $this->assertSame($ids['b'], $fresh->license_type_id, 'legacy column = first member');
        $this->assertTrue($fresh->updated_at->greaterThan($line->updated_at), 'the stamp moved');

        $audit = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->sole();
        $this->assertSame($client->id, (int) $audit->client_id);
        $this->assertStringContainsString('license_type_ids: ['.$ids['a'].'] -> ['.$ids['b'].','.$ids['a'].']', $audit->summary);
        $this->assertStringContainsString('Reason: T-1 bundle switch', $audit->summary);

        // Read-back: get_recurring_profile shows the set beside the scalar.
        $read = $this->decoded($this->callTool($token, 'get_recurring_profile', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $this->assertSame([$ids['b'], $ids['a']], $read['lines'][0]['license_type_ids']);
        $this->assertSame($ids['b'], $read['lines'][0]['license_type_id']);
        $this->assertSame([], $read['lines'][0]['usage_license_type_ids']);
        $this->assertSame([], $read['lines'][0]['base_license_type_ids']);
    }

    public function test_omitting_an_array_leaves_that_set_unchanged_and_pricing_calls_answer_as_before(): void
    {
        [$client, $line, $ids] = $this->fixture('overage');
        $token = $this->token();

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['base_license_type_ids' => [$ids['c'], $ids['b']]])));
        $this->assertSame(['base_license_type_ids'], $result['changed']);
        $this->assertArrayNotHasKey('usage_license_type_ids', $result['after'], 'a set the call does not name is not reported');
        $fresh = $line->fresh();
        $this->assertSame([$ids['a']], $fresh->licenseTypeSet('usage'), 'usage set untouched');
        $this->assertSame([$ids['c'], $ids['b']], $fresh->licenseTypeSet('base'));
        $this->assertSame($ids['a'], $fresh->usage_license_type_id);

        Carbon::setTestNow('2026-12-20 12:10:00');
        $pricing = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $fresh, ['unit_price' => 12])));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '12.00'], $pricing['after'], 'a pricing-only call answers in the pre-set shape');
        $this->assertSame([$ids['a']], $line->fresh()->licenseTypeSet('usage'));
        $this->assertSame([$ids['c'], $ids['b']], $line->fresh()->licenseTypeSet('base'));
    }

    public function test_pricing_and_sets_in_one_call_write_together(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['unit_price' => 11, 'license_type_ids' => [$ids['a'], $ids['c']]])));

        $this->assertSame(['unit_price', 'license_type_ids'], $result['changed']);
        $this->assertSame('110.00', $result['preview_line_total_after']);
        $this->assertSame(1, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    public function test_bad_sets_are_refused_with_nothing_written(): void
    {
        [$client, $line, $ids] = $this->fixture('overage');
        $token = $this->token();
        $before = $this->stored($line);

        foreach ([
            'unknown id' => [['license_type_ids' => [$ids['a'], 999999]], 'No licence type with id 999999'],
            'repeat' => [['usage_license_type_ids' => [$ids['a'], $ids['b'], $ids['a']]], 'repeats licence type '.$ids['a']],
            'not a list' => [['base_license_type_ids' => ['x' => $ids['a']]], 'base_license_type_ids must be a list'],
            'string id' => [['license_type_ids' => [(string) $ids['a']]], 'license_type_ids[0] must be a licence type id'],
            'zero' => [['license_type_ids' => [0]], 'license_type_ids[0] must be a licence type id'],
            'too many' => [['license_type_ids' => range(1, RecurringInvoiceProfileLine::MAX_LICENSE_TYPE_SET + 1)], 'at most'],
            'empty usage on overage' => [['usage_license_type_ids' => []], 'usage_license_type_ids [] is refused on an Overage line'],
            'bad id beside a good price' => [['unit_price' => 99, 'base_license_type_ids' => [999998]], 'No licence type with id 999998'],
        ] as $label => [$extra, $needle]) {
            $this->assertRefusedUntouched($this->callTool($token, self::TOOL, $this->args($client, $line, $extra)), $before, $line, $needle);
        }
    }

    public function test_the_fence_the_stale_stamp_and_the_kill_switch_hold_for_a_set_only_call(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $token = $this->token();
        $before = $this->stored($line);
        $other = $this->setClient();

        $this->assertRefusedUntouched($this->callTool($token, self::TOOL, $this->args($other, $line, ['license_type_ids' => [$ids['b']]])), $before, $line, 'Recurring profile line not found');
        $this->assertRefusedUntouched($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['b']], 'expected_updated_at' => '2026-01-01T00:00:00Z'])), $before, $line, 'changed since you read it');

        Setting::setValue('technician_kill_switch', '1');
        $this->assertRefusedUntouched($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['b']]])), $before, $line, 'kill-switch engaged');
        Setting::setValue('technician_kill_switch', '0');
    }

    public function test_the_same_set_writes_nothing_and_a_set_the_type_does_not_count_says_so(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $token = $this->token();

        $same = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['a']]])));
        $this->assertSame([], $same['changed']);
        $this->assertSame('The line already had this pricing. Nothing was written.', $same['message']);
        $this->assertSame(0, TechnicianActionLog::query()->count());

        $uncounted = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['usage_license_type_ids' => [$ids['b']]])));
        $this->assertSame(['usage_license_type_ids'], $uncounted['changed']);
        $this->assertSame('The stored usage_license_type_ids changed. This line is Per License Type, which does not count that set, so what it bills does not change.', $uncounted['message']);
        $this->assertSame($uncounted['preview_line_total_before'], $uncounted['preview_line_total_after']);
    }

    public function test_an_empty_count_set_clears_the_legacy_column_and_bills_zero(): void
    {
        [$client, $line] = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['license_type_ids' => []])));

        $this->assertSame([], $result['after']['license_type_ids']);
        $this->assertSame('0.00', $result['preview_line_total_after']);
        $this->assertNull($line->fresh()->license_type_id);
        $this->assertSame(0, DB::table(self::PIVOT)->where('profile_line_id', $line->id)->count());
        $this->assertSame([], $line->fresh()->licenseTypeSet('count'));
    }

    public function test_a_mixed_call_still_names_the_uncounted_set_as_not_changing_the_bill(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['unit_price' => 12, 'base_license_type_ids' => [$ids['b']]])));

        $this->assertSame(['unit_price', 'base_license_type_ids'], $result['changed']);
        $this->assertSame('Line pricing updated. The change to unit_price applies from the next invoice run. The stored base_license_type_ids also changed. This line is Per License Type, which does not count that set, so that part does not change what it bills.', $result['message']);
        $this->assertSame('96.00', $result['preview_line_total_after'], 'the price moved the bill; the base set did not');
    }

    public function test_a_counted_and_an_uncounted_set_in_one_call_name_the_uncounted_one(): void
    {
        [$client, $line, $ids] = $this->fixture();
        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['a'], $ids['b']], 'usage_license_type_ids' => [$ids['c']]])));

        $this->assertSame(['license_type_ids', 'usage_license_type_ids'], $result['changed']);
        $this->assertSame('Line pricing updated. The change to license_type_ids applies from the next invoice run. The stored usage_license_type_ids also changed. This line is Per License Type, which does not count that set, so that part does not change what it bills.', $result['message']);
    }

    public function test_overage_counts_usage_and_base_but_not_the_count_set(): void
    {
        [$client, $line, $ids] = $this->fixture('overage');
        $token = $this->token();

        $usage = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['usage_license_type_ids' => [$ids['a'], $ids['b']]])));
        $this->assertSame(['usage_license_type_ids'], $usage['changed']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $usage['message'], 'usage is counted on an Overage line');
        $this->assertNotSame($usage['preview_line_total_before'], $usage['preview_line_total_after']);

        Carbon::setTestNow('2026-12-20 12:10:00');
        $line = $line->fresh();
        $base = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['base_license_type_ids' => [$ids['c'], $ids['b']]])));
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $base['message'], 'base is counted on an Overage line');

        Carbon::setTestNow('2026-12-20 12:15:00');
        $line = $line->fresh();
        $count = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['b']]])));
        $this->assertSame(['license_type_ids'], $count['changed']);
        $this->assertSame('The stored license_type_ids changed. This line is Overage, which does not count that set, so what it bills does not change.', $count['message']);
        $this->assertSame($count['preview_line_total_before'], $count['preview_line_total_after']);
    }

    public function test_per_reseller_license_type_counts_the_count_set_only(): void
    {
        [$client, $line, $ids] = $this->fixture('per_reseller_license_type');
        $token = $this->token();

        $count = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['license_type_ids' => [$ids['a'], $ids['b']]])));
        $this->assertSame(['license_type_ids'], $count['changed']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $count['message'], 'the count set is counted on a reseller line');

        Carbon::setTestNow('2026-12-20 12:10:00');
        $line = $line->fresh();
        $usage = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['usage_license_type_ids' => [$ids['c']], 'base_license_type_ids' => [$ids['c']]])));
        $this->assertSame('The stored usage_license_type_ids, base_license_type_ids changed. This line is Per Reseller License Type, which does not count those sets, so what it bills does not change.', $usage['message']);
    }
}
