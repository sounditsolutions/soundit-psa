<?php

namespace Tests\Feature\Signals;

use App\Enums\FlagAttentionCategory;
use App\Enums\TechnicianRunState;
use App\Jobs\DeliverSignal;
use App\Models\Setting;
use App\Models\SignalDelivery;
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
use App\Services\Signals\Sinks\McpSink;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Feature\Agent\Escalation\OutboundScannerRemovedTest;
use Tests\TestCase;

/**
 * Card 2197PDm2, SignalHub follow-up to #8613: the operator removed the outbound
 * scanner from every outbound surface, so SignalHub stores the summary and the
 * allow-listed context values as written (summary still capped at 500 chars).
 *
 * Each sink test, except the asset-watch MCP test, drives SignalHub::emit() through
 * the real router and DeliverSignal (QUEUE_CONNECTION=sync) to one sink's real
 * output; the asset-watch test makes its SignalDelivery row by hand and dispatches
 * DeliverSignal itself, as its own docblock says. The tests use the two fixture
 * strings from OutboundScannerRemovedTest::outboundStrings(). The positive
 * control, test_the_wiki_redactor_still_flags_the_fixture, drives no sink: it
 * only shows that WikiRedactor::scan() still flags both strings, so on the
 * pre-removal tree each sink received "[detail withheld]" instead. All data is
 * synthetic.
 *
 * Issue #8676 (group 6) adds the McpSink payload keys beyond category: every
 * asset-watch key and every web-form key, each driven through SignalHub::emit()
 * to the inbox row McpSink writes.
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

    /** The asset-watch keys McpSink::payload() forwards under 'watch' (#8676 group 6). */
    private const ASSET_WATCH_KEYS = ['watch_id', 'state', 'last_seen', 'age_seconds', 'observed_by'];

    /** The web-form keys McpSink::payload() forwards at the top level (#8676 group 6). */
    private const WEBFORM_KEYS = ['ticket_id', 'age_seconds', 'review_url'];

    /** @return array<string, array{string, string}> Every asset-watch key with every fixture string. */
    public static function assetWatchKeyCases(): array
    {
        return self::keyCases(self::ASSET_WATCH_KEYS);
    }

    /** @return array<string, array{string, string}> Every web-form key with every fixture string. */
    public static function webformKeyCases(): array
    {
        return self::keyCases(self::WEBFORM_KEYS);
    }

    /** @return array<string, array{string, string}> */
    private static function keyCases(array $keys): array
    {
        $cases = [];
        foreach ($keys as $key) {
            foreach (OutboundScannerRemovedTest::outboundStrings() as $label => [$text]) {
                $cases["{$key}, {$label}"] = [$key, $text];
            }
        }

        return $cases;
    }

    /** The key lists in this file equal McpSink's two context-key constants, so a key added to either constant turns this test red. */
    public function test_the_keys_this_file_covers_are_the_ones_mcp_sink_forwards(): void
    {
        $declared = fn (string $name) => (new \ReflectionClassConstant(McpSink::class, $name))->getValue();

        $this->assertSame(self::ASSET_WATCH_KEYS, $declared('ASSET_WATCH_CONTEXT_KEYS'));
        $this->assertSame(self::WEBFORM_KEYS, $declared('WEBFORM_CONTEXT_KEYS'));
    }

    /**
     * McpSink, asset.watch_fired (#8676 group 6): each key is emitted through
     * SignalHub::emit() and delivered the way AssetWatchEvaluator delivers a fire
     * (the type is not routable, so the delivery row is made directly and
     * DeliverSignal runs the real McpSink). The inbox payload's 'watch' carries
     * the value as written, and only that key.
     */
    #[DataProvider('assetWatchKeyCases')]
    public function test_mcp_sink_forwards_each_asset_watch_key_as_written(string $key, string $text): void
    {
        McpConfig::rotateStaffToken(allowedTools: ['poll_signals'], label: 'signal-fixture');
        $destination = SignalDestination::create(['label' => 'Watch inbox', 'type' => 'mcp', 'mcp_token_label' => 'signal-fixture', 'enabled' => true]);

        $event = app(SignalHub::class)->emit('asset.watch_fired', null, 'Asset watch fired', ['category' => 'asset_watch', $key => $text, 'priority' => $text]);
        $this->assertNotNull($event);
        $delivery = SignalDelivery::create(['event_id' => $event->id, 'route_id' => null, 'step_order' => 0, 'destination_id' => $destination->id, 'status' => 'pending']);
        DeliverSignal::dispatch($delivery->id);

        $payload = SignalInboxEntry::query()->sole()->payload;
        $this->assertSame('asset.watch_fired', $payload['event']);
        $this->assertSame([$key => $text], $payload['watch']);
        $this->assertSame('asset_watch', $payload['category']);
        // An allow-listed key McpSink does not forward stays out of the payload.
        $this->assertArrayNotHasKey('priority', $payload);
        $this->assertArrayNotHasKey($key, $payload);
    }

    /**
     * McpSink, web form (#8676 group 6): each key, for both web-form types, is
     * emitted through SignalHub::emit() and routed to an MCP destination; the
     * inbox payload carries it at the top level as written.
     */
    #[DataProvider('webformKeyCases')]
    public function test_mcp_sink_forwards_each_webform_key_as_written(string $key, string $text): void
    {
        McpConfig::rotateStaffToken(allowedTools: ['poll_signals'], label: 'signal-fixture');
        foreach (['intake.webform_received', 'intake.webform_verified'] as $type) {
            SignalInboxEntry::query()->delete();
            SignalRoute::query()->delete();
            $this->routeTo($type, ['label' => 'Intake inbox', 'type' => 'mcp', 'mcp_token_label' => 'signal-fixture']);

            app(SignalHub::class)->emit($type, null, 'Web form inquiry', [$key => $text, 'priority' => $text]);

            $payload = SignalInboxEntry::query()->sole()->payload;
            $this->assertSame($type, $payload['event'], $type);
            $this->assertSame($text, $payload[$key] ?? null, $type);
            foreach (array_diff(self::WEBFORM_KEYS, [$key]) as $other) {
                $this->assertArrayNotHasKey($other, $payload, $type);
            }
            $this->assertArrayNotHasKey('priority', $payload, $type);
            $this->assertArrayNotHasKey('watch', $payload, $type);
        }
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
