<?php

namespace Tests\Feature\Wiki;

use App\Enums\WikiFactSource;
use App\Enums\WikiFactStatus;
use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Jobs\ComposeClientOverview;
use App\Models\Client;
use App\Models\Setting;
use App\Models\WikiFact;
use App\Models\WikiPage;
use App\Models\WikiRun;
use App\Services\Ai\AiClient;
use App\Services\Wiki\WikiFactService;
use App\Services\Wiki\WikiMaintainService;
use App\Services\Wiki\WikiOverviewComposer;
use App\Support\WikiBudget;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** One client's failed overview: what the walk, both run rows, the log and the command make of it. */
class WikiOverviewFailureTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_NAME = 'Zanzibar Quillworks';

    private const ANSWER_TEXT = 'Marmalade router in the attic';

    /** Cut off in the middle of a string, as an answer at the token limit would be. */
    private const BAD = '{"overview_md": "'.self::ANSWER_TEXT;

    private const BAD_REASON = [
        'message' => 'App\Services\Ai\AiJsonException',
        'stop_reason' => 'max_tokens',
        'json_error' => 'Control character error, possibly incorrectly encoded',
        'answer_length' => 46,
    ];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $log = [];

    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('wiki_enabled', '1');
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'test-key');
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->log[] = ['level' => $e->level, 'message' => $e->message, 'context' => $e->context];
        });
    }

    // ── The walk ──────────────────────────────────────────────────────────────

    public function test_one_bad_answer_does_not_stop_the_next_client(): void
    {
        [$bad, $good] = $this->clients(2);
        $before = $this->overview($bad)->body_md;
        $this->aiAnswers([$this->bad(), $this->good()]);

        try {
            $regen = app(WikiMaintainService::class)->run()['regen'];
        } catch (\Throwable $e) {
            $regen = $e::class;
        }

        $this->assertSame(['composed' => 1, 'failed' => 1, 'quarantined' => 0], $regen);
        $this->assertSame(['failed', 'completed'], $this->composeStatuses());
        $this->assertSame('Two servers.', $this->overview($good)->body_md);
        $this->assertSame($before, $this->overview($bad)->body_md);
        $this->assertMaintain('completed', ['stale', 'contradictions', 'lint', 'open_tickets', 'regen'], null, $regen);
    }

    public function test_it_stops_after_three_failed_clients_in_a_row(): void
    {
        $this->clients(5);
        $this->aiAnswers([$this->good(), $this->bad(), $this->bad(), $this->bad(), $this->good()]);

        app(WikiMaintainService::class)->run();

        $this->assertCount(4, $this->sent);
        $this->assertMaintain(
            'failed',
            ['stale', 'contradictions', 'lint', 'open_tickets'],
            [['stage' => 'regen', 'message' => '3 failed clients with no success between them']],
            ['composed' => 1, 'failed' => 3, 'quarantined' => 0, 'stopped' => '3 failed clients with no success between them'],
        );
    }

    public function test_it_stops_after_ten_failed_clients_in_total(): void
    {
        $this->clients(16);
        $three = [$this->bad(), $this->bad(), $this->good()];
        $this->aiAnswers([...$three, ...$three, ...$three, ...$three, ...$three, $this->good()]);

        app(WikiMaintainService::class)->run();

        // Four times two failures and a success, then two more failures.
        $this->assertCount(14, $this->sent);
        $this->assertMaintain(
            'failed',
            ['stale', 'contradictions', 'lint', 'open_tickets'],
            [['stage' => 'regen', 'message' => '10 failed clients in total']],
            ['composed' => 4, 'failed' => 10, 'quarantined' => 0, 'stopped' => '10 failed clients in total'],
        );
    }

    public function test_an_answer_of_the_wrong_shape_does_not_stop_the_next_client(): void
    {
        $this->clients(2);
        // Valid JSON, but the text is a list. PHP's warning becomes an ErrorException, which is no RuntimeException.
        $this->aiAnswers([$this->answer('{"overview_md": ["a"]}', 'end_turn', 200, 30), $this->good()]);

        try {
            $regen = app(WikiMaintainService::class)->run()['regen'];
        } catch (\Throwable $e) {
            $regen = $e::class;
        }

        $this->assertSame(['composed' => 1, 'failed' => 1, 'quarantined' => 0], $regen);
        $this->assertSame(['failed', 'completed'], $this->composeStatuses());
        $this->assertEquals(['input' => 200, 'output' => 30], WikiRun::where('run_type', 'compose')->orderBy('id')->first()->ai_tokens_used);
    }

    public function test_a_type_error_does_not_stop_the_next_client(): void
    {
        $this->clients(2);
        // The stop reason is a list, which the typed answer object refuses: an Error, not an Exception.
        $answer = json_decode((string) $this->good()->getBody(), true);
        $this->aiAnswers([new Response(200, [], json_encode(['stop_reason' => ['a']] + $answer)), $this->good()]);

        try {
            $regen = app(WikiMaintainService::class)->run()['regen'];
        } catch (\Throwable $e) {
            $regen = $e::class;
        }

        $this->assertSame(['composed' => 1, 'failed' => 1, 'quarantined' => 0], $regen);
        $this->assertSame(['failed', 'completed'], $this->composeStatuses());
        $this->assertSame(['TypeError'], array_column(array_column($this->failureLines(), 'context'), 'message'));
    }

    public function test_when_both_limits_are_reached_at_once_the_first_one_is_named(): void
    {
        Setting::setValue('wiki_maintain_max_failed_total', '3');
        $this->clients(3);
        $this->aiAnswers([$this->bad(), $this->bad(), $this->bad()]);

        $regen = app(WikiMaintainService::class)->run()['regen'];

        $this->assertSame('3 failed clients with no success between them', $regen['stopped'] ?? null);
    }

    public function test_the_number_in_a_row_comes_from_config(): void
    {
        Setting::setValue('wiki_maintain_max_failed_in_row', '2');
        $this->clients(4);
        $this->aiAnswers([$this->bad(), $this->bad(), $this->good(), $this->good()]);

        $regen = app(WikiMaintainService::class)->run()['regen'];

        $this->assertSame('2 failed clients with no success between them', $regen['stopped'] ?? null);
        $this->assertCount(2, $this->sent);
    }

    public function test_the_number_in_total_comes_from_config(): void
    {
        Setting::setValue('wiki_maintain_max_failed_total', '2');
        $this->clients(4);
        $this->aiAnswers([$this->bad(), $this->good(), $this->bad(), $this->good()]);

        $regen = app(WikiMaintainService::class)->run()['regen'];

        $this->assertSame('2 failed clients in total', $regen['stopped'] ?? null);
        $this->assertCount(3, $this->sent);
    }

    public function test_a_skipped_client_neither_adds_to_the_first_count_nor_resets_it(): void
    {
        $clients = $this->clients(6);
        WikiFact::where('client_id', $clients[1]->id)->delete(); // nothing to compose
        $this->aiAnswers([$this->good(), $this->bad(), $this->bad(), $this->bad(), $this->good()]);
        app(WikiOverviewComposer::class)->compose($clients[3]); // its facts have not changed when the walk comes

        $regen = app(WikiMaintainService::class)->run()['regen'];

        $this->assertSame(['composed' => 0, 'failed' => 3, 'quarantined' => 0, 'stopped' => '3 failed clients with no success between them'], $regen);
    }

    public function test_a_quarantined_client_neither_adds_to_the_first_count_nor_resets_it(): void
    {
        $this->clients(6);
        $quarantined = $this->answer('{"overview_md": ""}');
        $this->aiAnswers([$this->bad(), $quarantined, $this->bad(), $quarantined, $this->bad(), $this->good()]);

        $regen = app(WikiMaintainService::class)->run()['regen'];

        $this->assertSame(['composed' => 0, 'failed' => 3, 'quarantined' => 2, 'stopped' => '3 failed clients with no success between them'], $regen);
        $this->assertSame(['failed', 'quarantined', 'failed', 'quarantined', 'failed'], $this->composeStatuses());
    }

    public function test_the_daily_token_limit_ends_the_walk_and_the_row_says_so(): void
    {
        Setting::setValue('wiki_daily_token_limit', '120');
        $this->clients(2);
        $this->aiAnswers([$this->bad(), $this->good()]);

        $exit = Artisan::call('wiki:maintain');

        $regen = ['composed' => 0, 'failed' => 1, 'quarantined' => 0, 'skipped' => 'budget'];
        $this->assertMaintain('completed', ['stale', 'contradictions', 'lint', 'open_tickets', 'regen'], null, $regen);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Overview rebuild did not cover every client: daily wiki token budget reached.', Artisan::output());
    }

    public function test_a_night_that_starts_at_the_daily_token_limit_makes_no_ai_call_and_says_so(): void
    {
        Setting::setValue('wiki_daily_token_limit', '120');
        [$client] = $this->clients(2);
        $this->aiAnswers([$this->good(), $this->good()]);
        app(WikiOverviewComposer::class)->compose($client);
        $regen = ['composed' => 0, 'failed' => 0, 'quarantined' => 0, 'skipped' => 'budget'];

        $this->assertEquals($regen, app(WikiMaintainService::class)->run()['regen']);
        $exit = Artisan::call('wiki:maintain');

        $this->assertMaintain('completed', ['stale', 'contradictions', 'lint', 'open_tickets', 'regen'], null, $regen);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Overview rebuild did not cover every client: daily wiki token budget reached.', Artisan::output());
        $this->assertCount(1, $this->sent);
    }

    // ── The answer's length ───────────────────────────────────────────────────

    public function test_an_answer_as_long_as_the_limit_is_written(): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([$this->answerOfLength(4_096)]);

        app(WikiMaintainService::class)->run();

        $this->assertSame(['completed'], $this->composeStatuses());
        $this->assertSame($this->words(4_096), $this->overview($client)->body_md);
    }

    public function test_an_answer_cut_at_the_limit_closes_the_row_as_failed_and_keeps_the_old_overview(): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([$this->good(), $this->answerOfLength(4_097)]);
        app(WikiOverviewComposer::class)->compose($client);
        $before = $this->overview($client);
        $this->fact(WikiPage::forClient($client->id)->where('slug', 'infrastructure')->sole(), 'Three servers');

        app(WikiMaintainService::class)->run();

        $this->assertSame(['completed', 'failed'], $this->composeStatuses());
        $this->assertSame('max_tokens', WikiRun::where('run_type', 'compose')->orderByDesc('id')->first()->errors[0]['stop_reason']);
        $this->assertSame('Two servers.', $this->overview($client)->body_md);
        $this->assertSame($before->meta, $this->overview($client)->meta);
    }

    // ── A sweep that throws ───────────────────────────────────────────────────

    public function test_a_sweep_that_throws_closes_the_row_and_the_exception_goes_on(): void
    {
        [$client] = $this->clients(1);
        $page = WikiPage::forClient($client->id)->where('kind', WikiPageKind::Environment->value)->first();
        $this->fact($page, 'Two servers, both old');
        $thrown = new \TypeError(self::CLIENT_NAME.' '.self::ANSWER_TEXT); // an Error, not an Exception
        $this->mock(WikiFactService::class)->shouldReceive('markDisputed')->andThrow($thrown);
        $this->aiAnswers([]);

        try {
            Artisan::call('wiki:maintain');
            $caught = null;
        } catch (\Throwable $e) {
            $caught = $e;
        }

        $this->assertSame($thrown, $caught);
        $this->assertMaintain('failed', ['stale'], [['stage' => 'contradictions', 'message' => 'TypeError']], null);
        $this->assertEquals(['stale' => ['total' => 0, 'by_client' => []]], WikiRun::where('run_type', 'maintain')->sole()->stage_results);
        $this->assertNothingPrivate();
    }

    // ── The log, the client's row, the tokens ─────────────────────────────────

    public function test_what_is_logged_and_stored_about_a_failure(): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([$this->bad()]);

        app(WikiMaintainService::class)->run();

        $this->assertSame([['level' => 'warning', 'message' => '[WikiOverview] Compose failed', 'context' => ['client_id' => $client->id] + self::BAD_REASON]], $this->failureLines());
        $run = WikiRun::where('run_type', 'compose')->sole();
        $this->assertSame('failed', $run->status->value);
        $this->assertEquals([['stage' => 'compose'] + self::BAD_REASON], $run->errors);
        $this->assertNothingPrivate();
    }

    public function test_another_failure_is_named_by_its_class_and_not_by_its_message(): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([new Response(500, [], self::CLIENT_NAME.' '.self::ANSWER_TEXT)]);

        app(WikiMaintainService::class)->run();

        $reason = ['message' => 'GuzzleHttp\Exception\ServerException HTTP 500'];
        $this->assertSame([['level' => 'warning', 'message' => '[WikiOverview] Compose failed', 'context' => ['client_id' => $client->id] + $reason]], $this->failureLines());
        $run = WikiRun::where('run_type', 'compose')->sole();
        $this->assertSame('failed', $run->status->value);
        $this->assertEquals([['stage' => 'compose'] + $reason], $run->errors);
        $this->assertNull($run->ai_tokens_used); // no answer, so no tokens are known
        $this->assertNothingPrivate();
    }

    public function test_a_failure_before_the_run_row_exists_is_logged_and_thrown_as_it_is(): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([]);
        $thrown = new \LogicException(self::CLIENT_NAME);
        WikiFact::retrieved(fn () => throw $thrown);

        try {
            app(WikiOverviewComposer::class)->compose($client);
            $caught = null;
        } catch (\Throwable $e) {
            $caught = $e;
        }

        $this->assertSame($thrown, $caught);
        $this->assertSame([['client_id' => $client->id, 'message' => 'LogicException']], array_column($this->failureLines(), 'context'));
        $this->assertSame([], $this->composeStatuses());
        $this->assertNothingPrivate();
    }

    /** @return array<string, array{\Throwable}> */
    public static function logFailures(): array
    {
        return [
            'an exception' => [new \UnexpectedValueException('The log cannot be written')],
            'an error' => [new \TypeError('The log cannot be written')],
        ];
    }

    #[DataProvider('logFailures')]
    public function test_a_log_that_throws_neither_leaves_the_row_open_nor_hides_the_failure(\Throwable $logFailure): void
    {
        [$client] = $this->clients(1);
        $this->aiAnswers([$this->bad(200, 30)]);
        Event::listen(MessageLogged::class, function (MessageLogged $e) use ($logFailure) {
            if (str_starts_with($e->message, '[WikiOverview]')) {
                throw $logFailure;
            }
        });

        try {
            app(WikiOverviewComposer::class)->compose($client);
            $caught = null;
        } catch (\Throwable $e) {
            $caught = $e::class;
        }

        $this->assertSame('App\Services\Ai\AiJsonException', $caught);
        $this->assertSame(['failed'], $this->composeStatuses());
        $this->assertSame(230, WikiBudget::tokensUsedToday());
    }

    public function test_two_composed_clients_in_one_walk_each_carry_only_their_own_tokens(): void
    {
        $this->clients(2);
        $this->aiAnswers([$this->good(100, 20), $this->good(400, 50)]);

        app(WikiMaintainService::class)->run();

        $this->assertEquals(
            [['input' => 100, 'output' => 20], ['input' => 400, 'output' => 50]],
            WikiRun::where('run_type', 'compose')->orderBy('id')->get()->pluck('ai_tokens_used')->all(),
        );
        $this->assertSame(570, WikiBudget::tokensUsedToday());
    }

    public function test_each_run_carries_only_its_own_tokens_and_a_failed_or_quarantined_one_too(): void
    {
        $this->clients(4);
        $quarantined = $this->answer('{"overview_md": ""}', 'end_turn', 800, 60);
        $this->aiAnswers([$this->good(100, 20), $this->bad(200, 30), $quarantined, $this->good(400, 50)]);

        app(WikiMaintainService::class)->run();

        $this->assertEquals(
            [['input' => 100, 'output' => 20], ['input' => 200, 'output' => 30], ['input' => 800, 'output' => 60], ['input' => 400, 'output' => 50]],
            WikiRun::where('run_type', 'compose')->orderBy('id')->get()->pluck('ai_tokens_used')->all(),
        );
        $this->assertSame(1660, WikiBudget::tokensUsedToday());
    }

    // ── The command and the two other callers ─────────────────────────────────

    public function test_the_command_says_how_many_failed(): void
    {
        $this->clients(2);
        $this->aiAnswers([$this->bad(), $this->good()]);

        $exit = Artisan::call('wiki:maintain');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1 overviews regenerated · 1 overviews failed', $output);
        $this->assertStringNotContainsString('Overview rebuild', $output);
    }

    public function test_the_command_fails_when_failures_stopped_it(): void
    {
        $this->clients(4);
        $this->aiAnswers([$this->bad(), $this->bad(), $this->bad(), $this->good()]);

        $exit = Artisan::call('wiki:maintain');
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('0 overviews regenerated · 3 overviews failed', $output);
        $this->assertStringContainsString('Overview rebuild stopped for this run: 3 failed clients with no success between them.', $output);
    }

    public function test_the_job_and_the_overview_command_still_throw_and_the_row_is_closed(): void
    {
        [$client] = $this->clients(2);
        $this->aiAnswers([$this->bad(), $this->bad(), $this->good()]);
        $callers = [
            fn () => (new ComposeClientOverview($client->id))->handle(app(WikiOverviewComposer::class)),
            fn () => Artisan::call('wiki:overview', ['--all' => true]),
        ];

        $messages = [];
        foreach ($callers as $call) {
            try {
                $call();
                $messages[] = 'no exception';
            } catch (\Throwable $e) {
                $messages[] = $e::class.': '.$e->getMessage();
            }
        }

        $this->assertSame(array_fill(0, 2, 'App\Services\Ai\AiJsonException: Failed to parse JSON from AI response'), $messages);
        $this->assertSame(['failed', 'failed'], $this->composeStatuses());
        $this->assertCount(2, $this->sent); // wiki:overview --all still ends at the first failure
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return list<Client> each with an overview page and one fact */
    private function clients(int $count): array
    {
        return array_map(function () {
            $client = Client::factory()->create(['name' => self::CLIENT_NAME]);
            WikiPage::factory()->forClient($client)->create(['slug' => 'overview', 'kind' => WikiPageKind::Overview]);
            $page = WikiPage::factory()->forClient($client)->create(['slug' => 'infrastructure', 'kind' => WikiPageKind::Environment]);
            $this->fact($page, 'Two servers');

            return $client;
        }, range(1, $count));
    }

    private function fact(WikiPage $page, string $statement): void
    {
        WikiFact::factory()->create([
            'scope' => WikiScope::Client, 'client_id' => $page->client_id, 'page_id' => $page->id, 'section_anchor' => 'assets',
            'subject_key' => 'servers', 'statement' => $statement, 'status' => WikiFactStatus::Confirmed, 'source_type' => WikiFactSource::Sync,
        ]);
    }

    /** One AI client for the whole test, with its real counters and no network. */
    private function aiAnswers(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient(http: new GuzzleClient(['handler' => $stack])));
    }

    private function good(int $input = 100, int $output = 20): Response
    {
        return $this->answer('{"overview_md": "Two servers."}', 'end_turn', $input, $output);
    }

    private function bad(int $input = 100, int $output = 20): Response
    {
        return $this->answer(self::BAD, 'max_tokens', $input, $output);
    }

    private function answer(string $text, string $stopReason = 'end_turn', int $input = 100, int $output = 20): Response
    {
        return new Response(200, [], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'test-model',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stopReason, 'stop_sequence' => null,
            'usage' => ['input_tokens' => $input, 'output_tokens' => $output],
        ]));
    }

    /** An answer of so many words, one token each, cut off at the limit that the request sends. */
    private function answerOfLength(int $words): \Closure
    {
        return function (RequestInterface $request) use ($words): Response {
            $limit = json_decode((string) $request->getBody(), true)['max_tokens'];

            return $words > $limit
                ? $this->answer('{"overview_md": "'.$this->words($limit), 'max_tokens', 100, $limit)
                : $this->answer('{"overview_md": "'.$this->words($words).'"}', 'end_turn', 100, $words);
        };
    }

    private function words(int $count): string
    {
        return implode(' ', array_fill(0, $count, 'server'));
    }

    private function overview(Client $client): WikiPage
    {
        return WikiPage::forClient($client->id)->where('kind', WikiPageKind::Overview->value)->sole();
    }

    /** @return list<string> */
    private function composeStatuses(): array
    {
        return WikiRun::where('run_type', 'compose')->orderBy('id')->get()->map(fn (WikiRun $r) => $r->status->value)->all();
    }

    private function assertMaintain(string $status, array $stages, ?array $errors, ?array $regen): void
    {
        $run = WikiRun::where('run_type', 'maintain')->sole();
        $this->assertSame($status, $run->status->value);
        $this->assertSame($stages, $run->stages_completed);
        $this->assertEquals($errors, $run->errors);
        $this->assertEquals($regen, $run->stage_results['regen'] ?? null);
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> */
    private function failureLines(): array
    {
        return array_values(array_filter($this->log, fn (array $line) => str_starts_with($line['message'], '[WikiOverview]')));
    }

    /** Neither the answer's text nor the client's name, in the log at any level or in any run row. */
    private function assertNothingPrivate(): void
    {
        // json_encode() does not write an exception's message, but the log file would show it.
        array_walk_recursive($this->log, fn ($value) => $this->assertFalse($value instanceof \Throwable, 'An exception in a log line'));
        $written = json_encode([$this->log, WikiRun::all()->toArray()], JSON_THROW_ON_ERROR);
        foreach ([self::CLIENT_NAME, self::ANSWER_TEXT] as $private) {
            $this->assertSame(0, substr_count($written, $private), $private);
        }
    }
}
