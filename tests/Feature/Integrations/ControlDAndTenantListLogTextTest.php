<?php

namespace Tests\Feature\Integrations;

use App\Models\Client;
use App\Models\Setting;
use App\Services\Cipp\CippClient;
use App\Services\Cipp\CippClientException;
use App\Services\Cipp\CippMcpAuthException;
use App\Services\Cipp\CippMcpClient;
use App\Services\Cipp\CippTenantScope;
use App\Services\ControlD\ControlDAnalyticsClient;
use App\Services\ControlD\ControlDClient;
use App\Services\ControlD\ControlDClientException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The failure lines of the two Control D clients and of CippTenantScope hold none of
 * the error's text. Other code that catches the same error can still log it.
 */
class ControlDAndTenantListLogTextTest extends TestCase
{
    use RefreshDatabase;

    /** A computer name, a user name and a note, as an error or a vendor's answer could hold them. */
    private const TEXT = 'DANA-LAPTOP dana.field note about payroll';

    /** @var list<array{string, string, array<mixed>}> level, message, context */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        Log::listen(function ($m): void {
            $this->log[] = [$m->level, $m->message, $m->context];
        });
    }

    /** @return array<string, array{callable(self, Response|ConnectException): mixed, string, string}> the call, its log line, the start of its exception's text */
    public static function controlDCalls(): array
    {
        return [
            'a read' => [fn (self $t, $answer) => $t->controlD($answer)->get('profiles'), '[ControlDClient] GET profiles failed: ', 'Control D API error: '],
            'a read for one organization' => [fn (self $t, $answer) => $t->controlD($answer)->getForOrg('devices', 'org-1'), '[ControlDClient] GET devices (org: org-1) failed: ', 'Control D API error: '],
            'the activity log' => [fn (self $t, $answer) => $t->analytics($answer)->getActivityLog('org-1', '2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z', 'dana-device'), '[ControlDAnalytics] Activity log query failed (org: org-1): ', 'Control D Analytics error: '],
        ];
    }

    #[DataProvider('controlDCalls')]
    public function test_a_refused_control_d_call_logs_class_and_status_only(callable $call, string $line, string $message): void
    {
        $error = $this->thrownBy(fn () => $call($this, new Response(403, [], json_encode(['message' => self::TEXT]))));

        $this->assertLogged([['error', $line.ClientException::class.' HTTP 403', []]]);
        $this->assertSame($message.$error->getPrevious()->getMessage(), $error->getMessage());
        $this->assertStringContainsString(self::TEXT, $error->getMessage());
        $this->assertSame(403, $error->getCode());
    }

    #[DataProvider('controlDCalls')]
    public function test_a_control_d_call_without_an_answer_logs_the_class_only(callable $call, string $line, string $message): void
    {
        $error = $this->thrownBy(fn () => $call($this, new ConnectException(self::TEXT, new Request('GET', 'https://vendor.example.test/DANA-LAPTOP'))));

        $this->assertLogged([['error', $line.ConnectException::class, []]]);
        $this->assertSame($message.self::TEXT, $error->getMessage());
    }

    public function test_a_tenant_list_that_failed_over_both_transports(): void
    {
        $this->cipp();
        $refused = new ServerException(self::TEXT, new Request('GET', 'https://cipp.example.test/api/ListTenants'), new Response(500, [], self::TEXT));

        $answer = $this->resolveTenant(
            new CippClientException('CIPP API error: '.self::TEXT, 500, $refused),
            new CippMcpAuthException('CIPP MCP OAuth token request failed: '.self::TEXT),
        );

        $this->assertLogged([
            $this->tenantListLine('REST', CippClientException::class, ' HTTP 500'),
            $this->tenantListLine('MCP', CippMcpAuthException::class),
        ]);
        $this->assertStringContainsString('the CIPP REST API request failed; CIPP MCP sign-in failed', $answer['error']);
        $this->assertStringNotContainsStringIgnoringCase('dana', $answer['error']);
    }

    public function test_an_error_that_is_not_a_sign_in_failure_over_mcp(): void
    {
        $this->cipp();

        $this->resolveTenant(
            new CippClientException('CIPP OAuth token request failed: '.self::TEXT, ownSignInFailed: true),
            new CippClientException('CIPP MCP ListTenants failed: HTTP 502 '.self::TEXT, httpStatus: 502),
        );

        $this->assertLogged([
            $this->tenantListLine('REST', CippClientException::class),
            $this->tenantListLine('MCP', CippClientException::class, ' HTTP 502'),
        ]);
    }

    public function test_a_tenant_list_answer_of_the_wrong_type(): void
    {
        $this->cipp();

        $this->resolveTenant(new \TypeError(self::TEXT), new \LogicException('MCP is not asked'));

        $this->assertLogged([$this->tenantListLine('REST', \TypeError::class)]);
    }

    /** @return array{string, string, array<string, string>} */
    private function tenantListLine(string $transport, string $class, string $status = ''): array
    {
        return ['warning', "[CippTenantScope] CIPP tenant list could not be read over {$transport} for the alias check", ['error' => $class.$status]];
    }

    /** @param list<array{string, string, array<mixed>}> $expected every line written, at any level */
    private function assertLogged(array $expected): void
    {
        $this->assertSame($expected, $this->log);
        $written = json_encode($this->log, JSON_THROW_ON_ERROR);
        foreach (['dana-', 'dana.', 'payroll', 'example.test'] as $text) { // 'dana' alone is in ControlDAnalytics
            $this->assertStringNotContainsStringIgnoringCase($text, $written);
        }
    }

    private function thrownBy(callable $call): ControlDClientException
    {
        try {
            $call();
        } catch (ControlDClientException $e) {
            return $e;
        }
        $this->fail('The call did not fail.');
    }

    private function controlD(Response|ConnectException $answer): ControlDClient
    {
        return new ControlDClient(['api_key' => 'fixture', 'handler' => HandlerStack::create(new MockHandler([$answer]))]);
    }

    /** This client takes no handler, so its HTTP client is replaced. */
    private function analytics(Response|ConnectException $answer): ControlDAnalyticsClient
    {
        $client = new ControlDAnalyticsClient('fixture', 'region');
        (new \ReflectionProperty($client, 'http'))->setValue($client, new GuzzleClient([
            'base_uri' => 'https://vendor.example.test/',
            'handler' => HandlerStack::create(new MockHandler([$answer])),
        ]));

        return $client;
    }

    private function cipp(): void
    {
        Cache::flush();
        foreach (['cipp_enabled' => '1', 'cipp_api_url' => 'https://cipp.example.test', 'cipp_tenant_id' => 'tenant-1', 'cipp_client_id' => 'rest-client', 'cipp_mcp_client_id' => 'mcp-client', 'cipp_mcp_enabled' => '1'] as $key => $value) {
            Setting::setValue($key, $value);
        }
        Setting::setEncrypted('cipp_client_secret', 'fixture');
        Setting::setEncrypted('cipp_mcp_client_secret', 'fixture');
    }

    /** @return string|array{error: string} */
    private function resolveTenant(\Throwable $rest, \Throwable $mcp): string|array
    {
        // The list is read only when another client has a tenant too.
        Client::factory()->create(['cipp_tenant_domain' => 'fabrikam.example.test']);
        $client = Client::factory()->create(['cipp_tenant_domain' => 'contoso.example.test']);
        $this->mock(CippClient::class, fn (Mockery\MockInterface $m) => $m->shouldReceive('get')->andThrow($rest));
        $this->mock(CippMcpClient::class, fn (Mockery\MockInterface $m) => $m->shouldReceive('callTool')->andThrow($mcp));
        $this->log = [];

        return CippTenantScope::resolve($client, $client->id);
    }
}
