<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\PersonType;
use App\Enums\TicketStatus;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TeamsPersona;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Graph\GraphClient;
use App\Support\McpConfig;
use App\Support\TeamsPersonaConfig;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb r3 (r2 diff:5): a send_email replay applies its status only when THE send it
 * matched (same ticket, same canonical body, same resolved To/CC) is recorded as delivered.
 * Another audience's delivered note never satisfies it, and the replaying token's persona
 * plays no part. Nothing is ever sent again. The real EmailService and GraphClient run on a
 * scripted Guzzle handler (Graph is faked per call to succeed or fail); Http::fake +
 * preventStrayRequests refuse any other outbound call. Synthetic data only.
 */
class RequiredTicketStatusReplayDeliveryTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    private const BODY = 'Synthetic replay delivery body.';

    private const ADDRESS_A = 'contact@example.test';

    private const ADDRESS_B = 'second.contact@example.test';

    /** Whether the next Graph sendMail succeeds. */
    private bool $graphSends = true;

    /** @var list<array{to: list<string>, content: string}> every sendMail request, failed ones included */
    private array $sendMails = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User,
            'first_name' => 'Second', 'last_name' => 'Contact', 'email' => self::ADDRESS_B,
            'is_active' => true, 'portal_enabled' => false,
        ]);
        Setting::setValue('mcp_direct_send_email_cooldown_seconds', '0');
        Setting::setValue('direct_email_new_recipients', '1');
        $this->fakeGraph();
    }

    private function fakeGraph(): void
    {
        $handler = function (RequestInterface $request, array $options) {
            if ($request->getUri()->getHost() === 'login.microsoftonline.com') {
                return Create::promiseFor(new Response(200, [], (string) json_encode(['access_token' => 'synthetic-graph-token', 'expires_in' => 3600])));
            }
            if (str_ends_with($request->getUri()->getPath(), '/sendMail')) {
                $payload = json_decode((string) $request->getBody(), true);
                $this->sendMails[] = [
                    'to' => array_map(fn (array $r): string => $r['emailAddress']['address'], $payload['message']['toRecipients'] ?? []),
                    'content' => (string) ($payload['message']['body']['content'] ?? ''),
                ];

                return Create::promiseFor(new Response($this->graphSends ? 202 : 500));
            }

            return Create::promiseFor(new Response(404));
        };
        $this->app->instance(GraphClient::class, new GraphClient([
            'tenant_id' => 'synthetic-tenant', 'client_id' => 'synthetic-client', 'client_secret' => 'synthetic-secret',
            'request_timeout' => 5, 'token_timeout' => 5, 'handler' => HandlerStack::create($handler),
        ], new Repository(new ArrayStore)));
    }

    /** A ticket in progress, with the mailbox set after creation (no creation notice is sent). */
    private function ticket(): Ticket
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        Setting::setValue('graph_mailbox', 'support@example.test');

        return $ticket;
    }

    private function personaFor(string $label, string $displayName): void
    {
        McpConfig::rotateStaffToken(allowedTools: ['send_email'], label: $label);
        TeamsPersona::create([
            'persona_key' => strtolower($displayName), 'display_name' => $displayName, 'mcp_token_label' => $label,
            'enabled' => true, 'bot_app_id' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => '22222222-2222-2222-2222-222222222222', 'bot_client_secret' => 'synthetic-secret',
        ]);
        TeamsPersonaConfig::flush();
    }

    /** @return array<string, mixed> */
    private function send(Ticket $ticket, string $to, string $status, bool $graphSucceeds = true, string $label = 'synthetic-bot'): array
    {
        $this->graphSends = $graphSucceeds;
        $token = McpConfig::rotateStaffToken(allowedTools: ['send_email'], label: $label);

        return $this->toolResult($this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'send_email', 'arguments' => [
                'client_id' => $this->client->id, 'ticket_id' => $ticket->id, 'reason' => 'Synthetic reason.',
                'body' => self::BODY, 'to' => [$to], 'status' => $status,
            ]],
        ]));
    }

    /** Graph sendMail requests that carried the reply body (portal notices excluded). */
    private function replySendMails(): int
    {
        return count(array_filter($this->sendMails, fn (array $m): bool => str_contains($m['content'], self::BODY)));
    }

    private function statusMoves(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count();
    }

    public function test_a_replay_of_a_failed_send_is_not_given_its_status_by_another_audiences_delivered_send(): void
    {
        $ticket = $this->ticket();
        $toA = $this->send($ticket, self::ADDRESS_A, 'in_progress', graphSucceeds: false);
        $this->assertArrayHasKey('email_sent', $toA, json_encode($toA));
        $this->assertNull($toA['email_sent'], json_encode($toA)); // r3 part B: a Graph failure is unconfirmed (null), never "sent" or "NOT sent"
        $toB = $this->send($ticket, self::ADDRESS_B, 'in_progress');
        $this->assertTrue($toB['email_sent'] ?? null, json_encode($toB));
        $requestsBefore = count($this->sendMails);

        $replay = $this->send($ticket, self::ADDRESS_A, 'pending_client');

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame($requestsBefore, count($this->sendMails), 'exactly 0 new emails go out on a replay');
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, 'A\'s email never went, so its status is not applied');
        $this->assertFalse($replay['status_changed'] ?? null);
        $this->assertSame('in_progress', $replay['status'] ?? null);
        $this->assertSame(0, $this->statusMoves($ticket));
        $message = (string) ($replay['status_message'] ?? '');
        $this->assertStringContainsString('NOT applied', $message);
        $this->assertStringContainsString('could not be confirmed', $message);
        $this->assertDoesNotMatchRegularExpression('/\b(was|been|is recorded as) (sent|delivered)\b/i', $message, 'the message must not claim the email was sent');
    }

    public function test_a_replay_of_a_delivered_send_keeps_its_status_after_another_audiences_send_fails(): void
    {
        $ticket = $this->ticket();
        $toA = $this->send($ticket, self::ADDRESS_A, 'in_progress');
        $this->assertTrue($toA['email_sent'] ?? null, json_encode($toA));
        $toB = $this->send($ticket, self::ADDRESS_B, 'in_progress', graphSucceeds: false);
        $this->assertArrayHasKey('email_sent', $toB, json_encode($toB));
        $this->assertNull($toB['email_sent'], json_encode($toB)); // r3 part B: a Graph failure is unconfirmed (null), never "sent" or "NOT sent"
        $repliesBefore = $this->replySendMails();

        $replay = $this->send($ticket, self::ADDRESS_A, 'pending_client');

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame($repliesBefore, $this->replySendMails(), 'the reply is never sent again');
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status rides A\'s delivered send');
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame('pending_client', $replay['status'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_a_replay_from_a_token_with_another_persona_is_bound_to_the_delivered_send_not_the_callers_banner(): void
    {
        $this->personaFor('persona-one-token', 'Persona One');
        $this->personaFor('persona-two-token', 'Persona Two');
        $ticket = $this->ticket();
        $first = $this->send($ticket, self::ADDRESS_A, 'in_progress', label: 'persona-one-token');
        $this->assertTrue($first['email_sent'] ?? null, json_encode($first));
        $this->assertSame('Persona One', TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::Reply->value)->value('author_name'));
        $repliesBefore = $this->replySendMails();

        $replay = $this->send($ticket, self::ADDRESS_A, 'pending_client', label: 'persona-two-token');

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame($repliesBefore, $this->replySendMails(), 'no re-send');
        $this->assertStringNotContainsString('not recorded as sent', (string) json_encode($replay));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_a_same_token_replay_of_a_delivered_send_applies_the_status(): void
    {
        $ticket = $this->ticket();
        $first = $this->send($ticket, self::ADDRESS_A, 'in_progress');
        $this->assertTrue($first['email_sent'] ?? null, json_encode($first));

        $replay = $this->send($ticket, self::ADDRESS_A, 'pending_client');

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame(1, $this->replySendMails(), 'the reply went once');
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }
}
