<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\Mcp\StaffPsaVendorToolExecutor;
use App\Services\Vendors\VendorService;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The vendor tools over real HTTP against the staff MCP endpoint. */
class PsaVendorToolsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = ['support_email' => 'support@vendor.example', 'support_portal_url' => 'https://portal.vendor.example', 'account_number' => 'EXAMPLE-0001', 'notes' => 'Quote the account number.'];

    private User $actor;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();

        $this->actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $this->actor->id);
        $this->token = McpConfig::rotateStaffToken(allowedTools: StaffPsaVendorToolExecutor::TOOLS, label: 'example-agent');
    }

    private function rpc(string $token, string $method, array $params = []): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->assertOk()->json('result');
    }

    /** @return array<string, mixed> */
    private function ok(string $name, array $arguments = []): array
    {
        $result = $this->rpc($this->token, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertFalse($result['isError'], $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    private function assertRefused(string $needle, string $name, array $arguments, ?string $token = null): void
    {
        $actions = TechnicianActionLog::count();
        $result = $this->rpc($token ?? $this->token, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertTrue($result['isError'], "{$name} was not refused");
        $this->assertStringContainsString($needle, $result['content'][0]['text']);
        $this->assertSame($actions, TechnicianActionLog::count(), 'a refusal must not leave an action row');
    }

    private function vendor(array $data = []): Vendor
    {
        return app(VendorService::class)->createVendor($data + ['name' => 'Example Backup Co.']);
    }

    private function lastAction(): TechnicianActionLog
    {
        return TechnicianActionLog::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, array<string, mixed>> valid arguments for every tool */
    private function validCalls(): array
    {
        $vendor = $this->vendor();
        $contact = app(VendorService::class)->createContact($vendor, ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        [$free, $linked] = Ticket::factory()->count(2)->create()->all();
        app(VendorService::class)->linkTicket($linked, $vendor);

        return [
            'list_vendors' => [],
            'get_vendor' => ['vendor_id' => $vendor->id],
            'create_vendor' => ['name' => 'Example Voice Ltd.'],
            'update_vendor' => ['vendor_id' => $vendor->id, 'name' => 'Renamed'],
            'create_vendor_contact' => ['vendor_id' => $vendor->id, 'name' => 'Riley Example', 'email' => 'riley@vendor.example'],
            'update_vendor_contact' => ['vendor_contact_id' => $contact->id, 'name' => 'Renamed'],
            'link_ticket_vendor' => ['ticket_id' => $free->id, 'vendor_id' => $vendor->id],
            'unlink_ticket_vendor' => ['ticket_id' => $linked->id, 'vendor_id' => $vendor->id],
        ];
    }

    public function test_the_group_is_sensitive_and_covers_every_tool(): void
    {
        $group = McpToolRegistry::groups()['vendors'];
        $this->assertTrue($group['sensitive']);
        $this->assertSame(StaffPsaVendorToolExecutor::TOOLS, array_column($group['tools'], 'name'));

        $tier = collect(McpToolRegistry::integrationGroups()['psa']['tiers'])->firstWhere('key', 'vendors');
        $this->assertTrue($tier['sensitive']);
        $this->assertSame('Vendors: read, manage & link to tickets', $tier['label']);
        $this->assertCount(count(StaffPsaVendorToolExecutor::TOOLS), $tier['tools']);
    }

    public function test_no_grant_and_the_legacy_full_surface_token_are_both_refused(): void
    {
        $calls = $this->validCalls();
        $this->assertSame(StaffPsaVendorToolExecutor::TOOLS, array_keys($calls));
        $links = \DB::table('ticket_vendor')->count();

        foreach ([McpConfig::rotateStaffToken(allowedTools: ['create_ticket'], label: 'other'), McpConfig::rotateStaffToken()] as $token) {
            $listed = array_column($this->rpc($token, 'tools/list')['tools'], 'name');
            $this->assertNotEmpty($listed);
            $this->assertSame([], array_values(array_intersect(StaffPsaVendorToolExecutor::TOOLS, $listed)));
            foreach ($calls as $name => $arguments) {
                $this->assertRefused('not allowed for this token', $name, $arguments, $token);
            }
        }

        $this->assertSame(1, Vendor::count());
        $this->assertSame(1, VendorContact::count());
        $this->assertSame($links, \DB::table('ticket_vendor')->count());
    }

    /** @return array<string, array{0: string}> */
    public static function toolNames(): array
    {
        return array_combine(StaffPsaVendorToolExecutor::TOOLS, array_map(fn (string $name): array => [$name], StaffPsaVendorToolExecutor::TOOLS));
    }

    #[DataProvider('toolNames')]
    public function test_a_token_with_the_other_seven_tools_is_refused(string $name): void
    {
        $others = array_values(array_diff(StaffPsaVendorToolExecutor::TOOLS, [$name]));
        $this->assertCount(7, $others);
        $token = McpConfig::rotateStaffToken(allowedTools: $others, label: 'other-seven');

        $this->assertEqualsCanonicalizing($others, array_intersect(StaffPsaVendorToolExecutor::TOOLS, array_column($this->rpc($token, 'tools/list')['tools'], 'name')));
        $this->assertRefused('not allowed for this token', $name, $this->validCalls()[$name], $token);
    }

    public function test_the_notes_field_warns_against_secrets(): void
    {
        $tools = array_column(StaffPsaVendorToolExecutor::definitions(), null, 'name');
        foreach (['create_vendor', 'update_vendor'] as $name) {
            $this->assertStringContainsString('No passwords or keys here.', $tools[$name]['input_schema']['properties']['notes']['description']);
        }
    }

    public function test_an_explicit_grant_allows_exactly_the_named_tool(): void
    {
        foreach ($this->validCalls() as $name => $arguments) {
            $token = McpConfig::rotateStaffToken(allowedTools: [$name], label: 'one-tool');
            $listed = array_column($this->rpc($token, 'tools/list')['tools'], 'name');
            $this->assertSame([$name], array_values(array_intersect(StaffPsaVendorToolExecutor::TOOLS, $listed)));

            $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
            $this->assertFalse($result['isError'], $name.': '.$result['content'][0]['text']);
        }
    }

    public function test_every_tool_refuses_a_client_id(): void
    {
        foreach ($this->validCalls() as $name => $arguments) {
            $this->assertRefused("client_id must be omitted for {$name}; vendors are global.", $name, $arguments + ['client_id' => 1]);
            $this->assertRefused("client_id must be omitted for {$name}; vendors are global.", $name, $arguments + ['client_id' => null]);
        }
    }

    public function test_get_vendor_says_which_linked_tickets_it_leaves_out(): void
    {
        $tools = array_column(StaffPsaVendorToolExecutor::definitions(), null, 'name');
        $this->assertStringContainsString('Tickets held for staff verification and deleted tickets are left out of the list and the total.', $tools['get_vendor']['description']);
    }

    public function test_descriptions_do_not_offer_email_sending(): void
    {
        foreach (StaffPsaVendorToolExecutor::definitions() as $tool) {
            $this->assertDoesNotMatchRegularExpression('/\b(send|sends|sending|reply|replies|stage[ds]?)\b/i', json_encode($tool), $tool['name']);
        }
    }

    public function test_list_vendors_filters_and_reports_truncation(): void
    {
        $this->vendor(['what_we_buy' => 'Backup', 'support_email' => 'support@vendor.example']);
        $this->vendor(['name' => 'Example Voice Ltd.', 'what_we_buy' => 'Phone lines']);
        $this->vendor(['name' => 'Old Vendor', 'is_active' => false]);

        $this->assertSame(['Example Backup Co.', 'Example Voice Ltd.'], array_column($this->ok('list_vendors')['vendors'], 'name'));
        $this->assertSame(3, $this->ok('list_vendors', ['include_inactive' => true])['total']);
        $this->assertSame(['Example Voice Ltd.'], array_column($this->ok('list_vendors', ['search' => 'phone'])['vendors'], 'name'));
        $this->assertSame(['Example Voice Ltd.'], array_column($this->ok('list_vendors', ['search' => 'voice'])['vendors'], 'name'));
        $this->assertSame(0, $this->ok('list_vendors', ['search' => '%'])['total']);
        $this->assertSame(0, $this->ok('list_vendors', ['search' => '_'])['total']);
        $this->assertSame(0, $this->ok('list_vendors', ['search' => 'old'])['total']);
        Vendor::where('name', 'Old Vendor')->update(['what_we_buy' => 'Fax']);
        $this->assertSame(0, $this->ok('list_vendors', ['search' => 'fax'])['total']);
        $this->assertRefused('include inactive', 'list_vendors', ['include_inactive' => 'yes']);

        $page = $this->ok('list_vendors', ['limit' => 1]);
        $this->assertSame([1, 2, true], [$page['count'], $page['total'], $page['truncated']]);
    }

    public function test_search_escapes_the_like_wildcards_and_the_escape_character(): void
    {
        // The bound pattern is checked, not the rows: sqlite's LIKE has no default escape character.
        $bound = [];
        DB::listen(function (QueryExecuted $query) use (&$bound): void {
            array_push($bound, ...$query->bindings);
        });

        $this->ok('list_vendors', ['search' => 'a\\b%c_d']);

        $this->assertContains('%a\\\\b\\%c\\_d%', $bound);
    }

    public function test_list_vendors_keeps_the_limit_between_1_and_500(): void
    {
        Vendor::insert(array_map(fn (int $i): array => ['name' => "Example {$i}", 'is_active' => true], range(1, 501)));

        foreach ([[1000, 500], [0, 1], [-5, 1]] as [$limit, $expected]) {
            $page = $this->ok('list_vendors', ['limit' => $limit]);
            $this->assertSame([$expected, 501, true], [$page['count'], $page['total'], $page['truncated']]);
        }
    }

    public function test_an_over_long_search_and_a_limit_that_is_not_a_whole_number_are_refused(): void
    {
        $this->assertSame(0, $this->ok('list_vendors', ['search' => str_repeat('a', 255)])['total']);
        $this->assertRefused('search', 'list_vendors', ['search' => str_repeat('a', 256)]);
        foreach (['ten', 1.5] as $limit) {
            $this->assertRefused('limit', 'list_vendors', ['limit' => $limit]);
        }
    }

    public function test_search_text_does_not_reach_the_audit_log(): void
    {
        $this->ok('list_vendors', ['search' => 'jordan@vendor.example']);

        $call = McpAuditLog::where('tool_name', 'list_vendors')->firstOrFail();
        $this->assertSame(['fields' => ['search']], $call->arguments);
        $this->assertStringNotContainsString('jordan', $call->toJson());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}> arguments, audited arguments, refused */
    public static function listArguments(): array
    {
        return [
            'neither sent' => [[], ['fields' => []], false],
            'both well formed' => [['include_inactive' => true, 'limit' => 5], ['limit' => 5, 'include_inactive' => true, 'fields' => ['include_inactive', 'limit']], false],
            'include_inactive as 1' => [['include_inactive' => 1], ['fields' => ['include_inactive']], false],
            'limit 0' => [['limit' => 0], ['fields' => ['limit']], false],
            'limit that is not a number' => [['limit' => 'abc'], ['fields' => ['limit']], true],
            'limit too long for an integer' => [['limit' => '99999999999999999999'], ['fields' => ['limit']], true],
            'include_inactive that is not a flag' => [['include_inactive' => 'abc'], ['fields' => ['include_inactive']], true],
        ];
    }

    #[DataProvider('listArguments')]
    public function test_list_vendors_audits_which_filters_were_sent_and_only_well_formed_values(array $arguments, array $audited, bool $refused): void
    {
        $this->vendor(['is_active' => false]);
        $result = $this->rpc($this->token, 'tools/call', ['name' => 'list_vendors', 'arguments' => $arguments]);

        $this->assertSame($refused, $result['isError']);
        if (! $refused) {
            $this->assertSame(($arguments['include_inactive'] ?? false) ? 1 : 0, json_decode($result['content'][0]['text'], true)['count']);
        }
        $this->assertSame($audited, McpAuditLog::where('tool_name', 'list_vendors')->firstOrFail()->arguments);
    }

    public function test_get_vendor_returns_contacts_and_linked_tickets_but_not_held_or_deleted_tickets(): void
    {
        $service = app(VendorService::class);
        $vendor = $this->vendor(self::SECRETS + ['relationship_owner_id' => $this->actor->id]);
        $contact = $service->createContact($vendor, ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $service->updateContact($contact, ['is_active' => false]);
        [$first, $second, $held, $deleted] = Ticket::factory()->count(4)->create()->all();
        foreach ([$first, $second, $held, $deleted] as $ticket) {
            $service->linkTicket($ticket, $vendor);
        }
        $held->forceFill(['contact_intake_origin' => true])->save();
        $deleted->delete();

        $result = $this->ok('get_vendor', ['vendor_id' => $vendor->id]);

        $this->assertSame('EXAMPLE-0001', $result['account_number']);
        $this->assertSame('AI Actor', $result['relationship_owner']);
        $this->assertSame([[$contact->id, false]], array_map(fn (array $c): array => [$c['id'], $c['is_active']], $result['contacts']));
        $this->assertSame([$second->id, $first->id], $result['linked_ticket_ids']);
        $this->assertSame(2, $result['linked_tickets_total']);
        $this->assertRefused('Vendor not found', 'get_vendor', ['vendor_id' => 999999]);
    }

    public function test_vendor_and_contact_writes_leave_audit_rows_without_values(): void
    {
        $vendorId = $this->ok('create_vendor', ['name' => 'Example Backup Co.'] + self::SECRETS)['vendor_id'];
        $this->assertDatabaseHas('vendors', ['id' => $vendorId] + self::SECRETS);
        $log = $this->lastAction();
        $this->assertSame(['create_vendor', 'executed', $this->actor->id, null, null], [$log->action_type, $log->result_status, (int) $log->actor_id, $log->ticket_id, $log->client_id]);
        $this->assertSame('mcp-staff:example-agent', $log->actor_label);
        $this->assertSame("[vendor#{$vendorId}] Vendor created. Fields: name, support_email, support_portal_url, account_number, notes.", $log->summary);

        $this->ok('update_vendor', ['vendor_id' => $vendorId, 'account_number' => 'EXAMPLE-0002', 'is_active' => false]);
        $this->assertDatabaseHas('vendors', ['id' => $vendorId, 'account_number' => 'EXAMPLE-0002', 'is_active' => false]);
        $this->assertSame("[vendor#{$vendorId}] Vendor updated. Fields: account_number, is_active. Deactivated.", $this->lastAction()->summary);

        $contactId = $this->ok('create_vendor_contact', ['vendor_id' => $vendorId, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'phone' => '555-0142'])['vendor_contact_id'];
        $this->assertDatabaseHas('vendor_contacts', ['id' => $contactId, 'vendor_id' => $vendorId, 'phone' => '555-0142']);
        $this->assertSame("[vendor#{$vendorId}] Contact {$contactId} created. Fields: name, email, phone.", $this->lastAction()->summary);

        $this->ok('update_vendor_contact', ['vendor_contact_id' => $contactId, 'phone' => '555-0143', 'is_active' => false]);
        $this->assertSame("[vendor#{$vendorId}] Contact {$contactId} updated. Fields: phone, is_active. Deactivated.", $this->lastAction()->summary);
        $this->ok('update_vendor_contact', ['vendor_contact_id' => $contactId, 'is_active' => true]);
        $this->assertTrue(VendorContact::find($contactId)->is_active);
        $this->assertSame("[vendor#{$vendorId}] Contact {$contactId} updated. Fields: is_active. Reactivated.", $this->lastAction()->summary);

        $this->assertSame(5, TechnicianActionLog::count());
        $this->assertNoValuesInAudit();
        $arguments = McpAuditLog::where('tool_name', 'update_vendor')->firstOrFail()->arguments;
        $this->assertEquals(['vendor_id' => $vendorId, 'is_active' => false, 'fields' => ['account_number', 'is_active']], $arguments);
    }

    public function test_a_create_audit_row_lists_only_the_fields_saved(): void
    {
        $vendorId = $this->ok('create_vendor', ['name' => 'Example Backup Co.', 'support_email' => null, 'notes' => '  ', 'account_number' => 'EXAMPLE-0001'])['vendor_id'];
        $this->assertSame("[vendor#{$vendorId}] Vendor created. Fields: name, account_number.", $this->lastAction()->summary);

        $contactId = $this->ok('create_vendor_contact', ['vendor_id' => $vendorId, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'phone' => null, 'role' => ''])['vendor_contact_id'];
        $this->assertSame("[vendor#{$vendorId}] Contact {$contactId} created. Fields: name, email.", $this->lastAction()->summary);
    }

    public function test_an_update_that_changes_nothing_says_so_and_leaves_no_action_row(): void
    {
        $vendor = $this->vendor(self::SECRETS);
        $contact = app(VendorService::class)->createContact($vendor, ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);

        $results = [
            $this->ok('update_vendor', ['vendor_id' => $vendor->id, 'name' => 'Example Backup Co.', 'is_active' => true]),
            $this->ok('update_vendor_contact', ['vendor_contact_id' => $contact->id, 'email' => 'Jordan@Vendor.Example']),
        ];

        foreach ($results as $result) {
            $this->assertSame('Nothing was changed; the record already had these values.', $result['message']);
        }
        $this->assertSame(0, TechnicianActionLog::count());
        $this->assertSame('Vendor updated.', $this->ok('update_vendor', ['vendor_id' => $vendor->id, 'name' => 'Renamed'])['message']);
        $this->assertSame('Vendor contact updated.', $this->ok('update_vendor_contact', ['vendor_contact_id' => $contact->id, 'name' => 'Renamed'])['message']);
        $this->assertSame(2, TechnicianActionLog::count());
    }

    public function test_an_id_that_is_not_plain_digits_is_refused_and_a_digit_string_is_audited(): void
    {
        $vendor = $this->vendor();
        foreach (['+'.$vendor->id, '0'.$vendor->id, $vendor->id.'.0', '99999999999999999999'] as $id) {
            $this->assertRefused('vendor_id is required', 'update_vendor', ['vendor_id' => $id, 'name' => 'Other']);
        }
        // Called directly: over HTTP the framework trims the string before any tool sees it.
        $this->assertSame(['error' => 'vendor_id is required'], app(StaffPsaVendorToolExecutor::class)->execute('get_vendor', ['vendor_id' => " {$vendor->id} "], 'example'));
        $this->assertSame(['error' => 'vendor_id is required'], app(StaffPsaVendorToolExecutor::class)->execute('get_vendor', ['vendor_id' => "{$vendor->id}\n"], 'example'));
        $this->assertSame('Example Backup Co.', $vendor->fresh()->name);

        foreach ([(string) $vendor->id, " {$vendor->id} "] as $id) {
            $this->ok('get_vendor', ['vendor_id' => $id]);
            $this->assertSame($vendor->id, McpAuditLog::where('tool_name', 'get_vendor')->latest('id')->firstOrFail()->arguments['vendor_id']);
        }
    }

    public function test_refused_calls_do_not_leak_values_into_the_audit_log(): void
    {
        Person::create(['client_id' => Client::factory()->create()->id, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'jordan@vendor.example', 'is_active' => true]);
        $vendor = $this->vendor();

        $this->assertRefused("This address belongs to a person in People. A vendor address must be the vendor's own. If it really is the vendor's, remove it from that person first.", 'create_vendor', ['name' => 'Other', 'support_email' => 'jordan@vendor.example'] + self::SECRETS);
        $this->assertRefused("This address belongs to a person in People. A vendor address must be the vendor's own. If it really is the vendor's, remove it from that person first.", 'create_vendor_contact', ['vendor_id' => $vendor->id, 'name' => 'Jordan', 'email' => 'jordan@vendor.example', 'phone' => '555-0142']);
        $this->assertRefused('not allowed', 'create_vendor', ['name' => 'Other'] + self::SECRETS, McpConfig::rotateStaffToken());
        $this->assertSame([1, 0], [Vendor::count(), VendorContact::count()]);
        $this->assertNoValuesInAudit();
    }

    public function test_the_tools_refuse_a_non_ascii_or_coded_address(): void
    {
        $vendor = $this->vendor(['support_email' => 'support@vendor.example']);
        $contact = app(VendorService::class)->createContact($vendor, ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $refusal = "A vendor address can use only unaccented English letters, digits and ordinary keyboard symbols, and no domain part can start with xn--. Check for an accent, a curly quote or a hidden character picked up when copying, and correct it if it is a copying mistake. If the vendor's real address is written that way, do not change it to fit. Say so on the ticket, and an administrator will email the vendor directly.";
        $before = [Vendor::all()->toArray(), VendorContact::all()->toArray()];

        foreach ([
            'josé@vendor.example', "o\u{2019}example@vendor.example", "jordan\u{FF20}vendor.example", "jordan@ven\u{200B}dor.example",
            'jordan@xn--bcher-kva.example', 'jordan@a.help.xn--bcher-kva.example',
        ] as $address) {
            foreach ([
                'create_vendor' => ['name' => 'Other', 'support_email' => $address],
                'update_vendor' => ['vendor_id' => $vendor->id, 'name' => 'Other', 'support_email' => $address],
                'create_vendor_contact' => ['vendor_id' => $vendor->id, 'name' => 'Other', 'email' => $address],
                'update_vendor_contact' => ['vendor_contact_id' => $contact->id, 'name' => 'Other', 'email' => $address],
            ] as $name => $arguments) {
                $result = $this->rpc($this->token, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
                $this->assertTrue($result['isError'], "{$name} was not refused");
                $this->assertSame($refusal, json_decode($result['content'][0]['text'], true)['error'] ?? $result['content'][0]['text'], $name);
            }
        }

        $this->assertSame($before, [Vendor::all()->toArray(), VendorContact::all()->toArray()]);
        $this->assertSame(0, TechnicianActionLog::count());
    }

    public function test_the_tools_keep_the_email_rules_message_for_a_keyboard_symbol_it_refuses_and_save_a_digit(): void
    {
        $vendor = $this->vendor();
        foreach (['create_vendor' => ['support_email', 'support email', []], 'create_vendor_contact' => ['email', 'email', ['vendor_id' => $vendor->id]]] as $name => [$field, $label, $arguments]) {
            $arguments += ['name' => 'Other'];
            $result = $this->rpc($this->token, 'tools/call', ['name' => $name, 'arguments' => $arguments + [$field => 'jordan,riley@vendor.example']]);
            $this->assertTrue($result['isError'], "{$name} was not refused");
            $this->assertSame(['error' => "The {$label} field must be a valid email address."], json_decode($result['content'][0]['text'], true));

            $this->ok($name, $arguments + [$field => 'support2@vendor1.example']);
            // Removed again, because the next tool saves the same address on another vendor.
            $this->assertSame(1, ($field === 'email' ? VendorContact::query() : Vendor::query())->where($field, 'support2@vendor1.example')->delete());
        }
    }

    public function test_a_database_error_does_not_leak_bound_values(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
            $logged[] = $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES);
        });
        $this->mock(VendorService::class)->shouldReceive('createVendor')
            ->andThrow(new QueryException('testing', 'insert into vendors values (?)', ['support@vendor.example'], new \Exception('example')));

        $this->assertRefused('A database error stopped this call', 'create_vendor', ['name' => 'Other'] + self::SECRETS);
        $this->assertNoValuesInAudit();
        $this->assertStringContainsString('[Vendors] Vendor tool database error', implode("\n", $logged));
        $this->assertStringNotContainsString('support@vendor.example', implode("\n", $logged));
    }

    public function test_a_deadlock_inside_a_nested_save_does_not_leak_bound_values(): void
    {
        $vendor = $this->ok('create_vendor', ['name' => 'Example Backup Co.'])['vendor_id'];
        $deadlock = new class('Deadlock found when trying to get lock') extends \PDOException
        {
            protected $code = '40001';
        };
        VendorContact::creating(fn () => throw new QueryException('testing', 'insert into vendor_contacts values (?, ?)', ['jordan@vendor.example', '555-0142'], $deadlock));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
            $logged[$entry->message] = $entry->context;
        });

        $this->assertRefused('A database error stopped this call', 'create_vendor_contact', ['vendor_id' => $vendor, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'phone' => '555-0142']);
        $this->assertNoValuesInAudit();
        $this->assertSame(['tool' => 'create_vendor_contact', 'sqlstate' => '40001'], $logged['[Vendors] Vendor tool database error']);
    }

    public function test_malformed_ids_and_flags_and_values_read_back_do_not_reach_the_audit_log(): void
    {
        $vendorId = $this->ok('create_vendor', ['name' => 'Example Backup Co.'] + self::SECRETS)['vendor_id'];
        $this->ok('create_vendor_contact', ['vendor_id' => $vendorId, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'phone' => '555-0142']);

        $this->assertSame('EXAMPLE-0001', $this->ok('get_vendor', ['vendor_id' => $vendorId])['account_number']);
        $this->assertSame('support@vendor.example', $this->ok('list_vendors')['vendors'][0]['support_email']);
        $this->assertRefused('vendor_id is required', 'update_vendor', ['vendor_id' => 'support@vendor.example', 'name' => 'Other']);
        $this->assertRefused('', 'update_vendor', ['vendor_id' => $vendorId, 'is_active' => 'EXAMPLE-0001']);

        $this->assertNoValuesInAudit();
    }

    public function test_a_contacts_active_flag_must_be_true_or_false(): void
    {
        $contact = app(VendorService::class)->createContact($this->vendor(), ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $contact->update(['is_active' => false]);

        $this->assertRefused('The is active field must be true or false.', 'update_vendor_contact', ['vendor_contact_id' => $contact->id, 'is_active' => 'abc']);
        $this->assertFalse($contact->fresh()->is_active);
    }

    /**
     * All-digit values: the audit row keeps a record id only when it is a positive integer, so
     * only digits would get through if account_number or phone were added to that list.
     */
    public function test_audit_rows_keep_every_record_id_but_not_an_all_digit_account_number_or_phone(): void
    {
        $vendorId = $this->ok('create_vendor', ['name' => 'Example Backup Co.', 'account_number' => '40012345', 'relationship_owner_id' => $this->actor->id])['vendor_id'];
        $contactId = $this->ok('create_vendor_contact', ['vendor_id' => $vendorId, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'phone' => '5550142'])['vendor_contact_id'];
        $this->ok('update_vendor_contact', ['vendor_contact_id' => $contactId, 'phone' => '5550143']);
        $ticketId = Ticket::factory()->create()->id;
        $this->ok('link_ticket_vendor', ['ticket_id' => $ticketId, 'vendor_id' => $vendorId]);

        foreach ([
            'create_vendor' => ['relationship_owner_id' => $this->actor->id, 'fields' => ['name', 'account_number', 'relationship_owner_id']],
            'create_vendor_contact' => ['vendor_id' => $vendorId, 'fields' => ['name', 'email', 'phone']],
            'update_vendor_contact' => ['vendor_contact_id' => $contactId, 'fields' => ['phone']],
            'link_ticket_vendor' => ['ticket_id' => $ticketId, 'vendor_id' => $vendorId, 'fields' => []],
        ] as $tool => $expected) {
            $this->assertEquals($expected, McpAuditLog::where('tool_name', $tool)->sole()->arguments, $tool);
        }
    }

    public function test_get_vendor_lists_at_most_200_linked_tickets(): void
    {
        $vendor = $this->vendor();
        $clientId = Client::factory()->create()->id;
        $vendor->tickets()->attach(Ticket::factory()->count(201)->create(['client_id' => $clientId])->modelKeys());

        $result = $this->ok('get_vendor', ['vendor_id' => $vendor->id]);
        $this->assertSame([200, 201], [count($result['linked_ticket_ids']), $result['linked_tickets_total']]);
    }

    private function assertNoValuesInAudit(): void
    {
        $logged = McpAuditLog::where('method', 'tools/call')->get()->toJson(JSON_UNESCAPED_SLASHES).TechnicianActionLog::all()->toJson(JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('create_vendor', $logged);
        foreach ([...array_values(self::SECRETS), 'EXAMPLE-0002', 'jordan@vendor.example', '555-0142', '555-0143'] as $value) {
            $this->assertStringNotContainsString($value, $logged);
        }
    }

    public function test_bad_arguments_are_refused(): void
    {
        $vendor = $this->vendor();
        $this->assertRefused('name', 'create_vendor', []);
        $this->assertRefused('Unsupported MCP argument(s): is_active', 'create_vendor', ['name' => 'Other', 'is_active' => false]);
        $this->assertRefused('Send at least one field', 'update_vendor', ['vendor_id' => $vendor->id]);
        $contact = app(VendorService::class)->createContact($vendor, ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $this->assertRefused('Send at least one field', 'update_vendor_contact', ['vendor_contact_id' => $contact->id]);
        $this->assertRefused('vendor_id is required', 'update_vendor', ['vendor_id' => 'x', 'name' => 'Other']);
        $this->assertRefused('vendor_id is required', 'update_vendor', ['vendor_id' => true, 'name' => 'Other']);
        $this->assertRefused('URL', 'update_vendor', ['vendor_id' => $vendor->id, 'support_portal_url' => 'ftp://vendor.example']);
        $this->assertRefused('Vendor not found', 'create_vendor_contact', ['vendor_id' => 999999, 'name' => 'A', 'email' => 'a@vendor.example']);
        $this->assertRefused('Vendor contact not found', 'update_vendor_contact', ['vendor_contact_id' => 999999, 'name' => 'A']);
        $this->assertSame('Example Backup Co.', $vendor->fresh()->name);
    }

    public function test_link_and_unlink_record_the_agent_and_the_ticket(): void
    {
        $ticket = Ticket::factory()->create();
        $vendor = $this->vendor();
        $arguments = ['ticket_id' => $ticket->id, 'vendor_id' => $vendor->id];

        $this->assertFalse($this->ok('link_ticket_vendor', $arguments)['already_linked']);
        $this->assertDatabaseHas('ticket_vendor', $arguments + ['linked_by_user_id' => null, 'linked_by_label' => 'mcp-staff:example-agent']);
        $log = $this->lastAction();
        $this->assertSame(['link_ticket_vendor', $ticket->id, $ticket->client_id], [$log->action_type, (int) $log->ticket_id, (int) $log->client_id]);
        $call = McpAuditLog::where('tool_name', 'link_ticket_vendor')->firstOrFail();
        $this->assertSame([$ticket->id, $log->id], [(int) $call->ticket_id, (int) $call->action_log_id]);

        $this->assertTrue($this->ok('link_ticket_vendor', $arguments)['already_linked']);
        // No action row this time, so the ticket on the audit row comes from the check of the ticket itself.
        $call = McpAuditLog::where('tool_name', 'link_ticket_vendor')->latest('id')->firstOrFail();
        $this->assertSame([$ticket->id, $ticket->client_id, null], [(int) $call->ticket_id, (int) $call->client_id, $call->action_log_id]);
        $this->assertSame(1, TechnicianActionLog::count());

        $this->ok('unlink_ticket_vendor', $arguments);
        $this->assertDatabaseCount('ticket_vendor', 0);
        $log = $this->lastAction();
        $this->assertSame(['unlink_ticket_vendor', $ticket->id, $ticket->client_id], [$log->action_type, (int) $log->ticket_id, (int) $log->client_id]);
        $this->assertRefused('not linked to this ticket', 'unlink_ticket_vendor', $arguments);
    }

    public function test_an_inactive_vendor_is_not_linked(): void
    {
        $vendor = $this->vendor(['is_active' => false]);
        $this->assertRefused('vendor is inactive', 'link_ticket_vendor', ['ticket_id' => Ticket::factory()->create()->id, 'vendor_id' => $vendor->id]);
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_a_merged_ticket_is_not_linked_but_can_be_unlinked(): void
    {
        $vendor = $this->vendor();
        [$surviving, $merged] = Ticket::factory()->count(2)->create()->all();
        $arguments = ['ticket_id' => $merged->id, 'vendor_id' => $vendor->id];
        $merged->forceFill(['parent_ticket_id' => $surviving->id])->save();

        $this->assertRefused("This ticket was merged into ticket {$surviving->id}", 'link_ticket_vendor', $arguments);
        $this->assertDatabaseCount('ticket_vendor', 0);
        $this->assertSame(0, TechnicianActionLog::count());

        $merged->vendors()->attach($vendor->id);
        $this->ok('unlink_ticket_vendor', $arguments);
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_ticket_tools_refuse_held_clientless_and_missing_tickets(): void
    {
        $vendor = $this->vendor();
        [$held, $clientless, $deleted] = Ticket::factory()->count(3)->create()->all();
        foreach ([$held, $clientless, $deleted] as $ticket) {
            app(VendorService::class)->linkTicket($ticket, $vendor);
        }
        $held->forceFill(['contact_intake_origin' => true])->save();
        $clientless->forceFill(['client_id' => null])->save();
        $deleted->delete();

        foreach (['link_ticket_vendor', 'unlink_ticket_vendor'] as $tool) {
            $this->assertRefused('unverified web-form intake held for staff verification', $tool, ['ticket_id' => $held->id, 'vendor_id' => $vendor->id]);
            $this->assertRefused('is not linked to a client', $tool, ['ticket_id' => $clientless->id, 'vendor_id' => $vendor->id]);
            $this->assertRefused('must resolve to an existing ticket', $tool, ['ticket_id' => $deleted->id, 'vendor_id' => $vendor->id]);
        }
        $this->assertDatabaseCount('ticket_vendor', 3);
    }

    public function test_the_kill_switch_stops_writes_but_not_reads(): void
    {
        $calls = $this->validCalls();
        Setting::setValue('technician_kill_switch', '1');

        foreach ($calls as $name => $arguments) {
            in_array($name, ['list_vendors', 'get_vendor'], true)
                ? $this->ok($name, $arguments)
                : $this->assertRefused('Technician kill-switch engaged; vendor write refused. Nothing was changed.', $name, $arguments);
        }
    }

    public function test_a_write_is_rolled_back_when_its_audit_row_cannot_be_written(): void
    {
        TechnicianActionLog::creating(fn () => throw new \RuntimeException('example audit failure'));

        $this->assertRefused('example audit failure', 'create_vendor', ['name' => 'Other']);
        $this->assertSame(0, Vendor::count());
    }
}
