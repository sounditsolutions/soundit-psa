<?php

namespace Tests\Feature\Triage;

use App\Enums\TicketStatus;
use App\Jobs\RunTriagePipeline;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TriageRun;
use App\Models\User;
use App\Services\TicketService;
use App\Services\Triage\TriagePipeline;
use App\Support\TriageConfig;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What TriagePipeline logs and stores for a failure, and what the catch in RunTriagePipeline logs and
 * throws, holds the error's class, and a database error's codes, but none of its text. For an error
 * that the framework wrapped in a DeadlockException, they are the class and codes of the wrapped error.
 * An error in the job's first step, which locks the ticket, and the log lines of other triage classes
 * can still hold the text.
 */
class TriageErrorTextTest extends TestCase
{
    use RefreshDatabase;

    private const DATABASE_ERROR = QueryException::class.' 23000/1062';

    private Ticket $ticket;

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $log = [];

    /** @var array<string, \Throwable> log message => what is thrown right after it is written */
    private array $throwAt = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ai.api_key' => null]);
        $this->ticket = Ticket::factory()->create([
            'client_id' => null, 'contact_id' => null, 'status' => TicketStatus::New,
            'subject' => 'please look', 'description' => 'it is slow',
        ])->fresh();
        Log::listen(function ($m): void {
            $this->log[] = ['level' => $m->level, 'message' => $m->message, 'context' => $m->context];
            if ($error = $this->throwAt[$m->message] ?? null) {
                throw $error;
            }
        });
    }

    private static function databaseError(): QueryException
    {
        $cause = new \PDOException("SQLSTATE[23000]: 1062 Duplicate entry 'dana@example.test'");
        $cause->errorInfo = ['23000', 1062, "Duplicate entry 'dana@example.test'"];

        return new QueryException('mysql', 'update people set first_name = ?, email = ?', ['Dana', 'dana@example.test'], $cause);
    }

    /** The only errors the framework wraps in a DeadlockException are deadlocks and the like. */
    private static function deadlock(): DeadlockException
    {
        $text = 'Deadlock found when trying to get lock; try restarting transaction';
        $cause = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 '.$text);
        $cause->errorInfo = ['40001', 1213, $text];
        $query = new QueryException('mysql', 'update people set first_name = ?', ['Dana'], $cause);

        return new DeadlockException($query->getMessage(), 0, $query);
    }

    /** @return array<string, array{\Throwable, string, string}> the error, how it is logged, and its short form in the stored line */
    public static function errors(): array
    {
        return [
            'a database error' => [self::databaseError(), self::DATABASE_ERROR, 'QueryException 23000/1062'],
            'a deadlock in a nested transaction' => [self::deadlock(), QueryException::class.' 40001/1213', 'QueryException 40001/1213'],
            'another error' => [new \DomainException('No answer for Dana, dana@example.test'), \DomainException::class, 'DomainException'],
        ];
    }

    /** An exception in a log line is written with its text, its trace and its previous errors, so it is read that way here. */
    private function assertNoErrorText(): void
    {
        $context = $this->log;
        array_walk_recursive($context, function (&$value): void {
            $value = $value instanceof \Throwable ? (string) $value : $value;
        });
        $written = json_encode([$context, DB::table('triage_runs')->get(), DB::table('failed_jobs')->get()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (['dana', 'example.test', 'duplicate entry', 'update people', 'no answer', 'deadlock found'] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $written);
        }
    }

    private function contextOf(string $message): array
    {
        $lines = array_values(array_filter($this->log, fn ($line) => $line['message'] === $message));
        $this->assertCount(1, $lines, $message);
        $this->assertSame('error', $lines[0]['level']);

        return $lines[0]['context'];
    }

    #[DataProvider('errors')]
    public function test_a_failed_step(\Throwable $error, string $described, string $short): void
    {
        $this->throwAt = ['[Triage] Starting stage: contact_resolution' => $error];

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Stage failed: contact_resolution'));
        $this->assertEquals([['stage' => 'contact_resolution', 'message' => 'Contact resolution failed ('.$short.')']], $run->errors);
        $this->assertSame([$this->ticket->id, 'completed'], [$run->ticket_id, $run->status]);
        $this->assertNoErrorText();
    }

    #[DataProvider('errors')]
    public function test_a_failed_run(\Throwable $error, string $described, string $short): void
    {
        $this->throwAt = ['[Triage] Skipping classification — AI not configured' => $error];

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Pipeline failed'));
        $this->assertEquals([['stage' => 'pipeline', 'message' => 'Triage failed ('.$short.')']], $run->errors);
        $this->assertSame([$this->ticket->id, 'failed'], [$run->ticket_id, $run->status]);
        $this->assertNoErrorText();
    }

    #[DataProvider('errors')]
    public function test_a_junk_ticket_that_cannot_be_closed(\Throwable $error, string $described, string $short): void
    {
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
        $this->assertNotNull(TriageConfig::systemUserId());
        $this->ticket->update(['subject' => 'Automatic reply: away', 'description' => 'I am currently out of the office']);
        $this->mock(TicketService::class)->shouldReceive('changeStatus')->once()->andThrow($error);

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Failed to close junk ticket'));
        $this->assertEquals([['stage' => 'junk_filter', 'message' => 'Junk filter failed ('.$short.')']], $run->errors);
        $this->assertNoErrorText();
    }

    /** Through a real queue worker, which logs what the job throws. */
    #[DataProvider('errors')]
    public function test_a_failed_job_is_tried_twice(\Throwable $error, string $described, string $short): void
    {
        $this->mock(TriagePipeline::class)->shouldReceive('run')->twice()->andThrow($error);
        DB::table('jobs')->delete();
        RunTriagePipeline::dispatch($this->ticket->id)->onConnection('database');
        $this->assertSame(1, DB::table('jobs')->count());

        foreach ([1, 0] as $left) {
            $this->log = [];
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

            $this->assertSame($left, DB::table('jobs')->count());
            $this->assertSame(['ticket_id' => $this->ticket->id, 'mode' => 'triage', 'error' => $described], $this->contextOf('[Triage] Job failed'));
            $thrown = array_filter(array_map(fn ($line) => $line['context']['exception'] ?? null, $this->log));
            $this->assertSame(
                $left ? [[\RuntimeException::class, 'Triage job failed: '.$described]] : [],
                array_values(array_map(fn (\Throwable $e) => [$e::class, $e->getMessage()], $thrown)),
            );
            $this->assertNoErrorText();
        }
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /** With two jobs waiting, a worker that goes on would take the second one too. No memory limit: that would stop it as well. */
    #[DataProvider('lostConnections')]
    public function test_the_worker_stops_only_after_a_lost_connection(string $text, int $jobsRun): void
    {
        $runs = 0;
        $this->mock(TriagePipeline::class)->shouldReceive('run')->andReturnUsing(function () use (&$runs, $text): never {
            $runs++;
            throw new QueryException('mysql', 'select 1 from people where email = ?', ['dana@example.test'], new \PDOException($text));
        });
        DB::table('jobs')->delete();
        $second = Ticket::factory()->create();
        DB::table('jobs')->delete();
        foreach ([$this->ticket, $second] as $ticket) {
            RunTriagePipeline::dispatch($ticket->id)->onConnection('database');
        }
        $this->log = [];

        $this->artisan('queue:work', ['connection' => 'database', '--max-jobs' => 2, '--memory' => 0, '--stop-when-empty' => true, '--sleep' => 0]);

        $this->assertSame($jobsRun, $runs);
        $this->assertNoErrorText();
    }

    /** @return array<string, array{string, int}> */
    public static function lostConnections(): array
    {
        return [
            'lost' => ['SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 1],
            'lost, other words' => ['SQLSTATE[HY000]: General error: Error while sending QUERY packet', 1],
            'not lost' => ['SQLSTATE[HY000]: General error: 1 no answer', 2],
        ];
    }

    /** The job asks the bound check, as the worker does. It asks about the error it caught, not about that error's previous one. */
    #[DataProvider('errorsForTheBoundCheck')]
    public function test_the_job_asks_the_check_the_worker_uses(\Throwable $caught, string $thrown): void
    {
        $this->app->instance(LostConnectionDetector::class, new class implements LostConnectionDetector
        {
            public function causedByLostConnection(\Throwable $e): bool
            {
                return str_contains($e->getMessage(), 'proxy closed');
            }
        });
        $this->mock(TriagePipeline::class)->shouldReceive('run')->andThrow($caught);
        $job = (new RunTriagePipeline($this->ticket->id))->withFakeQueueInteractions();

        try {
            $job->handle(app(TriagePipeline::class));
            $this->fail('nothing thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame($thrown, $e->getMessage());
        }
    }

    /** @return array<string, array{\Throwable, string}> */
    public static function errorsForTheBoundCheck(): array
    {
        return [
            'the caught error matches' => [new \PDOException('proxy closed for Dana', 0, new \LogicException('another text')), 'Triage job failed: PDOException ("Lost connection" check matched)'],
            'only the previous error matches' => [new \PDOException('another text', 0, new \LogicException('proxy closed for Dana')), 'Triage job failed: PDOException'],
        ];
    }

    public function test_a_wrapped_deadlock_shows_the_codes_of_the_original(): void
    {
        $driver = new \PDOException('Dana');
        $driver->errorInfo = ['40001', 1213, 'Dana'];
        $query = new QueryException('mariadb', 'update people set email = ?', ['dana@example.test'], $driver);

        $this->assertSame(QueryException::class.' 40001/1213', TriagePipeline::describeError(new DeadlockException('Dana', 0, $query)));
        // Two nested transactions wrap it twice.
        $this->assertSame(QueryException::class.' 40001/1213', TriagePipeline::describeError(new DeadlockException('Dana', 0, new DeadlockException('Dana', 0, $query))));
        $this->assertSame(DeadlockException::class, TriagePipeline::describeError(new DeadlockException('Dana')));
        $this->assertSame(\PDOException::class, TriagePipeline::describeError(new \PDOException('Dana')));
        // A refused connection has a list of codes, like a failed query.
        $refused = new \PDOException('Dana', 2002);
        $refused->errorInfo = ['HY000', 2002, 'Dana'];
        $this->assertSame(\PDOException::class.' HY000/2002', TriagePipeline::describeError($refused));
        $this->assertSame(QueryException::class.' HY000/2002', TriagePipeline::describeError(new QueryException('mariadb', 'select 1', [], $refused)));
        // Without a list, the error's own code is shown.
        $noList = new \PDOException('Dana', 2002);
        $this->assertSame(\PDOException::class.' 2002', TriagePipeline::describeError($noList));
        $this->assertSame(QueryException::class.' 2002', TriagePipeline::describeError(new QueryException('mariadb', 'select 1', [], $noList)));
        // The code of an ordinary error is not a database code.
        $this->assertSame(\RuntimeException::class, TriagePipeline::describeError(new \RuntimeException('Dana', 529)));
    }

    public function test_an_unnamed_class_shows_no_file_path(): void
    {
        $this->assertSame('DomainException@anonymous', TriagePipeline::describeError(new class('Dana') extends \DomainException {}));
        $this->assertSame('PDOException@anonymous 2002', TriagePipeline::describeError(new class('Dana', 2002) extends \PDOException {}));
    }

    public function test_the_ticket_page_counts_the_errors(): void
    {
        $this->throwAt = [
            '[Triage] Starting stage: contact_resolution' => self::databaseError(),
            '[Triage] Starting stage: junk_filter' => new \DomainException('No answer for Dana'),
        ];
        app(TriagePipeline::class)->run($this->ticket);
        $this->throwAt = [];

        $this->actingAs(User::factory()->create())->get(route('tickets.show', $this->ticket))
            ->assertOk()->assertSee('2 error(s)')->assertDontSee('Dana');
    }

    /** The activity list prints what a failed run has stored. */
    public function test_the_activity_list_names_the_step_and_the_class(): void
    {
        $client = Client::factory()->create();
        $this->ticket->update(['client_id' => $client->id]);
        $this->throwAt = [
            '[Triage] Starting stage: contact_resolution' => new \DomainException('No answer for Dana'),
            '[Triage] Skipping classification — AI not configured' => self::databaseError(),
        ];
        app(TriagePipeline::class)->run($this->ticket);
        $this->throwAt = [];

        $this->actingAs(User::factory()->create());
        foreach ([route('dashboard.activity', ['types' => 'triage']), route('clients.activity', [$client, 'types' => 'triage'])] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Dana')
                ->assertSee('Contact resolution failed (DomainException); Triage failed (QueryException 23000/1062)');
        }
    }

    public function test_the_fixed_text_of_the_check_before_the_run_stays(): void
    {
        Setting::setValue('triage_daily_token_limit', '1');
        TriageRun::create(['ticket_id' => $this->ticket->id, 'mode' => 'triage', 'status' => 'completed', 'ai_tokens_used' => ['input_tokens' => 5, 'output_tokens' => 0]]);

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertEquals([['stage' => 'pre_check', 'message' => 'Daily token limit exceeded']], $run->errors);
    }
}
