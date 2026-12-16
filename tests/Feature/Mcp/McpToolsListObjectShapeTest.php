<?php

namespace Tests\Feature\Mcp;

use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Chet\ChetDataSurfaceTools;
use App\Services\Chet\OperatorBridgeTools;
use App\Services\Mcp\StaffCarbonHardwareTools;
use App\Services\Triage\TriageToolDefinitions;
use App\Support\McpConfig;
use App\Support\McpInputSchema;
use App\Support\McpToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The MCP spec requires every tool's inputSchema, and every properties map in
 * it, to be a JSON object. A strict client refuses the whole server when one
 * entry publishes `"properties": []`, so this reads the RAW tools/list JSON
 * (not json_decode(..., true), which hides the difference) for a token holding
 * every registry tool.
 */
class McpToolsListObjectShapeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        Http::preventStrayRequests();
        Setting::setEncrypted('mesh_api_key', 'k');
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
    }

    public function test_every_published_input_schema_and_properties_map_is_a_json_object(): void
    {
        $tools = $this->listedTools(McpToolRegistry::allToolNames());

        $names = array_map(static fn (object $t): string => (string) $t->name, $tools);
        $this->assertContains('mesh_list_customers', $names, 'the clientless no-argument Mesh verb must be on the list this test reads');

        $bad = [];
        foreach ($tools as $tool) {
            $this->collectNonObjects($tool->inputSchema ?? null, (string) $tool->name.':inputSchema', $bad, true);
        }

        $this->assertSame([], $bad, 'non-object schema nodes in tools/list');
    }

    /**
     * tools/list only carries tools that are live, so the test above cannot
     * see a definition whose integration is off here. This walks every
     * registry definition, live or not, through the same step tools/list
     * applies, and first proves it found a definition for every registry name.
     */
    public function test_every_registry_definition_live_or_not_is_object_shaped_once_published(): void
    {
        $definitions = [];
        foreach ($this->registrySources() as $tool) {
            if (is_array($tool) && isset($tool['name'])) {
                $definitions[(string) $tool['name']] = $tool;
            }
        }

        $missing = array_values(array_diff(McpToolRegistry::allToolNames(), array_keys($definitions)));
        $this->assertSame([], $missing, 'registry names with no definition walked here');

        $bad = [];
        foreach ($definitions as $name => $tool) {
            $schema = $tool['input_schema'] ?? $tool['inputSchema'] ?? ['type' => 'object', 'properties' => new \stdClass];
            $published = json_decode(json_encode(McpInputSchema::objectShaped($schema), JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
            $this->collectNonObjects($published, $name.':inputSchema', $bad, true);
        }

        $this->assertSame([], $bad, 'non-object schema nodes after the tools/list step');
    }

    public function test_the_clientless_mesh_list_publishes_an_empty_object_with_no_required_names(): void
    {
        $schema = $this->listedTool('mesh_list_customers')->inputSchema;

        $this->assertIsObject($schema);
        $this->assertSame('object', $schema->type);
        $this->assertIsObject($schema->properties);
        $this->assertSame([], get_object_vars($schema->properties), 'no client_id or other property is added');
        $this->assertSame([], $schema->required ?? []);
    }

    public function test_a_tool_with_properties_keeps_them_unchanged(): void
    {
        $schema = $this->listedTool('mesh_map_client')->inputSchema;

        $this->assertIsObject($schema->properties);
        $this->assertSame(
            ['mesh_customer_uuid', 'reason', 'client_id'],
            array_keys(get_object_vars($schema->properties)),
        );
        $this->assertSame(['mesh_customer_uuid', 'reason', 'client_id'], $schema->required);
    }

    /** @return array<int, mixed> */
    private function registrySources(): array
    {
        return array_merge(
            AssistantToolDefinitions::getTools(hasClient: false),
            AssistantToolDefinitions::getTools(hasClient: true),
            [McpToolRegistry::proposeCloseTool(), McpToolRegistry::sendReplyTool(), McpToolRegistry::requestToolTool()],
            [McpToolRegistry::wikiAddFactTool(), McpToolRegistry::wikiCreatePageTool(), McpToolRegistry::wikiUpdatePageTool()],
            ChetDataSurfaceTools::registryGeneralTools(),
            ChetDataSurfaceTools::registryIntegrationTools(),
            TriageToolDefinitions::ninjaTools(),
            TriageToolDefinitions::levelTools(),
            TriageToolDefinitions::meshTools(),
            TriageToolDefinitions::cippTools(),
            McpToolRegistry::dynamicCippReadTools(),
            McpToolRegistry::dynamicCippWriteTools(),
            McpToolRegistry::dynamicCarbonReadTools(),
            McpToolRegistry::dynamicCarbonWriteTools(),
            OperatorBridgeTools::definitions(),
            McpToolRegistry::psaActionTools(),
            McpToolRegistry::psaRecordsTools(),
            McpToolRegistry::psaReadTools(),
            McpToolRegistry::intakeManageTools(),
            McpToolRegistry::taxonomyTools(),
            McpToolRegistry::billingWriteTools(),
            McpToolRegistry::calendarTools(),
            McpToolRegistry::assetWatchTools(),
            McpToolRegistry::hdbReportTools(),
            McpToolRegistry::cippWriteTools(),
            McpToolRegistry::cippAdminTools(),
            McpToolRegistry::tacticalActionTools(),
            McpToolRegistry::tacticalAdminTools(),
            McpToolRegistry::huntressActionTools(),
            McpToolRegistry::meshAdminTools(),
            McpToolRegistry::controldOnboardingTools(),
            McpToolRegistry::prepayInvoiceTools(),
            StaffCarbonHardwareTools::definitions(),
        );
    }

    private function listedTool(string $name): object
    {
        $hits = array_values(array_filter($this->listedTools([$name]), static fn (object $t): bool => $t->name === $name));
        $this->assertCount(1, $hits, $name.' is published once');

        return $hits[0];
    }

    /**
     * @param  array<int, string>  $grants
     * @return array<int, object>
     */
    private function listedTools(array $grants): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: $grants, label: 'shapebot')])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]);
        $response->assertOk();

        $payload = json_decode($response->getContent(), false, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload->result->tools);

        return $payload->result->tools;
    }

    /** @param  array<int, string>  $bad */
    private function collectNonObjects(mixed $node, string $path, array &$bad, bool $mustBeObject): void
    {
        if (is_bool($node) && ! $mustBeObject) {
            return;
        }

        if (! is_object($node)) {
            $bad[] = $path.' is '.json_encode($node);

            return;
        }

        if (property_exists($node, 'properties')) {
            if (! is_object($node->properties)) {
                $bad[] = $path.'.properties is '.json_encode($node->properties);
            } else {
                foreach (get_object_vars($node->properties) as $name => $child) {
                    $this->collectNonObjects($child, $path.'.properties.'.$name, $bad, false);
                }
            }
        }

        if (property_exists($node, 'items') && ! is_array($node->items)) {
            $this->collectNonObjects($node->items, $path.'.items', $bad, false);
        }
    }
}
