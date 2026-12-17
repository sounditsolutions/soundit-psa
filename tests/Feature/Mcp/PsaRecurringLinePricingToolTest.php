<?php

namespace Tests\Feature\Mcp;

use App\Enums\QuantityType;
use App\Models\Asset;
use App\Models\BackupStorageTier;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\McpAuditLog;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\BillingService;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * set_recurring_profile_line_pricing (card peem3qD2, PR2): the staff MCP write
 * that sets one recurring line's pricing mode, tiers or flat price.
 *
 * Every money assertion is an exact figure from the design note's fictional
 * "Users Gold" card (A5): tiers 1@144, 2-4@96, 5-9@80, 10+@64.
 *   graduated 4 = 432.00, volume 4 = 384.00
 *   graduated 9 = 832.00, volume 9 = 720.00
 *   graduated 10 = 896.00, volume 10 = 640.00
 *
 * The two bars on the card are pinned here: a call that does not name
 * pricing_mode keeps the stored mode (even while the tiers change), and a tier
 * list with a repeated up_to bound is refused, never normalised.
 */
class PsaRecurringLinePricingToolTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'set_recurring_profile_line_pricing';

    /** @var array<int, array{up_to: int|null, unit_price: float}> */
    private const USERS_GOLD = [
        ['up_to' => 1, 'unit_price' => 144.0],
        ['up_to' => 4, 'unit_price' => 96.0],
        ['up_to' => 9, 'unit_price' => 80.0],
        ['up_to' => null, 'unit_price' => 64.0],
    ];

    /**
     * USERS_GOLD as it arrives over the MCP wire: the staff endpoint encodes
     * without JSON_PRESERVE_ZERO_FRACTION, so 144.0 reads back as 144.
     *
     * @var array<int, array{up_to: int|null, unit_price: int}>
     */
    private const USERS_GOLD_WIRE = [
        ['up_to' => 1, 'unit_price' => 144],
        ['up_to' => 4, 'unit_price' => 96],
        ['up_to' => 9, 'unit_price' => 80],
        ['up_to' => null, 'unit_price' => 64],
    ];

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $this->actor->id);
    }

    /** @param  array<int, string>  $tools */
    private function token(array $tools = [self::TOOL, 'get_recurring_profile', 'preview_recurring_invoice'], string $label = 'billing-writer'): string
    {
        return McpConfig::rotateStaffToken(allowedTools: $tools, label: $label);
    }

    /** @param  array<string, mixed>  $arguments */
    private function callTool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function tools(string $token): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => [],
            ])
            ->json('result.tools') ?? [];
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }

    private function contract(Client $client): Contract
    {
        return Contract::create([
            'client_id' => $client->id,
            'name' => 'Managed Services Agreement',
            'type' => 'managed',
            'status' => 'active',
            'billing_source' => 'psa',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 15,
            'start_date' => now()->subYear()->toDateString(),
        ]);
    }

    /** @param  array<string, mixed>  $line */
    private function line(Client $client, array $line = []): RecurringInvoiceProfileLine
    {
        $profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract($client)->id,
            'name' => 'Monthly Managed',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 15,
            'next_run_date' => today()->toDateString(),
            'last_run_date' => today()->subMonth()->toDateString(),
        ]);

        return RecurringInvoiceProfileLine::create(array_merge([
            'profile_id' => $profile->id,
            'description' => 'Users Gold',
            'unit_price' => 144.00,
            'pricing_tiers' => self::USERS_GOLD,
            'pricing_mode' => 'graduated',
            'quantity_type' => 'fixed',
            'fixed_quantity' => 4,
            'is_taxable' => true,
            'sort_order' => 0,
        ], $line))->fresh();
    }

    /** @return array<string, mixed> */
    private function args(Client $client, RecurringInvoiceProfileLine $line, array $extra = []): array
    {
        return array_merge([
            'client_id' => $client->id,
            'profile_id' => $line->profile_id,
            'line_id' => $line->id,
            'expected_updated_at' => $line->updated_at->toIso8601String(),
            'reason' => 'contract rate card update',
        ], $extra);
    }

    /** The line's stored columns, read raw so nothing a cast does can hide a write. */
    private function stored(RecurringInvoiceProfileLine $line): array
    {
        return (array) DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->first();
    }

    /** Assert a refusal that wrote nothing: the row is byte-identical and no audit row exists. */
    private function assertRefusedAndUntouched(TestResponse $response, array $storedBefore, RecurringInvoiceProfileLine $line, string $needle): void
    {
        $this->assertTrue((bool) $response->json('result.isError'), 'the call must be refused');
        $this->assertStringContainsString($needle, (string) $response->json('result.content.0.text'));
        $this->assertSame($storedBefore, $this->stored($line), 'a refused call must leave the stored line byte-identical');
        $this->assertSame(0, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count(), 'a refused call writes no audit row');
    }

    // ── grant: explicit only ───────────────────────────────────────────────────────

    public function test_the_tool_sits_in_its_own_sensitive_tier_and_never_on_the_client_tier(): void
    {
        $groups = McpToolRegistry::groups();

        $this->assertSame([self::TOOL], array_column($groups['billing_write']['tools'], 'name'));
        $this->assertTrue($groups['billing_write']['sensitive']);
        foreach ($groups as $key => $group) {
            if ($key !== 'billing_write') {
                $this->assertNotContains(self::TOOL, array_column($group['tools'], 'name'), "{$key} must not also carry the pricing write");
            }
        }
        $this->assertContains(self::TOOL, McpToolRegistry::allToolNames());
    }

    public function test_the_tool_is_not_usable_without_an_explicit_grant(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $arguments = $this->args($client, $line, ['pricing_mode' => 'volume']);

        $legacy = McpConfig::rotateStaffToken();
        $otherGrants = $this->token(['get_recurring_profile', 'preview_recurring_invoice']);

        foreach (['legacy full-surface token' => $legacy, 'token granted only the reads' => $otherGrants] as $label => $token) {
            $this->assertNotContains(self::TOOL, collect($this->tools($token))->pluck('name')->all(), "{$label} must not be shown the tool");

            $response = $this->callTool($token, self::TOOL, $arguments);
            $this->assertTrue((bool) $response->json('result.isError'), "{$label} must be refused");
            $this->assertStringContainsString('Tool not allowed for this token', (string) $response->json('result.content.0.text'));
        }
        $this->assertSame($storedBefore, $this->stored($line));
        $this->assertSame(0, TechnicianActionLog::query()->count());

        // Positive control: the same call with the grant by name writes.
        $granted = $this->token([self::TOOL]);
        $listed = collect($this->tools($granted))->keyBy('name');
        $this->assertTrue($listed->has(self::TOOL));
        $this->assertSame(
            ['client_id', 'profile_id', 'line_id', 'expected_updated_at', 'reason'],
            $listed[self::TOOL]['inputSchema']['required'],
        );
        $this->assertSame('volume', $this->decoded($this->callTool($granted, self::TOOL, $arguments))['after']['pricing_mode'] ?? null);
    }

    // ── client fence ───────────────────────────────────────────────────────────────

    /**
     * A line on another client's profile answers byte-for-byte as a line that
     * does not exist, so the tool cannot be used to probe other clients' ids.
     */
    public function test_another_clients_line_is_not_found_byte_identical_to_a_missing_line(): void
    {
        $mine = Client::factory()->create();
        $theirs = Client::factory()->create();
        $theirLine = $this->line($theirs);
        $storedBefore = $this->stored($theirLine);
        $token = $this->token();

        $crossClient = $this->callTool($token, self::TOOL, $this->args($mine, $theirLine, ['pricing_mode' => 'volume']));
        $missing = $this->callTool($token, self::TOOL, array_merge($this->args($mine, $theirLine, ['pricing_mode' => 'volume']), ['line_id' => $theirLine->id + 1000]));

        $this->assertSame('{"error":"Recurring profile line not found"}', $crossClient->json('result.content.0.text'));
        $this->assertSame($missing->json('result'), $crossClient->json('result'));
        $this->assertRefusedAndUntouched($crossClient, $storedBefore, $theirLine, 'Recurring profile line not found');

        // Positive control: the owning client's same call writes.
        $owned = $this->decoded($this->callTool($token, self::TOOL, $this->args($theirs, $theirLine, ['pricing_mode' => 'volume'])));
        $this->assertSame('volume', $owned['after']['pricing_mode'] ?? null);
    }

    public function test_a_line_from_another_profile_of_the_same_client_is_not_found(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $otherProfileLine = $this->line($client);
        $this->assertNotSame($line->profile_id, $otherProfileLine->profile_id);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'profile_id' => $otherProfileLine->profile_id,
            'pricing_mode' => 'volume',
        ]));

        $this->assertSame('{"error":"Recurring profile line not found"}', $response->json('result.content.0.text'));
        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'Recurring profile line not found');
    }

    /**
     * A line whose profile's contract is soft-deleted answers byte-for-byte as
     * a line that does not exist, and nothing is written.
     */
    public function test_a_line_under_a_soft_deleted_contract_is_not_found_byte_identical_to_a_missing_line(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $contract = RecurringInvoiceProfile::query()->findOrFail($line->profile_id)->contract;
        $contract->delete();
        $this->assertSoftDeleted($contract);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $trashed = $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));
        $missing = $this->callTool($token, self::TOOL, array_merge($this->args($client, $line, ['pricing_mode' => 'volume']), ['line_id' => $line->id + 1000]));

        $this->assertSame('{"error":"Recurring profile line not found"}', $trashed->json('result.content.0.text'));
        $this->assertSame($missing->json('result'), $trashed->json('result'));
        $this->assertRefusedAndUntouched($trashed, $storedBefore, $line, 'Recurring profile line not found');

        // Positive control: the same call writes once the contract is restored.
        $contract->restore();
        $restored = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertSame('volume', $restored['after']['pricing_mode'] ?? null);
    }

    public function test_a_missing_or_malformed_client_id_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $absent = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($absent['client_id']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $absent), $storedBefore, $line, 'client_id is required');
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, array_merge($absent, ['client_id' => 'abc'])),
            $storedBefore, $line, 'client_id is required',
        );
    }

    // ── concurrency, kill switch, keys, reason ────────────────────────────────────────

    public function test_a_stale_expected_updated_at_is_refused_and_writes_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $staleStamp = $line->updated_at->copy()->subMinute()->toIso8601String();
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $staleStamp,
            'pricing_mode' => 'volume',
        ]));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'changed since you read it');

        // The stamp is also REQUIRED: omitting it is refused, not treated as "no check".
        $withoutStamp = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($withoutStamp['expected_updated_at']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $withoutStamp), $storedBefore, $line, 'expected_updated_at is required');
    }

    /**
     * The stamp a write returns is the one the next write must send; the
     * pre-write stamp is stale from then on, even within the same second.
     */
    public function test_after_a_write_the_old_stamp_is_stale_and_the_returned_one_works(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();
        $oldStamp = $line->updated_at->toIso8601String();

        $first = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertTrue($first['success'] ?? false);
        $this->assertNotSame($oldStamp, $first['updated_at']);

        $storedAfterFirst = $this->stored($line);
        $replay = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $oldStamp,
            'pricing_mode' => 'graduated',
        ]));
        $this->assertTrue((bool) $replay->json('result.isError'));
        $this->assertStringContainsString('changed since you read it', (string) $replay->json('result.content.0.text'));
        $this->assertSame($storedAfterFirst, $this->stored($line));

        $second = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $first['updated_at'],
            'pricing_mode' => 'graduated',
        ])));
        $this->assertSame('graduated', $second['after']['pricing_mode'] ?? null);
        $this->assertSame(2, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    public function test_the_kill_switch_refuses_the_write(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();
        Setting::setValue('technician_kill_switch', '1');

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'kill-switch engaged');

        // Positive control: the same call goes through once the switch is off.
        Setting::setValue('technician_kill_switch', '0');
        $this->assertSame('volume', $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])))['after']['pricing_mode'] ?? null);
    }

    public function test_unknown_keys_are_refused_not_ignored(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        foreach ([
            // license_type_ids is a declared set argument since PR3; the
            // scalar license_type_id is not, and stays refused.
            'unknown top-level key' => [['pricing_mode' => 'volume', 'license_type_id' => 1], 'license_type_id'],
            'staged is not a lane here' => [['pricing_mode' => 'volume', 'staged' => true], 'staged'],
            'unknown key inside a tier' => [['pricing_tiers' => [['up_to' => null, 'unit_price' => 96, 'label' => 'x']]], 'label'],
        ] as $label => [$extra, $needle]) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, $extra));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, $needle);
        }
    }

    public function test_a_missing_or_blank_reason_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $without = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($without['reason']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $without), $storedBefore, $line, 'reason is required');
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume', 'reason' => '   '])),
            $storedBefore, $line, 'reason is required',
        );
    }

    // ── tier lists: refused, never normalised (bar: r2 diff:9) ───────────────────────

    /**
     * BAR. A repeated up_to bound is refused. normalize() would keep both
     * tiers and the second could never bill (4@96 then 4@80: the 80 never
     * applies), so the tool refuses rather than store a price nobody can pay.
     */
    public function test_a_tier_list_with_a_repeated_bound_is_refused_not_normalised(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_mode' => 'volume']);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        foreach (['volume', null] as $mode) {
            $extra = ['pricing_tiers' => [
                ['up_to' => 1, 'unit_price' => 144],
                ['up_to' => 4, 'unit_price' => 96],
                ['up_to' => 4, 'unit_price' => 80],
                ['up_to' => null, 'unit_price' => 64],
            ]];
            if ($mode !== null) {
                $extra['pricing_mode'] = $mode;
            }
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, $extra));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'repeats the bound up_to 4');
        }
    }

    /**
     * The web form still stores a repeated bound (ticket #8840). A mode-only
     * call on such a line would reprice a list nobody can bill as written, so
     * it is refused until the caller sends the whole list.
     * Stored 4@96 then 4@80: the second tier can never bill. After the
     * caller sends a clean list, volume 5 units bill 5 x 80 = 400.00.
     */
    public function test_a_mode_change_on_a_stored_list_with_a_repeated_bound_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['fixed_quantity' => 5, 'unit_price' => 96.00, 'pricing_tiers' => [
            ['up_to' => 4, 'unit_price' => 96.0],
            ['up_to' => 4, 'unit_price' => 80.0],
            ['up_to' => null, 'unit_price' => 80.0],
        ]]);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])),
            $storedBefore, $line, 'repeats the bound up_to 4',
        );

        // Sending a clean list with the mode is accepted.
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, [
            'pricing_mode' => 'volume',
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 80]],
        ])));
        $this->assertSame('volume', $result['after']['pricing_mode']);
        $this->assertSame('400.00', $result['preview_line_total_after']);
    }

    /**
     * A stored list over the 50-tier cap (the web form has no cap) cannot be
     * resent through this tool, so the refusal must not advise a resend: it
     * points to the web form. Other stored problems keep the resend advice
     * (test_a_mode_change_on_a_stored_list_with_a_repeated_bound_is_refused).
     */
    public function test_a_stored_list_over_the_tier_cap_is_refused_without_resend_advice(): void
    {
        $client = Client::factory()->create();
        $tiers = [];
        for ($bound = 1; $bound <= 50; $bound++) {
            $tiers[] = ['up_to' => $bound, 'unit_price' => 96.0];
        }
        $tiers[] = ['up_to' => null, 'unit_price' => 80.0];
        $this->assertCount(51, $tiers);
        $line = $this->line($client, ['fixed_quantity' => 5, 'unit_price' => 96.00, 'pricing_tiers' => $tiers]);
        $storedBefore = $this->stored($line);

        $response = $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'Shorten it in the web form first');
        $text = (string) $response->json('result.content.0.text');
        $this->assertStringContainsString('has 51 tiers, more than the 50', $text);
        $this->assertStringNotContainsString('Send the complete pricing_tiers', $text);
    }

    /**
     * diff:1. pricing_mode outside the enum is refused on a money write, never
     * written under the stored mode: a wrong-case value, an unknown value and
     * a non-string, each beside valid tiers.
     */
    public function test_an_invalid_pricing_mode_is_refused_and_writes_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();
        $validTiers = [['up_to' => 4, 'unit_price' => 90], ['up_to' => null, 'unit_price' => 70]];

        foreach (['wrong case' => 'Volume', 'unknown' => 'tiered', 'non-string' => 1] as $label => $mode) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, [
                'pricing_mode' => $mode,
                'pricing_tiers' => $validTiers,
            ]));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'pricing_mode must be graduated or volume. Omit it to keep the line\'s stored mode.');
        }
    }

    public function test_more_than_one_unbounded_tier_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);

        $response = $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => [
            ['up_to' => 4, 'unit_price' => 96],
            ['up_to' => null, 'unit_price' => 80],
            ['up_to' => null, 'unit_price' => 64],
        ]]));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'more than one unbounded tier');
    }

    /**
     * Each shape normalize() would silently rewrite into different money is
     * refused with the reason.
     */
    public function test_lists_that_normalise_to_something_else_are_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $cases = [
            'out of order' => [[['up_to' => 9, 'unit_price' => 80], ['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'ascending up_to order'],
            'last tier bounded' => [[['up_to' => 4, 'unit_price' => 96], ['up_to' => 9, 'unit_price' => 80]], 'last tier must be unbounded'],
            'bounded after unbounded' => [[['up_to' => null, 'unit_price' => 64], ['up_to' => 4, 'unit_price' => 96]], 'bounded tier after the unbounded one'],
            'up_to zero' => [[['up_to' => 0, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'up_to fractional' => [[['up_to' => 4.5, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'up_to string' => [[['up_to' => '4', 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'negative price' => [[['up_to' => null, 'unit_price' => -1]], 'unit_price must be a number >= 0'],
            'three decimals' => [[['up_to' => null, 'unit_price' => 96.005]], 'at most two decimals'],
            'missing price' => [[['up_to' => null]], 'needs both up_to'],
            'missing up_to' => [[['unit_price' => 96]], 'needs both up_to'],
            'not a list' => [['a' => ['up_to' => null, 'unit_price' => 96]], 'must be a list'],
        ];
        foreach ($cases as $label => [$tiers, $needle]) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => $tiers]));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, $needle);
        }
    }

    public function test_volume_with_no_tiers_is_refused(): void
    {
        $client = Client::factory()->create();
        $flat = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);
        $storedBefore = $this->stored($flat);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $flat, ['pricing_mode' => 'volume'])),
            $storedBefore, $flat, 'Volume pricing needs at least one tier',
        );

        // Volume with tiers [] in the same call is the same refusal.
        $tiered = $this->line($client);
        $tieredBefore = $this->stored($tiered);
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $tiered, ['pricing_mode' => 'volume', 'pricing_tiers' => [], 'unit_price' => 96])),
            $tieredBefore, $tiered, 'Volume pricing needs at least one tier',
        );
    }

    public function test_unit_price_beside_tiers_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        // Sent with new tiers, and sent alone on a line that already has tiers.
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD, 'unit_price' => 96])),
            $storedBefore, $line, 'unit_price is refused on a tiered line',
        );
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['unit_price' => 96])),
            $storedBefore, $line, 'unit_price is refused on a tiered line',
        );
    }

    /** contract:2: on a line with no SKU card the refusal keeps its exact sentence, flat route included. */
    public function test_unit_price_on_a_tiered_line_without_a_card_keeps_the_flat_advice(): void
    {
        $token = $this->token();
        $sentence = 'unit_price is refused on a tiered line: its unit price is its first tier\'s price. Send pricing_tiers [] with unit_price to make it flat. Nothing was written.';

        $client = Client::factory()->create();
        $line = $this->line($client);
        $before = $this->stored($line);
        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['unit_price' => 96]));
        $this->assertRefusedAndUntouched($response, $before, $line, $sentence);
        $this->assertSame(['error' => $sentence], json_decode((string) $response->json('result.content.0.text'), true));

        // Same population as the carded case: a tiered Backup Storage (GB) line whose SKU has no card.
        $noCardClient = Client::factory()->create();
        $noCard = $this->backupLine($noCardClient, 4, self::USERS_GOLD, true, false);
        $before = $this->stored($noCard);
        $response = $this->callTool($token, self::TOOL, $this->args($noCardClient, $noCard, ['unit_price' => 96]));
        $this->assertRefusedAndUntouched($response, $before, $noCard, $sentence);
        $this->assertSame(['error' => $sentence], json_decode((string) $response->json('result.content.0.text'), true));
    }

    /**
     * On a tiered VOLUME line with no SKU card, unit_price alone is refused and
     * the refusal names the call that works: pricing_tiers [] with unit_price
     * AND pricing_mode graduated (the call without the mode keeps volume and is
     * refused). 5 users: volume 400.00, flat 5 x 96 = 480.00.
     */
    public function test_unit_price_on_a_tiered_volume_line_without_a_card_advises_the_call_that_works(): void
    {
        $token = $this->token();
        $sentence = 'unit_price is refused on a tiered line: its unit price is its first tier\'s price. This line is volume-priced: send pricing_tiers [] with unit_price and pricing_mode graduated to make it flat. Nothing was written.';

        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_mode' => 'volume', 'fixed_quantity' => 5]);
        $before = $this->stored($line);
        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['unit_price' => 96]));
        $this->assertRefusedAndUntouched($response, $before, $line, $sentence);
        $this->assertSame(['error' => $sentence], json_decode((string) $response->json('result.content.0.text'), true));

        // The call it advises succeeds.
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96, 'pricing_mode' => 'graduated'])));
        $this->assertTrue($result['success'] ?? false);
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame('400.00', $result['preview_line_total_before']);
        $this->assertSame('480.00', $result['preview_line_total_after']);
        $this->assertSame(1, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());

        // Same population as the carded case: a tiered volume Backup Storage (GB) line whose SKU has no card.
        $noCardClient = Client::factory()->create();
        $noCard = $this->backupLine($noCardClient, 4, self::USERS_GOLD, true, false);
        DB::table('recurring_invoice_profile_lines')->where('id', $noCard->id)->update(['pricing_mode' => 'volume']);
        $noCard = $noCard->fresh();
        $before = $this->stored($noCard);
        $auditBefore = TechnicianActionLog::query()->count();
        $response = $this->callTool($token, self::TOOL, $this->args($noCardClient, $noCard, ['unit_price' => 96]));
        $this->assertTrue((bool) $response->json('result.isError'));
        $this->assertSame(['error' => $sentence], json_decode((string) $response->json('result.content.0.text'), true));
        $this->assertSame($before, $this->stored($noCard));
        $this->assertSame($auditBefore, TechnicianActionLog::query()->count());
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($noCardClient, $noCard, ['pricing_tiers' => [], 'unit_price' => 96, 'pricing_mode' => 'graduated'])));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after'] ?? null);
    }

    public function test_empty_tiers_need_a_unit_price_and_then_make_the_line_flat_graduated(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => []])),
            $storedBefore, $line, 'needs unit_price in the same call',
        );

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96])));

        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame('432.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $stored = $this->stored($line);
        $this->assertNull($stored['pricing_tiers']);
        $this->assertSame('96.00', number_format((float) $stored['unit_price'], 2, '.', ''));
        $this->assertSame('graduated', $stored['pricing_mode']);
    }

    /** A volume line made flat must say graduated in the same call: an untiered line stores graduated. 5 users: volume 400.00, flat 5 x 96 = 480.00. */
    public function test_a_volume_line_made_flat_without_naming_the_mode_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_mode' => 'volume', 'fixed_quantity' => 5]);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96])),
            $storedBefore, $line, 'needs pricing_mode graduated in the same call',
        );

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96, 'pricing_mode' => 'graduated'])));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame('400.00', $result['preview_line_total_before']);
        $this->assertSame('480.00', $result['preview_line_total_after']);
    }

    // ── absent pricing_mode keeps the stored mode (bar, kept) ─────────────────

    /**
     * BAR. The web form's update() always sends pricing_mode; a tool caller
     * will not. A call that changes only the tiers must leave a volume line
     * volume. 10 users on Users Gold: volume 640.00, graduated would be 896.00.
     */
    public function test_absent_pricing_mode_keeps_a_volume_line_volume_while_the_tiers_change(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, [
            'pricing_mode' => 'volume',
            'fixed_quantity' => 10,
            'unit_price' => 96.00,
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]],
        ]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD])));

        $this->assertSame('volume', $result['before']['pricing_mode']);
        $this->assertSame('volume', $result['after']['pricing_mode']);
        $this->assertSame('volume', $this->stored($line)['pricing_mode']);
        $this->assertSame(['pricing_tiers', 'unit_price'], $result['changed']);
        $this->assertSame('800.00', $result['preview_line_total_before']);
        $this->assertSame('640.00', $result['preview_line_total_after']);
    }

    /** The same bar from the other side: a graduated line stays graduated. Users Gold at 4: 432.00 (volume would be 384.00). */
    public function test_absent_pricing_mode_keeps_a_graduated_line_graduated_while_the_tiers_change(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, [
            'pricing_mode' => 'graduated',
            'unit_price' => 96.00,
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]],
        ]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD])));

        $this->assertSame('graduated', $result['after']['pricing_mode']);
        $this->assertSame('graduated', $this->stored($line)['pricing_mode']);
        $this->assertSame('384.00', $result['preview_line_total_before']);
        $this->assertSame('432.00', $result['preview_line_total_after']);
    }

    // ── the write: shape, money, audit, read-back ─────────────────────────────────────

    /**
     * graduated -> volume on Users Gold at the note's quantities. The totals
     * are this line's alone, though the profile has a second line.
     */
    public function test_before_and_after_shape_with_exact_preview_totals(): void
    {
        $client = Client::factory()->create();
        $token = $this->token();

        foreach ([4 => ['432.00', '384.00'], 9 => ['832.00', '720.00'], 10 => ['896.00', '640.00']] as $quantity => [$graduated, $volume]) {
            $line = $this->line($client, ['fixed_quantity' => $quantity]);
            RecurringInvoiceProfileLine::create([
                'profile_id' => $line->profile_id,
                'description' => 'Managed Workstation',
                'unit_price' => 80.00,
                'quantity_type' => 'fixed',
                'fixed_quantity' => 3,
                'sort_order' => 1,
            ]);

            $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));

            $this->assertSame(
                ['success', 'line_id', 'profile_id', 'client_id', 'before', 'after', 'changed', 'preview_line_total_before', 'preview_line_total_after', 'updated_at', 'message'],
                array_keys($result),
            );
            $this->assertSame($line->id, $result['line_id']);
            $this->assertSame($line->profile_id, $result['profile_id']);
            $this->assertSame($client->id, $result['client_id']);
            $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['before']);
            $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
            $this->assertSame(['pricing_mode'], $result['changed']);
            $this->assertSame($graduated, $result['preview_line_total_before'], "graduated total at {$quantity}");
            $this->assertSame($volume, $result['preview_line_total_after'], "volume total at {$quantity}");
        }
    }

    public function test_a_flat_line_unit_price_change_is_priced_before_and_after(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['unit_price' => 96])));

        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame(['unit_price'], $result['changed']);
        $this->assertSame('320.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
    }

    /** A tiered line's unit price is its first tier's price, as the web form stores it. */
    public function test_new_tiers_set_the_unit_price_to_the_first_tier_price(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, [
            'pricing_tiers' => self::USERS_GOLD,
            'pricing_mode' => 'volume',
        ])));

        $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
        $this->assertSame(['pricing_mode', 'pricing_tiers', 'unit_price'], $result['changed']);
        $this->assertSame('320.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
    }

    public function test_an_audit_row_is_written_with_client_id_the_diff_and_the_reason(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);

        $this->callTool($this->token(label: 'billing-writer'), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $rows = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame($client->id, $row->client_id);
        $this->assertNull($row->ticket_id);
        $this->assertSame($this->actor->id, $row->actor_id);
        $this->assertSame('executed', $row->result_status);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row->content_hash);
        $this->assertSame(
            '[recurring_profile_line#'.$line->id.'] profile '.$line->profile_id.'. Reason: contract rate card update. Changes: pricing_mode: "graduated" -> "volume"',
            $row->summary,
        );

        // A tier change carries the rate cards (staff-only, ruled acceptable).
        $fresh = $line->fresh();
        $this->callTool($this->token(), self::TOOL, $this->args($client, $fresh, ['pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 80]]]));
        $tierRow = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->latest('id')->first();
        $this->assertSame($client->id, $tierRow->client_id);
        $this->assertStringContainsString('pricing_tiers: [{"up_to":1,"unit_price":144},{"up_to":4,"unit_price":96},{"up_to":9,"unit_price":80},{"up_to":null,"unit_price":64}] -> [{"up_to":4,"unit_price":96},{"up_to":null,"unit_price":80}]', $tierRow->summary);
        $this->assertStringContainsString('unit_price: "144.00" -> "96.00"', $tierRow->summary);
        $this->assertNotSame($row->content_hash, $tierRow->content_hash);

        // The MCP request audit keeps ids, not the reason text or the rates.
        $mcp = McpAuditLog::query()->where('tool_name', self::TOOL)->latest('id')->first();
        $this->assertSame($client->id, $mcp->arguments['client_id']);
        $this->assertSame(2, $mcp->arguments['pricing_tiers_count']);
        $this->assertSame(mb_strlen('contract rate card update'), $mcp->arguments['reason_length']);
        $this->assertArrayNotHasKey('reason', $mcp->arguments);
        $this->assertArrayNotHasKey('pricing_tiers', $mcp->arguments);
    }

    public function test_a_call_that_changes_nothing_writes_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, [
            'pricing_mode' => 'graduated',
            'pricing_tiers' => self::USERS_GOLD,
        ])));

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['changed']);
        $this->assertSame($result['before'], $result['after']);
        $this->assertSame('432.00', $result['preview_line_total_before']);
        $this->assertSame('432.00', $result['preview_line_total_after']);
        $this->assertSame($storedBefore, $this->stored($line));
        $this->assertSame(0, TechnicianActionLog::query()->count());
    }

    /**
     * The read-back contract: what the tool reports is what get_recurring_profile
     * reads and what preview_recurring_invoice bills, in the same test.
     */
    public function test_read_back_through_get_recurring_profile_and_preview_recurring_invoice(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertSame('384.00', $result['preview_line_total_after']);

        $profile = $this->decoded($this->callTool($token, 'get_recurring_profile', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $read = collect($profile['lines'])->firstWhere('id', $line->id);
        $this->assertSame('volume', $read['pricing_mode']);
        $this->assertSame(self::USERS_GOLD_WIRE, $read['pricing_tiers']);
        $this->assertSame($result['updated_at'], $read['updated_at']);

        $preview = $this->decoded($this->callTool($token, 'preview_recurring_invoice', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $this->assertCount(1, $preview['lines'], 'a volume line previews as ONE row');
        $this->assertSame('Users Gold', $preview['lines'][0]['description']);
        $this->assertSame(4, $preview['lines'][0]['quantity']);
        $this->assertEquals(96.0, $preview['lines'][0]['unit_price']);
        $this->assertEquals(384.0, $preview['lines'][0]['amount']);
        $this->assertSame('[volume: 4 tiers, $96.00/unit]', $preview['lines'][0]['quantity_source']);
        $this->assertEquals(384.0, $preview['subtotal']);

        // And back to graduated with the returned stamp: two band rows, 432.00.
        $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'graduated', 'expected_updated_at' => $result['updated_at']]));
        $preview = $this->decoded($this->callTool($token, 'preview_recurring_invoice', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $this->assertCount(2, $preview['lines']);
        $this->assertEquals(432.0, $preview['subtotal']);
    }

    /**
     * The two preview totals come from BillingService::previewInvoice(). It must
     * persist nothing: no invoice, no invoice line, no moved run date, and only
     * the one line the tool wrote changes.
     */
    public function test_the_preview_the_totals_come_from_persists_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $profile = RecurringInvoiceProfile::query()->findOrFail($line->profile_id);
        $profileRowBefore = (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first();

        $preview = app(BillingService::class)->previewInvoice($profile);
        $this->assertEquals(432.0, $preview['subtotal']);
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
        $this->assertSame($profileRowBefore, (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first());

        $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
        $this->assertSame($profileRowBefore, (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first());
        $this->assertSame(1, RecurringInvoiceProfileLine::query()->count());
    }

    // ── r2: no read after commit (diff:1 + diff:2) ─────────────────

    /** The returned stamp is the stored one, to the second, and the next write accepts it. */
    public function test_the_returned_updated_at_is_the_stored_one_and_is_accepted_next(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();

        $first = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertTrue($first['success'] ?? false);

        $stored = Carbon::parse($this->stored($line)['updated_at']);
        $this->assertTrue(Carbon::parse($first['updated_at'])->equalTo($stored), 'returned '.$first['updated_at'].' vs stored '.$stored->toIso8601String());
        $this->assertSame($line->fresh()->updated_at->toIso8601String(), $first['updated_at']);

        $second = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $first['updated_at'],
            'pricing_mode' => 'graduated',
        ])));
        $this->assertTrue($second['success'] ?? false);
        $this->assertSame('graduated', $this->stored($line)['pricing_mode']);
    }

    /**
     * diff:1. A web-form save queued on the row lock deletes and recreates
     * every line the moment the tool commits. The committed write is still
     * reported as committed, with its own values and its own totals.
     */
    public function test_a_line_deleted_right_after_commit_still_returns_the_committed_write(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        RecurringInvoiceProfileLine::saved(function (RecurringInvoiceProfileLine $saved): void {
            DB::afterCommit(fn () => DB::table('recurring_invoice_profile_lines')->where('id', $saved->id)->delete());
        });

        $response = $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));
        $result = $this->decoded($response);
        $this->assertTrue($result['success'] ?? false);
        $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
        $this->assertSame(['pricing_mode'], $result['changed']);
        $this->assertSame('432.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $result['message']);
        $this->assertSame([], $this->stored($line), 'the hook really deleted the line after commit');
        $this->assertSame(1, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    /**
     * diff:2. Another writer lands in place right after commit. The response
     * still carries this write's after, total and stamp, never the other's.
     */
    public function test_a_change_landing_right_after_commit_does_not_leak_into_the_response(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $laterStamp = $line->updated_at->copy()->addMinutes(5);
        RecurringInvoiceProfileLine::saved(function (RecurringInvoiceProfileLine $saved) use ($laterStamp): void {
            DB::afterCommit(fn () => DB::table('recurring_invoice_profile_lines')->where('id', $saved->id)->update([
                'pricing_tiers' => json_encode([['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]]),
                'unit_price' => 96.00,
                'updated_at' => $laterStamp,
            ]));
        });

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));

        $this->assertTrue($result['success'] ?? false);
        $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $this->assertFalse(Carbon::parse($result['updated_at'])->equalTo($laterStamp), 'the returned stamp is this write\'s, not the later writer\'s');
        $this->assertSame('96.00', number_format((float) $this->stored($line)['unit_price'], 2, '.', ''), 'the hook really wrote after commit');
    }

    // ── r2: the audit summary is stored whole (diff:3) ───────────────────────────────

    public function test_a_fifty_tier_replace_with_a_long_reason_keeps_the_whole_after_card(): void
    {
        $card = function (int $base, array $prices): array {
            $tiers = [];
            for ($i = 0; $i < 49; $i++) {
                $tiers[] = ['up_to' => $base + $i, 'unit_price' => $prices[$i % 2]];
            }
            $tiers[] = ['up_to' => null, 'unit_price' => $prices[0]];

            return $tiers;
        };
        $before = $card(10000001, [144.0, 96.0]);
        $after = $card(20000001, [80.0, 64.0]);
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => $before, 'fixed_quantity' => 4]);
        $reason = str_repeat('r', 500);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => $after, 'reason' => $reason])));
        $this->assertTrue($result['success'] ?? false);

        $row = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->sole();
        $this->assertGreaterThan(4000, mb_strlen($row->summary), 'the case must exceed the old 4000 cut to test it');
        $this->assertStringContainsString('Reason: '.$reason.'.', $row->summary);
        $this->assertStringContainsString('pricing_tiers: '.json_encode($before).' -> '.json_encode($after), $row->summary);
        $this->assertStringEndsWith('unit_price: "144.00" -> "80.00"', $row->summary);
    }

    // ── r2: a backup line its SKU's storage card bills (context:1) ──────────────────────

    /**
     * A Backup Storage (GB) line on a SKU with a backup-storage rate card, the
     * client measuring $gb GB. Fictional card from the note's numbers: up to
     * 9 GB @ 80.00, above that 64.00 (or, with $unbounded false, only the
     * bounded tier). The line stores unit_price 144.00 and the tiers given.
     */
    private function backupLine(Client $client, int $gb, ?array $tiers = null, bool $unbounded = true, bool $card = true): RecurringInvoiceProfileLine
    {
        $sku = Sku::create([
            'name' => 'Cloud Backup Storage',
            'sku_code' => 'BKP-GB-'.$client->id,
            'unit_price' => '0',
            'unit_cost' => '0',
            'default_quantity_type' => QuantityType::PerBackupStorageGb,
            'is_taxable' => true,
            'is_active' => true,
        ]);
        if ($card) {
            BackupStorageTier::create(['sku_id' => $sku->id, 'up_to_gb' => 9, 'unit_price' => '80.00', 'sort_order' => 0]);
            if ($unbounded) {
                BackupStorageTier::create(['sku_id' => $sku->id, 'up_to_gb' => null, 'unit_price' => '64.00', 'sort_order' => 1]);
            }
        }
        if ($gb > 0) {
            Asset::factory()->for($client)->create(['backup_cloud_bytes' => $gb * 1024 ** 3]);
        }

        return $this->line($client, [
            'description' => 'Cloud Backup Storage',
            'sku_id' => $sku->id,
            'quantity_type' => QuantityType::PerBackupStorageGb->value,
            'unit_price' => 144.00,
            'pricing_tiers' => $tiers,
            'pricing_mode' => 'graduated',
        ]);
    }

    /** Refused: unit_price alone, and pricing_tiers [] with unit_price. Nothing written, no audit row; the message names the SKU card. */
    public function test_a_write_leaving_a_carded_backup_line_untiered_is_refused(): void
    {
        $client = Client::factory()->create();
        $token = $this->token();

        $flat = $this->backupLine($client, 4);
        $before = $this->stored($flat);
        $this->assertSame('320.00', number_format((float) app(BillingService::class)->previewInvoice(RecurringInvoiceProfile::query()->findOrFail($flat->profile_id))['subtotal'], 2, '.', ''), 'the SKU card bills 4 GB x 80.00, not unit_price 144.00');
        $response = $this->callTool($token, self::TOOL, $this->args($client, $flat, ['unit_price' => 96]));
        $this->assertRefusedAndUntouched($response, $before, $flat, 'billed by its SKU\'s backup-storage rate card (SKU #'.$flat->sku_id.' Cloud Backup Storage)');
        $this->assertStringContainsString('send pricing_tiers: line tiers win over the SKU card', (string) $response->json('result.content.0.text'));

        // A tiered line made flat would fall back to the card: refused the same way.
        $tieredClient = Client::factory()->create();
        $tiered = $this->backupLine($tieredClient, 4, self::USERS_GOLD);
        $before = $this->stored($tiered);
        foreach ([['pricing_tiers' => [], 'unit_price' => 96], ['pricing_tiers' => []]] as $extra) {
            $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $this->args($tieredClient, $tiered, $extra)), $before, $tiered, 'billed by its SKU\'s backup-storage rate card');
        }
    }

    /**
     * contract:2: a TIERED carded backup line sent
     * unit_price (alone, or beside tiers) is refused with the card named and
     * pricing_tiers as the only route; it never advises pricing_tiers [] or a
     * flat line, which the card check would refuse.
     */
    public function test_unit_price_on_a_tiered_carded_backup_line_names_the_card_and_never_advises_flat(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $line = $this->backupLine($client, 4, self::USERS_GOLD);
        $before = $this->stored($line);

        foreach ([['unit_price' => 96], ['pricing_tiers' => self::USERS_GOLD, 'unit_price' => 96]] as $extra) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, $extra));
            $this->assertRefusedAndUntouched($response, $before, $line, 'backup-storage rate card (SKU #'.$line->sku_id.' Cloud Backup Storage)');
            $text = (string) $response->json('result.content.0.text');
            $this->assertStringContainsString('Only pricing_tiers changes this line\'s price.', $text);
            $this->assertStringNotContainsString('pricing_tiers []', $text);
            $this->assertStringNotContainsString('[]', $text);
            $this->assertStringNotContainsStringIgnoringCase('flat', $text);
        }
        $this->assertSame(0, TechnicianActionLog::query()->where('result_status', 'executed')->count(), 'no executed row for a refused call');
    }

    /**
     * The refusal keys on the SKU HAVING a card, never on today's quantity:
     * the same refusal at 0 GB, and at 50 GB on a card whose only tier is
     * bounded at 9 GB (resolveUnitPrice still bills that card's rate).
     */
    public function test_the_backup_card_refusal_does_not_depend_on_the_measured_quantity(): void
    {
        $token = $this->token();
        foreach (['0 GB' => [0, true], '50 GB past a bounded-only card' => [50, false]] as $label => [$gb, $unbounded]) {
            $client = Client::factory()->create();
            $line = $this->backupLine($client, $gb, null, $unbounded);
            $before = $this->stored($line);
            $this->assertRefusedAndUntouched(
                $this->callTool($token, self::TOOL, $this->args($client, $line, ['unit_price' => 96])),
                $before, $line, 'billed by its SKU\'s backup-storage rate card',
            );
        }
        $this->assertSame('4000.00', number_format((float) app(BillingService::class)->previewInvoice(RecurringInvoiceProfile::query()->findOrFail($line->profile_id))['subtotal'], 2, '.', ''), 'the bounded-only card bills 50 GB x 80.00');
    }

    /** Positive control on the same population: a backup line with no SKU card, or no SKU, is billed flat and stays writable flat. */
    public function test_a_backup_line_without_a_sku_card_is_still_writable_flat(): void
    {
        $token = $this->token();

        $client = Client::factory()->create();
        $noCard = $this->backupLine($client, 4, null, true, false);
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $noCard, ['unit_price' => 96])));
        $this->assertTrue($result['success'] ?? false);
        $this->assertSame('576.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $result['message']);

        $client = Client::factory()->create();
        $noSku = $this->backupLine($client, 4);
        DB::table('recurring_invoice_profile_lines')->where('id', $noSku->id)->update(['sku_id' => null]);
        $noSku = $noSku->fresh();
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $noSku, ['unit_price' => 96])));
        $this->assertSame('384.00', $result['preview_line_total_after'] ?? null);
    }

    /** Line tiers on a carded backup line are allowed: they win over the SKU card. 4 GB: card 4 x 80.00 = 320.00; Users Gold graduated 432.00, volume 384.00. */
    public function test_tiers_on_a_carded_backup_line_are_accepted_with_exact_totals(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $line = $this->backupLine($client, 4);

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD])));
        $this->assertTrue($result['success'] ?? false);
        $this->assertSame('320.00', $result['preview_line_total_before']);
        $this->assertSame('432.00', $result['preview_line_total_after']);
        $this->assertSame('Line pricing updated. It applies from the next invoice run.', $result['message']);

        $again = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume', 'expected_updated_at' => $result['updated_at']])));
        $this->assertSame('432.00', $again['preview_line_total_before']);
        $this->assertSame('384.00', $again['preview_line_total_after']);
        $this->assertSame(2, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    /**
     * "Applies from the next invoice run" only where the change can bill. An
     * untiered line stored as volume (the form never writes one; older data
     * can hold one) set to graduated changes nothing billing reads.
     */
    public function test_a_mode_change_on_an_untiered_line_does_not_say_it_applies(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 96.00, 'pricing_mode' => 'volume']);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'graduated'])));

        $this->assertTrue($result['success'] ?? false);
        $this->assertSame(['pricing_mode'], $result['changed']);
        $this->assertSame('384.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $this->assertSame('The stored pricing_mode was set to graduated. The line has no tiers, so billing does not read its mode and what it bills does not change.', $result['message']);
        $this->assertStringNotContainsString('applies from the next invoice run', $result['message']);
    }

    // ── r2: the loosening survivors (A2, A3, A4, A5, A7) and the free tier (A10) ──────────

    /** A2: the stamp must match exactly. A later stamp is refused as surely as an earlier one. */
    public function test_a_future_and_a_past_stamp_are_both_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $before = $this->stored($line);
        $token = $this->token();

        foreach (['future' => $line->updated_at->copy()->addSecond(), 'past' => $line->updated_at->copy()->subSecond()] as $label => $stamp) {
            $this->assertRefusedAndUntouched(
                $this->callTool($token, self::TOOL, $this->args($client, $line, ['expected_updated_at' => $stamp->toIso8601String(), 'pricing_mode' => 'volume'])),
                $before, $line, 'changed since you read it',
            );
        }
    }

    /** A3: at most 50 tiers. 51 is refused; 50 is written. */
    public function test_fifty_one_tiers_are_refused_and_fifty_are_accepted(): void
    {
        $tiers = function (int $count): array {
            $list = [];
            for ($i = 1; $i < $count; $i++) {
                $list[] = ['up_to' => $i, 'unit_price' => 144];
            }
            $list[] = ['up_to' => null, 'unit_price' => 96];

            return $list;
        };
        $client = Client::factory()->create();
        $line = $this->line($client);
        $before = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => $tiers(51)])),
            $before, $line, 'pricing_tiers may hold at most 50 tiers.',
        );

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => $tiers(50)])));
        $this->assertTrue($result['success'] ?? false);
        $this->assertCount(50, $result['after']['pricing_tiers']);
        $this->assertCount(50, json_decode((string) $this->stored($line)['pricing_tiers'], true));
    }

    /** A4: the reason is at most 500 characters. 501 is refused; 500 is written whole. */
    public function test_a_reason_of_501_characters_is_refused_and_500_is_accepted(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $before = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume', 'reason' => str_repeat('r', 501)])),
            $before, $line, 'reason must not exceed 500 characters.',
        );

        $this->assertTrue($this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume', 'reason' => str_repeat('r', 500)])))['success'] ?? false);
    }

    /** A5: a price that does not fit the unit_price column (decimal 10,2) is refused, flat or in a tier. */
    public function test_a_price_above_the_column_cap_is_refused(): void
    {
        $client = Client::factory()->create();
        $flat = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 96.00]);
        $before = $this->stored($flat);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $flat, ['unit_price' => 100000000.00])),
            $before, $flat, 'unit_price must be a number >= 0 with at most two decimals.',
        );
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $flat, ['pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => '100000000.00']]])),
            $before, $flat, 'pricing_tiers[1].unit_price must be a number >= 0 with at most two decimals.',
        );

        // The cap itself is accepted.
        $this->assertSame('99999999.99', $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $flat, ['unit_price' => 99999999.99])))['after']['unit_price'] ?? null);
    }

    /** A7: true and false are not prices, at the line or inside a tier. */
    public function test_a_boolean_price_is_refused_at_the_line_and_in_a_tier(): void
    {
        $client = Client::factory()->create();
        $flat = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 96.00]);
        $before = $this->stored($flat);
        $token = $this->token();

        foreach ([true, false] as $bool) {
            $this->assertRefusedAndUntouched(
                $this->callTool($token, self::TOOL, $this->args($client, $flat, ['unit_price' => $bool])),
                $before, $flat, 'unit_price must be a number >= 0 with at most two decimals.',
            );
            $this->assertRefusedAndUntouched(
                $this->callTool($token, self::TOOL, $this->args($client, $flat, ['pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => $bool]]])),
                $before, $flat, 'pricing_tiers[1].unit_price must be a number >= 0 with at most two decimals.',
            );
        }
    }

    /** A10: a free tier and a free flat price are real prices and are written. */
    public function test_a_zero_tier_and_a_zero_flat_price_are_accepted(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();

        $tiered = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [['up_to' => 1, 'unit_price' => 0], ['up_to' => null, 'unit_price' => 96]]])));
        $this->assertTrue($tiered['success'] ?? false);
        $this->assertSame('288.00', $tiered['preview_line_total_after']);

        $flat = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 0, 'expected_updated_at' => $tiered['updated_at']])));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '0.00'], $flat['after'] ?? null);
        $this->assertSame('0.00', $flat['preview_line_total_after']);
    }
}
