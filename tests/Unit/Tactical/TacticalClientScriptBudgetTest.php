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
 * history reads. When the paged address answers 404 before the POST, the old address
 * is read too, unless less than 0.5 s of the first read's time is left. The budget
 * tests run on a fake clock: a request that hangs moves it by exactly the timeout the
 * handler was given. The last tests use real cURL against loopback sockets.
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
            $this->page([]),
            new Response(200, [], '"done"'),
            $this->page([$this->row(1)]),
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
            $this->takes($firstRead - 0.1, ['count' => 0, 'results' => []]),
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
            $this->takes(0, ['count' => 0, 'results' => []]),
            function (): Response {
                $this->now += 54.8;

                return new Response(200, [], (string) json_encode('real output'));
            },
            ...$this->spares(),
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

    // ── the history rows of one run ─────────────────────────────────────

    /** @return array<string, mixed> */
    private function row(int $id, int $script = 201, string $stdout = 'done', int $retcode = 0): array
    {
        return ['id' => $id, 'script' => $script, 'script_results' => ['stdout' => $stdout, 'retcode' => $retcode]];
    }

    /** @param list<array<string, mixed>> $rows */
    private function page(array $rows, ?int $count = null): Response
    {
        return new Response(200, [], (string) json_encode(['count' => $count ?? count($rows), 'results' => $rows]));
    }

    /** Answers for requests that should not happen, so that one more request changes the count or the answer. */
    private function spares(): array
    {
        return array_fill(0, 5, new Response(200, [], '"spare"'));
    }

    /** @param list<callable|Response> $queue */
    private function run201(array $queue): mixed
    {
        return $this->client([...$queue, ...$this->spares()])->runScript('AGENT-1', 201, [], 60);
    }

    private function path(int $i): string
    {
        return $this->history[$i]['request']->getUri()->getPath().'?'.$this->history[$i]['request']->getUri()->getQuery();
    }

    public function test_a_slow_whole_history_read_no_longer_loses_the_return_code(): void
    {
        $slowUnlessPaged = fn (Response $page): callable => function (RequestInterface $request, array $options) use ($page) {
            return str_contains($request->getUri()->getPath(), '/v2/') ? $page : $this->takes(999, [])($request, $options);
        };

        $answer = $this->run201([
            $slowUnlessPaged($this->page([$this->row(900), $this->row(899)], 17000)),
            $this->takes(1, 'done'),
            $slowUnlessPaged($this->page([$this->row(901, retcode: 3), $this->row(900)], 17001)),
        ]);

        $this->assertSame(['stdout' => 'done', 'retcode' => 3], $answer);
        $this->assertSame('/agents/v2/AGENT-1/history/?page_size=25', $this->path(0));
        $this->assertSame('/agents/v2/AGENT-1/history/?page_size=25', $this->path(2));
    }

    public function test_a_server_without_the_paged_address_uses_the_old_one_before_and_after(): void
    {
        $answer = $this->run201([
            new Response(404, [], '{"detail":"Not found."}'),
            new Response(200, [], (string) json_encode([$this->row(5), $this->row(10)])),
            $this->takes(1, 'done'),
            new Response(200, [], (string) json_encode([$this->row(5), $this->row(10), $this->row(11, retcode: 4)])),
        ]);

        $this->assertSame(['stdout' => 'done', 'retcode' => 4], $answer);
        $this->assertSame('/agents/AGENT-1/history/?', $this->path(1));
        $this->assertSame('/agents/AGENT-1/history/?', $this->path(3));
    }

    public function test_the_old_address_gets_only_what_the_404_left_of_the_first_read(): void
    {
        $this->run201([
            function (): Response {
                $this->now += 4.375;

                return new Response(404, [], '');
            },
            new Response(200, [], '[]'),
            $this->takes(1, ['stdout' => 'done', 'retcode' => 0]),
            new Response(200, [], (string) json_encode([$this->row(1)])),
        ]);

        $this->assertSame(0.625, (float) $this->history[1]['options']['timeout']);
    }

    public function test_the_old_address_is_not_read_when_the_404_used_the_first_reads_time(): void
    {
        $answer = $this->run201([
            function (): Response {
                $this->now += 4.625;

                return new Response(404, [], '');
            },
            $this->takes(1, 'done'),
        ]);

        $this->assertSame('done', $answer);
        $this->assertCount(2, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function otherErrors(): array
    {
        return ['HTTP 403' => [403], 'HTTP 500' => [500], 'HTTP 504' => [504]];
    }

    #[DataProvider('otherErrors')]
    public function test_a_refused_or_failed_paged_read_does_not_read_the_whole_history(int $status): void
    {
        $this->assertSame('done', $this->run201([new Response($status, [], ''), $this->takes(1, 'done')]));
        $this->assertCount(2, $this->history);
    }

    public function test_a_slow_paged_read_does_not_read_the_whole_history(): void
    {
        $this->assertSame('done', $this->run201([$this->takes(999, []), $this->takes(1, 'done')]));
        $this->assertCount(2, $this->history);
    }

    public function test_a_paged_read_that_times_out_with_time_left_does_not_read_the_whole_history(): void
    {
        $timedOut = function (RequestInterface $request): ConnectException {
            $this->now += 1.0;

            return new ConnectException('cURL error 28', $request, null, ['errno' => 28, 'request_size' => 100]);
        };

        $answer = $this->run201([$timedOut, $this->takes(1, 'done')]);

        $this->assertSame(['GET', 'POST'], array_map(fn (array $h): string => $h['request']->getMethod(), $this->history));
        $this->assertSame('done', $answer);
    }

    public function test_a_paged_read_that_never_connects_does_not_read_the_whole_history(): void
    {
        $refused = fn (RequestInterface $request): ConnectException => new ConnectException('cURL error 7', $request, null, ['errno' => 7, 'request_size' => 0]);

        $this->assertSame('done', $this->run201([$refused, $this->takes(1, 'done')]));
        $this->assertCount(2, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function laterErrors(): array
    {
        return ['HTTP 404' => [404], ...self::otherErrors()];
    }

    #[DataProvider('laterErrors')]
    public function test_a_paged_read_that_fails_after_the_send_does_not_read_the_whole_history(int $status): void
    {
        $this->assertSame('done', $this->run201([$this->page([$this->row(10)]), $this->takes(1, 'done'), new Response($status, [], '')]));
        $this->assertCount(3, $this->history);
        $this->assertSame('/agents/v2/AGENT-1/history/?page_size=25', $this->path(2));
    }

    /** #9581: a new row can be another run's, and there is no answer to compare it with. */
    #[DataProvider('proxyErrors')]
    public function test_a_proxy_error_on_the_send_is_thrown_and_the_history_is_not_read_again(int $status): void
    {
        $answers = [$this->page([$this->row(10)]), new Response($status, [], ''), $this->page([$this->row(11), $this->row(10)])];
        $thrown = null;
        try {
            $this->run201($answers);
        } catch (TacticalClientException $e) {
            $thrown = $e->statusCode();
        }

        $this->assertSame($status, $thrown);
        $this->assertCount(2, $this->history);
    }

    public function test_only_four_statuses_are_a_proxy_error(): void
    {
        $proxyErrors = array_filter(range(100, 599), fn (int $status): bool => (new TacticalClientException('', statusCode: $status))->isProxyError());

        $this->assertSame([502, 503, 504, 524], array_values($proxyErrors));
        $this->assertFalse((new TacticalClientException(''))->isProxyError());
    }

    /** @return array<string, array{int}> */
    public static function proxyErrors(): array
    {
        return ['HTTP 502' => [502], 'HTTP 503' => [503], 'HTTP 504' => [504], 'HTTP 524' => [524]];
    }

    public function test_two_new_rows_from_the_old_address_give_no_return_code(): void
    {
        $rows = fn (int ...$ids): Response => new Response(200, [], (string) json_encode(array_map(fn (int $id): array => $this->row($id), $ids)));

        $this->assertSame('done', $this->run201([new Response(404, [], ''), $rows(10), $this->takes(1, 'done'), $rows(10, 11, 12)]));
        $this->assertCount(4, $this->history);
    }

    /** @return array<string, array{string}> */
    public static function bodiesThatAreNotAList(): array
    {
        return ['a string' => ['"ok"'], 'a number' => ['5'], 'true' => ['true'], 'false' => ['false'], 'null' => ['null'], 'nothing' => ['']];
    }

    #[DataProvider('bodiesThatAreNotAList')]
    public function test_a_history_answer_that_is_not_a_list_keeps_the_answer_to_the_send(string $body): void
    {
        $bad = new Response(200, [], $body);

        $this->assertSame('done', $this->run201([$bad, $this->takes(1, 'done')]), 'paged address, before the send');
        $this->assertCount(2, $this->history);
        $this->assertSame('done', $this->run201([$this->page([$this->row(10)]), $this->takes(1, 'done'), $bad]), 'paged address, after the send');
        $this->assertCount(3, $this->history);
        $this->assertSame('done', $this->run201([new Response(404, [], ''), $bad, $this->takes(1, 'done')]), 'old address, before the send');
        $this->assertCount(3, $this->history);
        $this->assertSame('done', $this->run201([new Response(404, [], ''), new Response(200, [], '[]'), $this->takes(1, 'done'), $bad]), 'old address, after the send');
        $this->assertCount(4, $this->history);
    }

    public function test_other_reads_still_get_an_empty_list_for_an_empty_answer(): void
    {
        $this->assertSame([], $this->client([new Response(200, [], '')])->get('agents/'));
        $this->assertSame([], $this->client([new Response(200, [], 'null')])->get('agents/'));
    }

    /** @return array<string, array{list<array{int, int}>, list<array{int, int}>, int}> rows as [id, script], and the later count */
    public static function rowsThatShowNoResult(): array
    {
        return [
            'only the older row' => [[[10, 201]], [[10, 201]], 1],
            'an older row of this script that the first page did not hold' => [[[10, 7], [9, 7]], [[10, 7], [8, 201]], 40],
            'a new row of another script' => [[[10, 201]], [[11, 202], [10, 201]], 2],
            'two new rows of this script' => [[[10, 201]], [[12, 201], [11, 201], [10, 201]], 3],
            'two new rows after an empty history' => [[], [[2, 201], [1, 201]], 2],
            'a page that does not reach back to the first read' => [[[10, 201]], [[40, 201], [39, 7]], 60],
        ];
    }

    /**
     * @param  list<array{int, int}>  $before
     * @param  list<array{int, int}>  $after
     */
    #[DataProvider('rowsThatShowNoResult')]
    public function test_rows_that_do_not_show_this_run_give_no_return_code(array $before, array $after, int $count): void
    {
        $rows = fn (array $list): array => array_map(fn (array $r): array => $this->row($r[0], $r[1]), $list);
        $later = fn (): Response => $this->page($rows($after), $count);

        $this->assertSame('done', $this->run201([
            $this->page($rows($before), count($before) > 1 ? 40 : count($before)), $this->takes(1, 'done'), $later(), $later(), $later(), $later(),
        ]));
        $this->assertGreaterThan(2, count($this->history), 'a later page was read');
    }

    public function test_the_first_new_row_of_a_device_is_taken(): void
    {
        $this->assertSame(['stdout' => 'done', 'retcode' => 0], $this->run201([$this->page([]), $this->takes(1, 'done'), $this->page([$this->row(1)])]));
    }

    public function test_a_new_row_whose_output_is_not_the_answer_is_not_taken(): void
    {
        $other = fn (): Response => $this->page([$this->row(11, stdout: 'something else')]);

        $this->assertSame('done', $this->run201([$this->page([]), $this->takes(1, 'done'), $other(), $other(), $other(), $other()]));
    }

    /** @return array<string, array{mixed}> */
    public static function unreadablePages(): array
    {
        return [
            'oldest first' => [['count' => 40, 'results' => [['id' => 1, 'script' => 201], ['id' => 2, 'script' => 201]]]],
            'no count' => [['results' => [['id' => 10, 'script' => 201]]]],
            'count sent as text' => [['count' => '1', 'results' => [['id' => 10, 'script' => 201]]]],
            'no results' => [['count' => 0]],
            'results not a list' => [['count' => 1, 'results' => ['a' => ['id' => 10]]]],
            'a row without an id' => [['count' => 1, 'results' => [['script' => 201]]]],
            'no rows of many' => [['count' => 40, 'results' => []]],
        ];
    }

    #[DataProvider('unreadablePages')]
    public function test_a_first_page_that_cannot_be_read_gives_no_return_code(mixed $page): void
    {
        $this->assertSame('done', $this->run201([new Response(200, [], (string) json_encode($page)), $this->takes(1, 'done')]));
        $this->assertCount(2, $this->history);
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
