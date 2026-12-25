<?php

namespace Tests\Feature\Mcp;

use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Script arguments in the two script reads and in the staff audit log. All values are made up. */
class TacticalScriptArgumentRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '[REDACTED:credential]';

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'secret');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
    }

    /** @return array<string, array{array<int, mixed>, array<int, mixed>}> shown by both reads before */
    public static function shownByTheReads(): array
    {
        return [
            '-Password and value' => [['-Password', 'Synthetic1x'], ['-Password', self::MARK]],
            '--api-key and value' => [['--api-key', 'Synthetic1x'], ['--api-key', self::MARK]],
        ] + self::shownEverywhere();
    }

    /** @return array<string, array{array<int, mixed>, array<int, mixed>}> shown by the reads and the audit log before */
    public static function shownEverywhere(): array
    {
        return [
            'one text' => [['--api-key Synthetic1x'], ['--api-key '.self::MARK]],
            'two flags in a row' => [['-UserPrompt', '-Password', 'Synthetic1x'], ['-UserPrompt', self::MARK, self::MARK]],
            'a number' => [['-Password', 12345678], ['-Password', self::MARK]],
        ];
    }

    /** @return array<string, array{array<int, mixed>, array<int, mixed>}> the same before and now */
    public static function unchanged(): array
    {
        return [
            'ordinary arguments' => [['-Mode', 'install', '--path C:\Program Files'], ['-Mode', 'install', '--path C:\Program Files']],
            'flag last' => [['-Mode', 'install', '-Password'], ['-Mode', 'install', '-Password']],
            'colon' => [['-Password:Synthetic1x'], ['-'.self::MARK]],
            'colon and space' => [['-Password: Synthetic1x'], ['-'.self::MARK]],
            'slash and colon' => [['/password:Synthetic1x'], ['/'.self::MARK]],
        ];
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @param  array<int, mixed>  $expected
     */
    #[DataProvider('shownByTheReads')]
    #[DataProvider('unchanged')]
    public function test_script_detail(array $arguments, array $expected): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script([])]);
        $tactical->shouldReceive('getScriptDetail')->once()->with(102)->andReturn($this->script($arguments));
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_get_script_detail', ['script_name' => 'Deploy App', 'reason' => 'Review the arguments.']);

        $this->assertSame($expected, $this->decoded($response)['args']);
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @param  array<int, mixed>  $expected
     */
    #[DataProvider('shownByTheReads')]
    #[DataProvider('unchanged')]
    public function test_script_list(array $arguments, array $expected): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script($arguments)]);
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_list_global_scripts', ['reason' => 'Review the arguments.']);

        $this->assertSame($expected, $this->decoded($response)['scripts'][0]['args']);
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @param  array<int, mixed>  $expected
     */
    #[DataProvider('shownEverywhere')]
    #[DataProvider('unchanged')]
    public function test_audit_log(array $arguments, array $expected): void
    {
        $this->assertSame($expected, $this->auditedArgs($arguments));
    }

    /** The audit log hid this before too. */
    public function test_audit_log_still_hides_the_value_behind_a_flag(): void
    {
        $this->assertSame(['-Password', self::MARK], $this->auditedArgs(['-Password', 'Synthetic1x']));
    }

    /** Arguments that are not a list are refused. An object is logged as its count, a text as an empty list. */
    public function test_audit_log_of_arguments_that_are_not_a_list(): void
    {
        $this->assertSame(['count' => 3, 'note' => '[only the number of entries is kept]'], $this->auditedArgs(['a' => 'password=Synthetic1x', 'b' => 'install', 'c' => 'x'], refused: true));
        $this->assertSame([], $this->auditedArgs('-Password Synthetic1x', refused: true));
    }

    /** The audit log keeps the field under its small-letter name, whatever the case it was sent in. */
    public function test_audit_log_of_a_list_sent_under_a_name_in_capitals(): void
    {
        $this->assertSame(['-UserPrompt', self::MARK, self::MARK], $this->auditedArgs(['-UserPrompt', '-Password', 'Synthetic1x'], field: 'ARGS'));
    }

    /** @return array<string, array{0: mixed, 1: int, 2?: string}> */
    public static function checkArguments(): array
    {
        return [
            'an object' => [['a' => '-Password', 'b' => 'Synthetic1x', 'c' => 'install'], 3],
            'a list' => [['-Password', 'Synthetic1x', 'install'], 3],
            'a text' => ['-Password Synthetic1x', 0],
            'a name in capitals' => [['-Password', 'Synthetic1x', 'install'], 3, 'SCRIPT_ARGS'],
        ];
    }

    /** The audit log of a script check keeps the number of entries of a list or an object, 0 for a text, and no argument. */
    #[DataProvider('checkArguments')]
    public function test_audit_log_of_a_script_check_counts_the_arguments(mixed $arguments, int $count, string $field = 'script_args'): void
    {
        // No policy and no device is named, so the call is refused before anything is sent.
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldNotReceive('createCheck');
        $this->app->instance(TacticalClient::class, $tactical);

        $this->callTool('tactical_create_check', [$field => $arguments, 'reason' => 'Add the check.'])
            ->assertOk()->assertJsonPath('result.isError', true);

        $logged = McpAuditLog::query()->where('tool_name', 'tactical_create_check')->sole()->arguments;
        $this->assertSame($count, $logged['script_args_count']);
        $this->assertArrayNotHasKey($field, $logged);
        $this->assertStringNotContainsString('Synthetic1x', json_encode($logged, JSON_THROW_ON_ERROR));
    }

    private function auditedArgs(mixed $arguments, bool $refused = false, string $field = 'args'): mixed
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $create = $tactical->shouldReceive('createScript')->andReturn('Deploy App was added!');
        if ($refused) {
            $create->never();
        }
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_create_script', [
            'name' => 'Deploy App',
            'shell' => 'powershell',
            'script_body' => 'Write-Host ok',
            $field => $arguments,
            'reason' => 'Add the script.',
        ])->assertOk();
        if ($refused) {
            $response->assertJsonPath('result.isError', true);
        }

        return McpAuditLog::query()->where('tool_name', 'tactical_create_script')->latest('id')->firstOrFail()->arguments['args'];
    }

    /** @param array<string, mixed> $arguments */
    private function callTool(string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ]);
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        $text = (string) $response->json('result.content.0.text');
        $this->assertFalse((bool) $response->json('result.isError'), $text);

        return json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function script(array $arguments): array
    {
        return ['id' => 102, 'name' => 'Deploy App', 'script_type' => 'userdefined', 'shell' => 'powershell', 'args' => $arguments];
    }
}
