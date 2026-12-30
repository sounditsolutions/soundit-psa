<?php

namespace Tests\Feature\Wiki;

use App\Enums\WikiComposeOutcome;
use App\Jobs\ComposeClientOverview;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Wiki\WikiOverviewComposer;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class WikiOverviewJobAndCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValue('wiki_enabled', '1');
    }

    public function test_job_invokes_composer(): void
    {
        $client = Client::factory()->create();
        $this->mock(WikiOverviewComposer::class, fn (MockInterface $m) => $m->shouldReceive('compose')->once()
            ->with(\Mockery::on(fn ($c) => $c->id === $client->id))
            ->andReturn(WikiComposeOutcome::Composed));
        (new ComposeClientOverview($client->id))->handle(app(WikiOverviewComposer::class));
    }

    public function test_job_noop_when_client_missing(): void
    {
        // A deleted client between enqueue and run must not blow up; composer never called.
        $this->mock(WikiOverviewComposer::class, fn (MockInterface $m) => $m->shouldReceive('compose')->never());
        (new ComposeClientOverview(999999))->handle(app(WikiOverviewComposer::class));
    }

    public function test_the_job_has_its_own_time_limit_below_the_time_the_queue_gives_it_out_again(): void
    {
        config(['queue.connections.database.retry_after' => 90]);
        Queue::connection('database')->push(new ComposeClientOverview(1));
        $job = Queue::connection('database')->pop();

        $this->assertSame(80, $this->worker()->limitFor($job, new WorkerOptions(timeout: 30, maxTries: 2)));

        $this->travel(80)->seconds();
        $this->assertNull(Queue::connection('database')->pop());
    }

    public function test_a_job_stopped_at_the_limit_is_failed_and_not_given_out_again(): void
    {
        config(['queue.connections.database.retry_after' => 90]);
        Queue::connection('database')->push(new ComposeClientOverview(1));
        $job = Queue::connection('database')->pop();

        $failed = [];
        Event::listen(JobFailed::class, function (JobFailed $e) use (&$failed) {
            $failed[] = $e->exception::class;
        });

        $this->worker()->stopAtLimit($job, new WorkerOptions(timeout: 30, maxTries: 2));

        $this->travel(91)->seconds();
        $this->assertNull(Queue::connection('database')->pop()?->getRawBody());
        $this->assertSame([TimeoutExceededException::class], $failed);
    }

    public function test_command_all_composes_every_client(): void
    {
        Client::factory()->count(3)->create();
        $this->mock(WikiOverviewComposer::class, fn (MockInterface $m) => $m->shouldReceive('compose')->times(3)
            ->andReturn(WikiComposeOutcome::Composed));
        $this->artisan('wiki:overview', ['--all' => true])->assertExitCode(0);
    }

    public function test_command_single_client_composes_one(): void
    {
        $target = Client::factory()->create();
        Client::factory()->create(); // a second client that must NOT be composed
        $this->mock(WikiOverviewComposer::class, fn (MockInterface $m) => $m->shouldReceive('compose')->once()
            ->with(\Mockery::on(fn ($c) => $c->id === $target->id))
            ->andReturn(WikiComposeOutcome::Composed));
        $this->artisan('wiki:overview', ['client' => $target->id])->assertExitCode(0);
    }

    public function test_command_no_match_fails(): void
    {
        $this->mock(WikiOverviewComposer::class, fn (MockInterface $m) => $m->shouldReceive('compose')->never());
        $this->artisan('wiki:overview', ['client' => 999999])->assertExitCode(1);
    }

    /** The framework's worker, which runs its handler for the time limit but does not end the process. */
    private function worker(): Worker
    {
        return new class(app('queue'), app('events'), app(ExceptionHandler::class), fn () => false) extends Worker
        {
            public function limitFor(Job $job, WorkerOptions $options): int
            {
                return $this->timeoutForJob($job, $options);
            }

            public function stopAtLimit(Job $job, WorkerOptions $options): void
            {
                $before = pcntl_signal_get_handler(SIGALRM);
                $this->registerTimeoutHandler($job, $options);
                $this->resetTimeoutHandler();
                $handler = pcntl_signal_get_handler(SIGALRM);
                pcntl_signal(SIGALRM, $before);
                $handler();
            }

            public function kill($status = 0, $options = null, $reason = null): void {}
        };
    }
}
