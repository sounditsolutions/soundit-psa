<?php

namespace Tests\Feature\Chet;

use App\Models\OperatorInbox;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\McpConfig;
use App\Support\TeamsPersonaConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * poll_operator_messages starts no further row after about 5 seconds. No row is skipped or lost, and one
 * slow row cannot stop the poll. The clock stands still here: a message "takes N ms" moves it when it is checked.
 */
class OperatorPollTimeLimitTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        TeamsPersonaConfig::flush();
        $this->token = McpConfig::rotateStaffToken(allowedTools: ['poll_operator_messages'], label: 'synthetic-time');
        $this->app->instance(WikiRedactor::class, new class extends WikiRedactor
        {
            public function scanInjectionAndMarkers(string $text): array
            {
                if (preg_match('/^takes (\d+) ms$/', $text, $m) === 1) {
                    Carbon::setTestNow(now()->addMilliseconds((int) $m[1]));
                }

                return parent::scanInjectionAndMarkers($text);
            }
        });
        Carbon::setTestNow('2026-01-05 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{list<int>, list<list<int>>}> milliseconds per row, and the rows of each poll */
    public static function batches(): array
    {
        return [
            'no time at all' => [[0, 0, 0], [[1, 2, 3]]],
            'under the limit' => [[2000, 2999, 2000], [[1, 2, 3]]],
            'at the limit' => [[2000, 3000, 2000], [[1, 2], [3]]],
            'several polls' => [[2000, 2000, 2000, 2000, 2000, 2000, 2000], [[1, 2, 3], [4, 5, 6], [7]]],
            'a first row longer than the limit' => [[9000, 0, 0], [[1], [2, 3]]],
            'a later row longer than the limit' => [[0, 9000, 0], [[1, 2], [3]]],
            'every row longer than the limit' => [[9000, 9000, 9000], [[1], [2], [3]]],
            'only the last row longer than the limit' => [[0, 0, 9000], [[1, 2, 3]]],
        ];
    }

    /**
     * @param  list<int>  $times
     * @param  list<list<int>>  $expected
     */
    #[DataProvider('batches')]
    public function test_each_row_comes_once_and_in_order(array $times, array $expected): void
    {
        $ids = $this->rows($times);
        $polls = [];
        $cursor = null;
        do {
            $out = $this->poll($cursor);
            $got = array_column($out['messages'], 'id');
            if ($got === []) {
                break;
            }
            $polls[] = array_map(fn (int $id): int => array_search($id, $ids, true) + 1, $got);
            $this->assertSame((string) end($got), $out['next_cursor']);
            // Nothing is marked by the poll that returns it, only by the next one that sends the cursor.
            $this->assertSame(count($ids) - count(array_merge(...$polls)) + count($got), OperatorInbox::whereNull('delivered_at')->count());
            $cursor = $out['next_cursor'];
        } while (count($polls) < 10);

        $this->assertSame($expected, $polls);
        $this->assertSame(0, OperatorInbox::whereNull('delivered_at')->count());
        $this->assertSame((string) end($ids), $out['next_cursor']);
    }

    public function test_a_short_batch_comes_again_when_its_cursor_is_not_sent(): void
    {
        $ids = $this->rows([3000, 3000, 3000]);

        foreach ([1, 2] as $poll) {
            $out = $this->poll();
            $this->assertSame([$ids[0], $ids[1]], array_column($out['messages'], 'id'), "poll {$poll}");
            $this->assertStringContainsString('takes 3000 ms', $out['messages'][1]['text']);
            $this->assertSame((string) $ids[1], $out['next_cursor']);
        }
        $this->assertSame(3, OperatorInbox::whereNull('delivered_at')->count());
    }

    public function test_without_a_row_the_cursor_comes_back_as_sent(): void
    {
        $this->assertSame(['messages' => [], 'next_cursor' => '7'], $this->poll('7'));
        $this->assertSame(['messages' => [], 'next_cursor' => '0'], $this->poll());
    }

    /**
     * @param  list<int>  $times
     * @return list<int>
     */
    private function rows(array $times): array
    {
        return array_map(fn (int $ms): int => OperatorInbox::create([
            'conversation_id' => 'synthetic', 'text' => "takes {$ms} ms", 'ts' => now(),
        ])->id, $times);
    }

    /** @return array<string, mixed> */
    private function poll(?string $cursor = null): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'poll_operator_messages', 'arguments' => $cursor === null ? [] : ['cursor' => $cursor]],
        ])->assertOk();

        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }
}
