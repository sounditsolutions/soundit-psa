<?php

namespace Tests\Feature\Integrations;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Comet\CometClient;
use App\Services\Comet\CometJobService;
use App\Services\Level\LevelClient;
use App\Services\Level\LevelClientException;
use App\Services\Ninja\NinjaClient;
use App\Services\Ninja\NinjaClientException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The failure lines of NinjaClient and LevelClient, and the failed job read of
 * CometJobService, hold none of the error's text. Other callers can still log it.
 */
class VendorClientLogTextTest extends TestCase
{
    use RefreshDatabase;

    /** A computer name, a user name and a note, as an error or a vendor's answer could hold them. */
    private const TEXT = 'DANA-LAPTOP dana.field note about payroll';

    private const BODY = ['message' => self::TEXT];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValue('ninja_enabled', '1');
        Setting::setValue('level_enabled', '1');
        Setting::setValue('comet_server_url', 'https://comet.example.test');
        Setting::setEncrypted('comet_admin_user', 'fixture-admin');
        Setting::setEncrypted('comet_admin_password', 'fixture-value');

        Log::listen(function ($m): void {
            $this->log[] = ['level' => $m->level, 'message' => $m->message, 'context' => $m->context];
        });
    }

    public function test_a_failed_ninja_device_read_logs_class_and_status_only(): void
    {
        $error = $this->thrownBy(fn () => $this->ninja($this->token(), $this->refusal(404))->getDeviceDetail(41));

        $this->assertLogged([
            ['error', 'NinjaRMM API request failed', ['method' => 'GET', 'endpoint' => '/v2/device/41', 'status' => 404, 'error' => ClientException::class.' HTTP 404']],
            ['warning', '[NinjaClient] Failed to fetch device detail', ['device_id' => 41, 'error' => NinjaClientException::class.' HTTP 404']],
        ]);
        $this->assertInstanceOf(NinjaClientException::class, $error);
        $this->assertSame('NinjaRMM API error: GET /v2/device/41 returned 404', $error->getMessage());
        $this->assertSame([404, self::BODY], [$error->getHttpStatus(), $error->getResponseBody()]);
        $this->assertStringContainsString(self::TEXT, $error->getPrevious()->getMessage());
    }

    public function test_a_failed_ninja_search_logs_no_search_text(): void
    {
        $this->thrownBy(fn () => $this->ninja($this->token(), $this->refusal(403))->get('/v2/devices/search', ['q' => 'DANA-LAPTOP', 'limit' => 20]));

        $this->assertLogged([
            ['error', 'NinjaRMM API request failed', ['method' => 'GET', 'endpoint' => '/v2/devices/search', 'status' => 403, 'error' => ClientException::class.' HTTP 403']],
        ]);
    }

    public function test_a_ninja_call_without_an_answer_logs_the_class_only(): void
    {
        $this->thrownBy(fn () => $this->ninja($this->token(), $this->noAnswer())->getDevice(41));

        $this->assertLogged([
            ['error', 'NinjaRMM API request failed', ['method' => 'GET', 'endpoint' => '/v2/device/41', 'status' => 0, 'error' => ConnectException::class]],
        ]);
    }

    public function test_a_failed_ninja_token_request_logs_class_and_status_only(): void
    {
        $error = $this->thrownBy(fn () => $this->ninja($this->refusal(401))->getOrganizations());

        $this->assertLogged([
            ['error', 'NinjaRMM API token request failed', ['error' => ClientException::class.' HTTP 401']],
        ]);
        $this->assertInstanceOf(NinjaClientException::class, $error);
        $this->assertSame('Failed to obtain NinjaRMM API token: '.$error->getPrevious()->getMessage(), $error->getMessage());
        $this->assertStringContainsString(self::TEXT, $error->getMessage());
    }

    public function test_a_ninja_token_request_without_an_answer_logs_the_class_only(): void
    {
        $this->thrownBy(fn () => $this->ninja($this->noAnswer())->getOrganizations());

        $this->assertLogged([
            ['error', 'NinjaRMM API token request failed', ['error' => ConnectException::class]],
        ]);
    }

    public function test_a_device_read_that_gets_no_token_logs_class_and_status_only(): void
    {
        $this->thrownBy(fn () => $this->ninja($this->refusal(401))->getDeviceDetail(41));

        $this->assertLogged([
            ['error', 'NinjaRMM API token request failed', ['error' => ClientException::class.' HTTP 401']],
            ['warning', '[NinjaClient] Failed to fetch device detail', ['device_id' => 41, 'error' => NinjaClientException::class.' HTTP 401']],
        ]);
    }

    public function test_a_failed_level_call_logs_class_and_status_only(): void
    {
        $error = $this->thrownBy(fn () => $this->level($this->refusal(404))->getDevice('lvl-1'));

        $this->assertLogged([
            ['error', 'Level API request failed', ['method' => 'GET', 'endpoint' => '/v2/devices/lvl-1', 'status' => 404, 'error' => ClientException::class.' HTTP 404']],
        ]);
        $this->assertInstanceOf(LevelClientException::class, $error);
        $this->assertSame('Level API error: GET /v2/devices/lvl-1 returned 404', $error->getMessage());
        $this->assertSame([404, self::BODY], [$error->getHttpStatus(), $error->getResponseBody()]);
        $this->assertStringContainsString(self::TEXT, $error->getPrevious()->getMessage());
    }

    public function test_a_level_call_without_an_answer_logs_the_class_only(): void
    {
        $this->thrownBy(fn () => $this->level($this->noAnswer())->getDevice('lvl-1'));

        $this->assertLogged([
            ['error', 'Level API request failed', ['method' => 'GET', 'endpoint' => '/v2/devices/lvl-1', 'status' => 0, 'error' => ConnectException::class]],
        ]);
    }

    public function test_a_failed_comet_job_read_names_the_asset_by_id(): void
    {
        $asset = Asset::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'hostname' => 'DANA-LAPTOP',
            'comet_username' => 'dana.field',
            'comet_device_id' => 'dev-1',
        ]);
        $client = new CometClient;
        $server = (new \ReflectionProperty($client, 'server'))->getValue($client);
        $server->setClient(new GuzzleClient(['handler' => $this->handler($this->refusal(403))]));
        $this->log = [];

        $result = (new CometJobService($client))->getRecentJobs($asset);

        $this->assertLogged([
            ['error', '[Comet] getJobsForUser failed', ['exception' => ClientException::class, 'code' => 403]],
            ['warning', "[Comet Jobs] Failed to fetch jobs for asset {$asset->id}: App\Services\Comet\CometClientException HTTP 403", []],
        ]);
        $this->assertSame(['unavailable', 'lookup_failed'], [$result['state'], $result['unavailable_reason']]);
    }

    /** @param list<array{string, string, array<string, mixed>}> $expected every line written, at any level */
    private function assertLogged(array $expected): void
    {
        $written = json_encode($this->log, JSON_THROW_ON_ERROR);
        foreach (['dana', 'payroll', 'example.test'] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $written);
        }
        $this->assertSame($expected, array_map('array_values', $this->log));
    }

    private function thrownBy(callable $call): \Throwable
    {
        $this->log = [];
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('The call did not fail.');
    }

    private function ninja(Response|ConnectException ...$answers): NinjaClient
    {
        return new NinjaClient([
            'handler' => $this->handler(...$answers),
            'base_url' => 'https://ninja.example.test',
            'client_id' => 'fixture-client-id',
            'client_secret' => 'fixture-client-value',
        ], app('cache')->store('array'));
    }

    private function level(Response|ConnectException ...$answers): LevelClient
    {
        return new LevelClient([
            'handler' => $this->handler(...$answers),
            'base_url' => 'https://level.example.test',
            'api_key' => 'fixture-level-key',
        ]);
    }

    private function handler(Response|ConnectException ...$answers): HandlerStack
    {
        return HandlerStack::create(new MockHandler($answers));
    }

    private function token(): Response
    {
        return new Response(200, [], json_encode(['access_token' => 'fixture', 'expires_in' => 3600]));
    }

    private function refusal(int $status): Response
    {
        return new Response($status, [], json_encode(self::BODY));
    }

    private function noAnswer(): ConnectException
    {
        return new ConnectException(self::TEXT, new Request('GET', 'https://vendor.example.test/DANA-LAPTOP'), new \RuntimeException(self::TEXT));
    }
}
