<?php

namespace Tests\Feature\Triage;

use App\Enums\TicketStatus;
use App\Jobs\RunTriagePipeline;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TriageRun;
use App\Models\User;
use App\Services\TicketService;
use App\Services\Triage\TriagePipeline;
use App\Support\TriageConfig;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A failed triage step leaves the error's class, and a database error's codes, but none of its text. */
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

    /** @return array<string, array{\Throwable, string}> */
    public static function errors(): array
    {
        return [
            'a database error' => [self::databaseError(), self::DATABASE_ERROR],
            'another error' => [new \DomainException('No answer for Dana, dana@example.test'), \DomainException::class],
        ];
    }

    /** An exception in a log line is written with its text, its trace and its previous errors, so it is read that way here. */
    private function assertNoErrorText(): void
    {
        $context = $this->log;
        array_walk_recursive($context, function (&$value): void {
            $value = $value instanceof \Throwable ? (string) $value : $value;
        });
        $written = json_encode([$context, DB::table('triage_runs')->get(), DB::table('failed_jobs')->get()], JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach (['dana', 'example.test', 'duplicate entry', 'update people', 'no answer'] as $text) {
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
    public function test_a_failed_step(\Throwable $error, string $described): void
    {
        $this->throwAt = ['[Triage] Starting stage: contact_resolution' => $error];

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Stage failed: contact_resolution'));
        $this->assertEquals([['stage' => 'contact_resolution', 'message' => $described]], $run->errors);
        $this->assertSame([$this->ticket->id, 'completed'], [$run->ticket_id, $run->status]);
        $this->assertNoErrorText();
    }

    #[DataProvider('errors')]
    public function test_a_failed_run(\Throwable $error, string $described): void
    {
        $this->throwAt = ['[Triage] Skipping classification — AI not configured' => $error];

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Pipeline failed'));
        $this->assertEquals([['stage' => 'pipeline', 'message' => $described]], $run->errors);
        $this->assertSame([$this->ticket->id, 'failed'], [$run->ticket_id, $run->status]);
        $this->assertNoErrorText();
    }

    #[DataProvider('errors')]
    public function test_a_junk_ticket_that_cannot_be_closed(\Throwable $error, string $described): void
    {
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
        $this->assertNotNull(TriageConfig::systemUserId());
        $this->ticket->update(['subject' => 'Automatic reply: away', 'description' => 'I am currently out of the office']);
        $this->mock(TicketService::class)->shouldReceive('changeStatus')->once()->andThrow($error);

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => $described], $this->contextOf('[Triage] Failed to close junk ticket'));
        $this->assertEquals([['stage' => 'junk_filter', 'message' => $described]], $run->errors);
        $this->assertNoErrorText();
    }

    /** Through a real queue worker, which logs what the job throws. */
    #[DataProvider('errors')]
    public function test_a_failed_job_is_tried_twice(\Throwable $error, string $described): void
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
            $this->assertSame($left, count(array_filter($this->log, fn ($line) => ($line['context']['exception'] ?? null) instanceof \RuntimeException)));
            $this->assertNoErrorText();
        }
        $this->assertSame(0, DB::table('failed_jobs')->count());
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
    public function test_the_activity_list_prints_the_class_of_the_error(): void
    {
        $this->throwAt = ['[Triage] Skipping classification — AI not configured' => self::databaseError()];
        app(TriagePipeline::class)->run($this->ticket);
        $this->throwAt = [];

        $this->actingAs(User::factory()->create())->get(route('dashboard.activity', ['types' => 'triage']))
            ->assertOk()->assertSee(self::DATABASE_ERROR)->assertDontSee('Dana');
    }

    public function test_the_fixed_text_of_the_check_before_the_run_stays(): void
    {
        Setting::setValue('triage_daily_token_limit', '1');
        TriageRun::create(['ticket_id' => $this->ticket->id, 'mode' => 'triage', 'status' => 'completed', 'ai_tokens_used' => ['input_tokens' => 5, 'output_tokens' => 0]]);

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertEquals([['stage' => 'pre_check', 'message' => 'Daily token limit exceeded']], $run->errors);
    }
}
