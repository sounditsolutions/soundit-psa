<?php

namespace Tests\Feature\Mcp;

use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\Mcp\ListTicketStatusesTool;
use App\Services\Mcp\PortalMcpToolDefinitions;
use App\Services\Teams\TeamsReadOnlyToolset;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use App\Support\McpToolSurface;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb: one definitions source; the parameter descriptions equal what
 * list_ticket_statuses returns; the portal and Teams surfaces are unchanged; the portal
 * "pending client" notice for a status change riding a client communication is decided
 * in ONE place. Synthetic data only.
 */
class RequiredTicketStatusSurfaceTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
    }

    /** @return array<string, array<string, mixed>> every staff + web Assistant definition, by surface:name */
    private function definitionsWithStatus(): array
    {
        $out = [];
        foreach (array_merge(McpToolSurface::liveGeneralToolDefinitions(), McpToolSurface::liveClientScopedToolDefinitions()) as $tool) {
            if (in_array($tool['name'], RequiredTicketStatus::VERBS, true)) {
                $out['staff:'.$tool['name']] = $tool;
            }
        }
        foreach (AssistantToolDefinitions::getTools(true) as $tool) {
            if (in_array($tool['name'], AssistantToolDefinitions::WRITE_TOOLS, true)) {
                $out['assistant:'.$tool['name']] = $tool;
            }
        }

        return $out;
    }

    public function test_every_write_verb_requires_status_with_the_four_choosable_values(): void
    {
        $defs = $this->definitionsWithStatus();
        foreach (RequiredTicketStatus::VERBS as $verb) {
            $this->assertArrayHasKey('staff:'.$verb, $defs, "{$verb} must be on the staff surface");
        }
        $this->assertArrayHasKey('assistant:add_ticket_note', $defs);
        $this->assertArrayHasKey('assistant:create_ticket', $defs);

        foreach ($defs as $key => $tool) {
            $schema = $tool['input_schema'];
            $this->assertContains('status', $schema['required'], "{$key} must require status");
            // The creating verbs take the four working statuses only; the others also accept
            // resolved/closed, which the server admits only as "no change" on a ticket already in them.
            $creates = in_array($tool['name'], RequiredTicketStatus::CREATING_VERBS, true);
            $this->assertSame(
                $creates ? ['new', 'in_progress', 'pending_client', 'pending_third_party'] : ['new', 'in_progress', 'pending_client', 'pending_third_party', 'resolved', 'closed'],
                $schema['properties']['status']['enum'],
                $key,
            );
        }
    }

    public function test_the_parameter_descriptions_equal_list_ticket_statuses(): void
    {
        $token = McpConfig::rotateStaffToken(allowedTools: ['list_ticket_statuses'], label: 'synthetic-reader');
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_ticket_statuses', 'arguments' => []],
        ]);
        $listed = $this->toolResult($response);

        $this->assertSame(array_map(fn (TicketStatus $s) => $s->value, TicketStatus::cases()), array_column($listed['statuses'], 'value'));
        $byValue = array_column($listed['statuses'], null, 'value');
        foreach (['resolved', 'closed'] as $terminal) {
            $this->assertSame('close_ticket', $byValue[$terminal]['set_only_by']);
        }
        foreach (['new', 'in_progress', 'pending_client', 'pending_third_party'] as $open) {
            $this->assertNull($byValue[$open]['set_only_by']);
        }
        $this->assertSame(['in_progress', 'resolved', 'closed'], $byValue['pending_client']['allowed_transitions']);

        // Each verb's parameter description carries, for each choosable status, exactly the
        // definition list_ticket_statuses returns: one source, so the two cannot drift.
        foreach ($this->definitionsWithStatus() as $key => $tool) {
            $description = $tool['input_schema']['properties']['status']['description'];
            $this->assertSame(RequiredTicketStatus::parameterDescription(), $description, $key);
            foreach (RequiredTicketStatus::values() as $value) {
                $this->assertStringContainsString(
                    $value.' ('.$byValue[$value]['label'].'): '.$byValue[$value]['definition'],
                    $description,
                    "{$key}: the {$value} definition must equal list_ticket_statuses",
                );
            }
        }
    }

    public function test_waiting_on_a_person_on_our_side_is_in_progress_plus_assign_ticket(): void
    {
        $definition = TicketStatus::InProgress->definition();
        $this->assertStringContainsString('waiting on someone on our side', $definition);
        $this->assertStringContainsString('use in_progress and assign_ticket to them', $definition);
        $this->assertStringContainsString('in_progress plus assign_ticket', ListTicketStatusesTool::definition()['description']);
        // The terminal rule is one sentence, from one source, in both places.
        $this->assertStringContainsString(RequiredTicketStatus::TERMINAL_SENTENCE, ListTicketStatusesTool::definition()['description']);
        $this->assertSame(RequiredTicketStatus::TERMINAL_SENTENCE, (new ListTicketStatusesTool)->execute()['terminal_rule']);
        foreach ($this->definitionsWithStatus() as $key => $tool) {
            $this->assertStringContainsString('use in_progress and assign_ticket to them', $tool['input_schema']['properties']['status']['description'], $key);
            $this->assertStringContainsString(RequiredTicketStatus::TERMINAL_SENTENCE, $tool['input_schema']['properties']['status']['description'], $key);
        }
    }

    public function test_list_ticket_statuses_is_a_registered_read_and_explicit_grant_only(): void
    {
        $this->assertContains('list_ticket_statuses', array_column(McpToolRegistry::psaReadTools(), 'name'));
        $this->assertContains('list_ticket_statuses', array_column(McpToolRegistry::groups()['psa_read']['tools'], 'name'));
        $this->assertNotContains('list_ticket_statuses', RequiredTicketStatus::VERBS);

        $legacy = McpConfig::rotateStaffToken();
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$legacy])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => [],
        ]);
        $this->assertNotContains('list_ticket_statuses', array_column($response->json('result.tools') ?? [], 'name'));
    }

    /** @return array<string, array{0: string}> */
    public static function portalVerbs(): array
    {
        return ['create_ticket' => ['create_ticket'], 'add_my_ticket_reply' => ['add_my_ticket_reply']];
    }

    #[DataProvider('portalVerbs')]
    public function test_the_portal_mcp_verbs_carry_no_status_parameter(string $verb): void
    {
        $tool = collect(PortalMcpToolDefinitions::tools())->firstWhere('name', $verb);

        $this->assertNotNull($tool, "{$verb} must exist on the portal MCP");
        $this->assertArrayNotHasKey('status', (array) $tool['input_schema']['properties']);
        $this->assertNotContains('status', $tool['input_schema']['required'] ?? []);
    }

    public function test_the_teams_read_only_toolset_exposes_no_write(): void
    {
        $surface = TeamsReadOnlyToolset::forTurn($this->actor->id);
        $names = array_column($surface->tools(), 'name');

        $this->assertNotEmpty($names);
        foreach (array_merge(AssistantToolDefinitions::WRITE_TOOLS, RequiredTicketStatus::VERBS) as $write) {
            $this->assertNotContains($write, $names, "Teams must not publish {$write}");
            $this->assertFalse($surface->allows($write), "Teams must not run {$write}");
        }
        $this->assertSame([], array_values(array_diff($names, AssistantToolExecutor::readTools())), 'every Teams tool is a read');
    }

    public function test_the_definitions_have_one_source(): void
    {
        foreach (TicketStatus::cases() as $status) {
            $row = collect(RequiredTicketStatus::catalog())->firstWhere('value', $status->value);
            $this->assertSame($status->definition(), $row['definition']);
            $this->assertSame($status->label(), $row['label']);
        }
        $this->assertSame((new ListTicketStatusesTool)->execute()['statuses'], RequiredTicketStatus::catalog());
    }

    /** @return array<string, array{0: string}> */
    public static function clientCommunicationVerbs(): array
    {
        return ['send_email' => ['send_email'], 'write_public_note' => ['write_public_note']];
    }

    #[DataProvider('clientCommunicationVerbs')]
    public function test_the_notice_seam_on_sends_the_portal_pending_client_notice(string $verb): void
    {
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
        $this->assertTrue(RequiredTicketStatus::portalNoticeWhenRidingClientCommunication(), 'today: the notice is sent');
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        Bus::assertDispatched(SendPortalNotification::class, fn (SendPortalNotification $job): bool => self::portalEvent($job) === 'status_pending_client');
    }

    #[DataProvider('clientCommunicationVerbs')]
    public function test_the_notice_seam_off_suppresses_only_that_notice(string $verb): void
    {
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
        config(['tickets.portal_notice_when_status_rides_client_communication' => false]);
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status still moves');
        Bus::assertNotDispatched(SendPortalNotification::class, fn (SendPortalNotification $job): bool => self::portalEvent($job) === 'status_pending_client');
    }

    /** @return array<string, array{0: bool}> */
    public static function noticeWays(): array
    {
        return ['on' => [true], 'off' => [false]];
    }

    #[DataProvider('noticeWays')]
    public function test_the_notice_seam_governs_an_approved_staged_run_too(bool $on): void
    {
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
        config(['tickets.portal_notice_when_status_rides_client_communication' => $on]);
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->toolResult($this->callTool('stage_email', $this->argsFor('stage_email', $ticket) + ['status' => 'pending_client']));
        $run = \App\Models\TechnicianRun::where('ticket_id', $ticket->id)->sole();

        $result = app(\App\Services\Technician\TechnicianApprovalService::class)->approveStagedEmail($run, 'Synthetic.', $this->actor->id);

        $this->assertSame('sent', $result->status, (string) $result->message);
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $notice = fn (SendPortalNotification $job): bool => self::portalEvent($job) === 'status_pending_client';
        $on ? Bus::assertDispatched(SendPortalNotification::class, $notice) : Bus::assertNotDispatched(SendPortalNotification::class, $notice);
    }

    public function test_the_notice_seam_does_not_touch_set_ticket_status(): void
    {
        Bus::fake([SendPortalNotification::class]);
        config(['tickets.portal_notice_when_status_rides_client_communication' => false]);
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool('set_ticket_status', ['ticket_id' => $ticket->id, 'status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        Bus::assertDispatched(SendPortalNotification::class, fn (SendPortalNotification $job): bool => self::portalEvent($job) === 'status_pending_client');
    }

    public function test_set_ticket_status_keeps_its_same_status_refusal(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool('set_ticket_status', ['ticket_id' => $ticket->id, 'status' => 'in_progress']));

        $this->assertSame('Cannot transition from In Progress to In Progress.', $result['error'] ?? null);
    }

    private static function portalEvent(SendPortalNotification $job): string
    {
        return (string) (new \ReflectionProperty($job, 'eventType'))->getValue($job);
    }
}
