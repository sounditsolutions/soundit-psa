<?php

namespace Tests\Unit\Tactical;

use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * #8354: one runScript() call is a history read, the POST and up to four more
 * history reads. The budget tests run on a fake clock: a request that hangs moves
 * it by exactly the timeout the handler was given. The last tests use real cURL
 * against loopback sockets.
 */
class TacticalClientScriptBudgetTest extends TestCase
{
    private const LIMIT_S = 60.0;

    private float $now = 1000.0;

    /** @var array<int, array{request: RequestInterface, options: array<string, mixed>}> */
    private array $history = [];

    /** @param list<callable|Response> $queue */
    private function client(array $queue, bool $fakeClock = true): TacticalClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        $http = new GuzzleClient(['base_uri' => 'https://tactical.example.com/', 'handler' => $stack, 'timeout' => 30]);

        return $fakeClock ? new TacticalClient($http, clock: fn (): float => $this->now) : new TacticalClient($http);
    }

    /** A request that takes $seconds, or its own timeout when that is shorter. */
    private function takes(float $seconds, mixed $body): callable
    {
        return function (RequestInterface $request, array $options) use ($seconds, $body): Response|ConnectException {
            $limit = (float) $options['timeout'];
            $this->now += min($seconds, $limit);
            if ($seconds >= $limit) {
                return new ConnectException('cURL error 28', $request, null, ['errno' => 28, 'request_size' => 100]);
            }

            return new Response(200, [], (string) json_encode($body));
        };
    }

    /** @return array<string, array{int, float}> */
    public static function postTimeouts(): array
    {
        return ['10 s' => [10, 25.0], '25 s' => [25, 40.0], '30 s' => [30, 45.0], '120 s' => [120, 45.0], '600 s' => [600, 45.0]];
    }

    #[DataProvider('postTimeouts')]
    public function test_the_script_post_waits_the_timeout_plus_15_and_at_most_45_seconds(int $timeout, float $expected): void
    {
        $client = $this->client([
            new Response(200, [], '[]'),
            new Response(200, [], '"done"'),
            new Response(200, [], (string) json_encode([['id' => 1, 'script' => 201, 'script_results' => ['stdout' => 'done', 'retcode' => 0]]])),
        ], fakeClock: false);

        $client->runScript('AGENT-1', 201, [], $timeout);

        $this->assertSame(50.0 - $expected, (float) $this->history[0]['options']['timeout'], 'the first read leaves the POST its whole wait and 5 s after it');
        $this->assertSame('POST', $this->history[1]['request']->getMethod());
        $this->assertSame($expected, $this->history[1]['options']['timeout']);
        $this->assertSame(10.0, $this->history[1]['options']['connect_timeout']);
        $this->assertSame($timeout, json_decode((string) $this->history[1]['request']->getBody(), true)['timeout'], 'the script itself keeps the timeout asked for');
    }

    #[DataProvider('postTimeouts')]
    public function test_a_call_whose_every_request_hangs_ends_under_the_limit(int $timeout): void
    {
        $client = $this->client([$this->takes(999, []), $this->takes(999, '')]);
        $start = $this->now;

        try {
            $client->runScript('AGENT-1', 201, [], $timeout);
            $this->fail('the POST was expected to time out');
        } catch (TacticalClientException $e) {
            $this->assertTrue($e->sentWithoutAnswer());
        }

        $this->assertLessThan(self::LIMIT_S, $this->now - $start);
    }

    #[DataProvider('postTimeouts')]
    public function test_a_late_answer_is_kept_when_the_later_history_read_runs_out_of_time(int $timeout, float $postTimeout): void
    {
        $firstRead = 55.0 - $postTimeout - 5.0;
        $client = $this->client([
            $this->takes($firstRead - 0.1, []),
            $this->takes($postTimeout - 0.1, 'real output'),
            $this->takes(999, []),
        ]);
        $start = $this->now;

        $answer = $client->runScript('AGENT-1', 201, [], $timeout);

        $this->assertSame('real output', $answer);
        $this->assertCount(3, $this->history, 'the later read was tried');
        $this->assertLessThan(self::LIMIT_S, $this->now - $start);
    }

    public function test_no_later_history_read_starts_when_the_budget_is_spent(): void
    {
        $client = $this->client([
            $this->takes(0, []),
            function (): Response {
                $this->now += 54.8;

                return new Response(200, [], (string) json_encode('real output'));
            },
        ]);

        $this->assertSame('real output', $client->runScript('AGENT-1', 201, [], 600));
        $this->assertCount(2, $this->history);
    }

    public function test_the_post_gets_only_what_is_left_after_a_first_read_that_overran(): void
    {
        $client = $this->client([
            function (): Response {
                $this->now += 20.0;

                return new Response(200, [], '[]');
            },
            $this->takes(999, ''),
        ]);

        try {
            $client->runScript('AGENT-1', 201, [], 600);
            $this->fail('the POST was expected to time out');
        } catch (TacticalClientException) {
            $this->assertSame(35.0, $this->history[1]['options']['timeout']);
        }
    }

    public function test_a_first_read_that_used_the_whole_budget_still_lets_the_post_go_out(): void
    {
        $client = $this->client([
            function (): Response {
                $this->now += 70.0;

                return new Response(200, [], '[]');
            },
            $this->takes(0, 'done'),
        ]);

        $this->assertSame('done', $client->runScript('AGENT-1', 201, [], 600));
        $this->assertSame(1.0, $this->history[1]['options']['timeout']);
    }

    // ── real cURL on loopback ───────────────────────────────────────────

    private function realClient(string $address): TacticalClient
    {
        return new TacticalClient(new GuzzleClient(['base_uri' => "http://{$address}/", 'timeout' => 1, 'connect_timeout' => 1, 'proxy' => '']));
    }

    private function failureOf(callable $call): TacticalClientException
    {
        try {
            $call();
        } catch (TacticalClientException $e) {
            return $e;
        }

        $this->fail('The call was expected to fail.');
    }

    /** Runs a one-shot loopback server that reads the request, writes $reply and closes. */
    private function oneShotServer(string $reply): string
    {
        $code = '$s=stream_socket_server("tcp://127.0.0.1:0");echo stream_socket_get_name($s,false)."\n";'
            .'$c=stream_socket_accept($s,10);fread($c,8192);fwrite($c,'.var_export($reply, true).');fclose($c);';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->beforeApplicationDestroyed(function () use ($process): void {
            proc_terminate($process);
            proc_close($process);
        });

        return trim((string) fgets($pipes[1]));
    }

    public function test_a_timeout_after_sending_is_sent_without_an_answer(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $client = $this->realClient((string) stream_socket_get_name($server, false));

        $e = $this->failureOf(fn () => $client->post('agents/AGENT-1/runscript/', [], 1.0));

        $this->assertTrue($e->sentWithoutAnswer());
        fclose($server);
    }

    public function test_a_connection_closed_without_an_answer_is_sent_without_an_answer(): void
    {
        $e = $this->failureOf(fn () => $this->realClient($this->oneShotServer(''))->post('agents/AGENT-1/runscript/', [], 5.0));

        $this->assertTrue($e->sentWithoutAnswer());
        $this->assertFalse($e->timedOutAfterSend(), 'run_command keeps its own, narrower rule');
    }

    public function test_a_200_answer_that_broke_off_is_sent_without_an_answer(): void
    {
        $e = $this->failureOf(fn () => $this->realClient($this->oneShotServer("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n\"par"))->post('agents/AGENT-1/runscript/', [], 5.0));

        $this->assertTrue($e->sentWithoutAnswer());
    }

    public function test_a_refused_connection_and_an_http_error_are_not_sent_without_an_answer(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $closed = (string) stream_socket_get_name($server, false);
        fclose($server);

        $refused = $this->failureOf(fn () => $this->realClient($closed)->post('agents/AGENT-1/runscript/', [], 1.0));
        $this->assertTrue($refused->isTransportFailure());
        $this->assertFalse($refused->sentWithoutAnswer());

        $denied = $this->failureOf(fn () => $this->realClient($this->oneShotServer("HTTP/1.1 403 Forbidden\r\nContent-Length: 2\r\n\r\nno"))->post('agents/AGENT-1/runscript/', [], 5.0));
        $this->assertSame(403, $denied->statusCode());
        $this->assertFalse($denied->sentWithoutAnswer());

        $brokenError = $this->failureOf(fn () => $this->realClient($this->oneShotServer("HTTP/1.1 500 Error\r\nContent-Length: 100\r\n\r\npar"))->post('agents/AGENT-1/runscript/', [], 5.0));
        $this->assertSame(500, $brokenError->statusCode());
        $this->assertFalse($brokenError->sentWithoutAnswer(), 'an HTTP error status is an answer');
    }
}
