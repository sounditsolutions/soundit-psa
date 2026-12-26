<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What the logs keep of the arguments of a script run, and what the device gets. All values are made up. */
class TacticalLoggedScriptArgumentsTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '[REDACTED:credential]';

    private const CODE = 'org-v1-Ab3dEf6hJk9mNp2q';

    private const OBJECT = ['count' => 3, 'note' => '[only the number of entries is kept]'];

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'secret');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
    }

    /** @return array<string, array{string, string, array<int, string>, array<int, string>}> sent, staff audit log, to the device, action log */
    public static function texts(): array
    {
        $m = self::MARK;

        return [
            'space' => ['-Password Synthetic1x', "-Password {$m}", ['-Password', 'Synthetic1x'], ['-Password', $m]],
            'equals' => ['-Password=Synthetic1x', "-{$m}", ['-Password=Synthetic1x'], ["-{$m}"]],
            'colon' => ['-Password:Synthetic1x', "-{$m}", ['-Password:Synthetic1x'], ["-{$m}"]],
            'slash p and colon' => ['/p:Synthetic1x', "/p:{$m}", ['/p:Synthetic1x'], ["/p:{$m}"]],
            'quotes and spaces' => ['-Mode install -Password "Synthetic1x Synthetic2x"', "-Mode install -Password {$m}", ['-Mode', 'install', '-Password', 'Synthetic1x Synthetic2x'], ['-Mode', 'install', '-Password', $m]],
            'Control D code' => ['-Mode install -ControlDOrgCode '.self::CODE, "-Mode install -ControlDOrgCode {$m}", ['-Mode', 'install', '-ControlDOrgCode', self::CODE], ['-Mode', 'install', '-ControlDOrgCode', $m]],
            'ordinary' => ['-Mode install -ExitCode 5 -Path "C:\Program Files"', '-Mode install -ExitCode 5 -Path "C:\Program Files"', ['-Mode', 'install', '-ExitCode', '5', '-Path', 'C:\Program Files'], ['-Mode', 'install', '-ExitCode', '5', '-Path', 'C:\Program Files']],
        ];
    }

    /**
     * @param  array<int, string>  $device
     * @param  array<int, string>  $actionLog
     */
    #[DataProvider('texts')]
    public function test_run_script(string $sent, string $auditLog, array $device, array $actionLog): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('runScript')->once()->with('agent-1', 201, $device, 120)->andReturn(['stdout' => 'done', 'retcode' => 0]);
        $this->app->instance(TacticalClient::class, $tactical);

        $this->assertFalse($this->callTool('tactical_run_script', ['args' => $sent]));

        $this->assertSame($auditLog, $this->audited('tactical_run_script')['args']);
        $this->assertSame($actionLog, TacticalActionLog::query()->sole()->params['args']);
    }

    /**
     * @param  array<int, string>  $device
     * @param  array<int, string>  $actionLog
     */
    #[DataProvider('texts')]
    public function test_stage_script(string $sent, string $auditLog, array $device, array $actionLog): void
    {
        $this->nothingIsSent();

        $this->assertFalse($this->callTool('tactical_stage_script', ['args' => $sent]));

        $this->assertSame($auditLog, $this->audited('tactical_stage_script')['args']);
        $meta = TechnicianRun::query()->sole()->proposed_meta;
        $this->assertSame($auditLog, $meta['redacted_params']['args']);
        // The held payload keeps what was sent.
        $payload = json_decode(decrypt($meta['encrypted_payload'], false), true);
        $this->assertSame($sent, $payload['params']['args']);
    }

    /** @return array<string, array{string, string}> */
    public static function toolsAndFields(): array
    {
        return [
            'run, args' => ['tactical_run_script', 'args'],
            'run, script_args' => ['tactical_run_script', 'script_args'],
            'stage, args' => ['tactical_stage_script', 'args'],
            'stage, script_args' => ['tactical_stage_script', 'script_args'],
        ];
    }

    #[DataProvider('toolsAndFields')]
    public function test_an_object_is_logged_as_its_count(string $tool, string $field): void
    {
        $this->clientThatMayBeCalled();

        $this->callTool($tool, [$field => ['a' => '-Password', 'b' => 'Synthetic1x', 'c' => 'install']]);

        $this->assertSame(self::OBJECT, $this->audited($tool)[$field]);
    }

    #[DataProvider('toolsAndFields')]
    public function test_a_list_is_logged_without_the_value_behind_a_flag_and_with_the_count_of_an_object(string $tool, string $field): void
    {
        $this->clientThatMayBeCalled();

        $this->callTool($tool, [$field => ['-Mode', 'install', '-ControlDOrgCode', self::CODE, ['a' => '-Password', 'b' => 'Synthetic1x', 'c' => 'install']]]);

        $this->assertSame(['-Mode', 'install', '-ControlDOrgCode', self::MARK, self::OBJECT], $this->audited($tool)[$field]);
    }

    private function nothingIsSent(): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldNotReceive('runScript');
        $this->app->instance(TacticalClient::class, $tactical);
    }

    /** These calls send a wrong type or a field the tool does not read; the tests that use this look at the audit row only. */
    private function clientThatMayBeCalled(): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('runScript')->andReturn(['stdout' => 'done', 'retcode' => 0]);
        $this->app->instance(TacticalClient::class, $tactical);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return bool is the answer an error?
     */
    private function callTool(string $name, array $arguments): bool
    {
        $client = Client::factory()->create();
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online', 'synced_at' => now()]);
        $ticket = Ticket::factory()->for($client)->create();
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);
        $script = TacticalScript::create(['tactical_script_id' => 201, 'name' => 'Deploy App', 'shell' => 'powershell', 'hidden' => false, 'synced_at' => now()]);

        return (bool) $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments + [
                    'client_id' => $client->id,
                    'ticket_id' => $ticket->id,
                    'hostname' => 'PC-01',
                    'script_id' => $script->id,
                    'timeout' => 120,
                    'reason' => 'Run the script for this ticket.',
                ]],
            ])->assertOk()->json('result.isError');
    }

    /** @return array<string, mixed> */
    private function audited(string $tool): array
    {
        return McpAuditLog::query()->where('tool_name', $tool)->sole()->arguments;
    }
}
