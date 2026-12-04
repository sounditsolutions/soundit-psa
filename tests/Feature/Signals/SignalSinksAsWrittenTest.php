<?php

namespace Tests\Feature\Signals;

use App\Enums\FlagAttentionCategory;
use App\Enums\TechnicianRunState;
use App\Models\Setting;
use App\Models\SignalDestination;
use App\Models\SignalEvent;
use App\Models\SignalInboxEntry;
use App\Models\SignalRoute;
use App\Models\SignalRouteStep;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Agent\Escalation\EscalationNotifier;
use App\Services\EmailService;
use App\Services\Signals\SignalHub;
use App\Services\Signals\Sinks\WebhookSink;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\Notify\TeamsText;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\McpConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Feature\Agent\Escalation\OutboundScannerRemovedTest;
use Tests\TestCase;

/**
 * Card 2197PDm2, SignalHub follow-up to #8613: the operator removed the outbound
 * scanner from every outbound surface, so SignalHub stores the summary and the
 * allow-listed context values as written (summary still capped at 500 chars).
 *
 * Each sink test drives SignalHub::emit() through the real router and DeliverSignal
 * (QUEUE_CONNECTION=sync) to one sink's real output, using the two fixture
 * strings from OutboundScannerRemovedTest::outboundStrings(). The positive
 * control, test_the_wiki_redactor_still_flags_the_fixture, drives no sink: it
 * only shows that WikiRedactor::scan() still flags both strings, so on the
 * pre-removal tree each sink received "[detail withheld]" instead. All data is
 * synthetic.
 */
class SignalSinksAsWrittenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Load-path proof: these classes come from this tree, not a shared vendor's app/.
        foreach ([SignalHub::class, WebhookSink::class, EscalationNotifier::class, WikiRedactor::class] as $class) {
            $this->assertStringStartsWith(base_path('app/'), (new \ReflectionClass($class))->getFileName());
        }
        Http::preventStrayRequests();
    }

    /** Positive control: the scanner itself is unchanged and still flags both fixtures. */
    #[DataProviderExternal(OutboundScannerRemovedTest::class, 'outboundStrings')]
    public function test_the_wiki_redactor_still_flags_the_fixture(string $text): void
    {
        $this->assertContains('credential', array_column(app(WikiRedactor::class)->scan($text), 'class'));
    }

    /** EmailSink: the "Summary:" line of the email body carries the summary as written. */
    #[DataProviderExternal(OutboundScannerRemovedTest::class, 'outboundStrings')]
    public function test_email_sink_sends_the_summary_as_written(string $text): void
    {
        $this->routeTo('ticket.created', ['label' => 'Signal email', 'type' => 'email', 'address' => 'signals@example.com']);
        $bodies = [];
        $this->mock(EmailService::class, function (MockInterface $m) use (&$bodies): void {
            $m->shouldReceive('sendNew')->once()->andReturnUsing(function (string $to, string $subject, string $body) use (&$bodies) {
                $this->assertSame('signals@example.com', $to);
                $bodies[] = $body;

                return null;
            });
        });

        app(SignalHub::class)->emit('ticket.created', null, $text);

        $this->assertCount(1, $bodies);
        $this->assertContains('Summary: '.$text, explode("\n", $bodies[0]));
        $this->assertStringNotContainsString('[detail withheld]', $bodies[0]);
    }

    /** WebhookSink: the POSTed JSON payload's summary is the summary as written. */
    #[DataProviderExternal(OutboundScannerRemovedTest::class, 'outboundStrings')]
    public function test_webhook_sink_posts_the_summary_as_written(string $text): void
    {
        $history = $this->fakeWebhook();
        $this->routeTo('ticket.created', ['label' => 'Signal webhook', 'type' => 'webhook', 'address' => 'https://hooks.example.com/signal']);

        app(SignalHub::class)->emit('ticket.created', null, $text);

        $this->assertCount(1, $history);
        $this->assertSame('https://hooks.example.com/signal', (string) $history[0]['request']->getUri());
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame($text, $payload['summary']);
    }

    /** McpSink: the inbox payload's category (from context) is the value as written. */
    #[DataProviderExternal(OutboundScannerRemovedTest::class, 'outboundStrings')]
    public function test_mcp_sink_stores_the_context_category_as_written(string $text): void
    {
        McpConfig::rotateStaffToken(allowedTools: ['poll_signals'], label: 'signal-fixture');
        $this->routeTo('ticket.created', ['label' => 'Signal inbox', 'type' => 'mcp', 'mcp_token_label' => 'signal-fixture']);

        app(SignalHub::class)->emit('ticket.created', null, 'New ticket', ['category' => $text]);

        $entry = SignalInboxEntry::query()->sole();
        $this->assertSame($text, $entry->payload['category']);
    }

    /**
     * agent.flag_attention end to end (#8615 item 4): EscalationNotifier::notify()
     * emits the escaped blocker fragment, and an enabled webhook route POSTs it as
     * written. The fixtures contain none of the characters TeamsText::escape()
     * replaces, so the fragment equals the blocker.
     */
    #[DataProviderExternal(OutboundScannerRemovedTest::class, 'outboundStrings')]
    public function test_flag_attention_from_escalation_notifier_reaches_the_webhook_as_written(string $text): void
    {
        $history = $this->fakeWebhook();
        $this->routeTo('agent.flag_attention', ['label' => 'Signal webhook', 'type' => 'webhook', 'address' => 'https://hooks.example.com/signal']);
        $operator = User::factory()->create(['name' => 'Op Erator', 'email' => 'operator@example.com']);
        Setting::setValue('technician_escalation_judgment_user', (string) $operator->id);
        $ticket = Ticket::factory()->create(['subject' => 'Fixture subject']);
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => 'flag_attention',
            'content_hash' => str_repeat('c', 64), 'state' => TechnicianRunState::Flagged,
        ]);
        $this->mock(TeamsNotifier::class, fn (MockInterface $m) => $m->shouldReceive('post')->once()->andReturn(true));
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->once()->andReturn(null));

        $this->assertSame($text, TeamsText::escape($text));

        app(EscalationNotifier::class)->notify($ticket, $run, FlagAttentionCategory::NeedsDecision, $text);

        $event = SignalEvent::query()->where('type_key', 'agent.flag_attention')->sole();
        $this->assertSame($text, $event->summary);
        $this->assertCount(1, $history);
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('agent.flag_attention', $payload['event']);
        $this->assertSame($text, $payload['summary']);
    }

    /** One enabled route whose single first step is an enabled destination built from $destination. */
    private function routeTo(string $typeKey, array $destination): SignalDestination
    {
        $route = SignalRoute::create([
            'label' => 'Fixture route',
            'event_filter' => ['types' => [$typeKey]],
            'enabled' => true,
            'cooldown_seconds' => 300,
        ]);
        $dest = SignalDestination::create($destination + ['enabled' => true]);
        SignalRouteStep::create(['route_id' => $route->id, 'step_order' => 1, 'destination_id' => $dest->id]);

        return $dest;
    }

    /**
     * Bind a WebhookSink whose Guzzle client answers 204 and records each request.
     * The sink is the real class; only its transport is replaced.
     *
     * @return \ArrayObject<int, array<string, mixed>>
     */
    private function fakeWebhook(): \ArrayObject
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(204)]));
        $stack->push(Middleware::history($history));
        $this->app->instance(WebhookSink::class, new WebhookSink(new Client(['handler' => $stack])));

        return $history;
    }
}
