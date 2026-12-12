<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Models\Email;
use App\Models\Setting;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Graph\GraphClient;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\RequiredTicketStatus;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb r3 part B (r2 diff:6, diff:7; ruled 02:46Z 12/12).
 *
 * diff:6: "NOT sent" is said only where the code knows nothing went: the null return (no
 * mailbox) or a refusal before the Graph call. Where the send may have gone (Email::create
 * throws after Graph accepted it, or the note update throws after a good send) the result
 * says so and the status is not applied. One test per arm, on send_email and on the two
 * approved client sends, each asserting the message, the status and the Graph call count.
 *
 * diff:7: after a good send, a refusal from the locked re-check never says "Nothing was
 * written", because the email, the reply note and the audit row were written.
 *
 * The real EmailService and GraphClient run on a scripted Guzzle handler; Http::fake and
 * preventStrayRequests refuse any other outbound call. Synthetic data only.
 */
class RequiredTicketStatusSendOutcomeTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    /** @var list<string> the To address of every Graph sendMail request */
    private array $sendMails = [];

    /** Run inside the Graph sendMail call (a person acting while the send is in flight). */
    private ?\Closure $duringSend = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        Setting::setValue('mcp_direct_send_email_cooldown_seconds', '0');
        $handler = function (RequestInterface $request, array $options) {
            if ($request->getUri()->getHost() === 'login.microsoftonline.com') {
                return Create::promiseFor(new Response(200, [], (string) json_encode(['access_token' => 'synthetic-graph-token', 'expires_in' => 3600])));
            }
            if (str_ends_with($request->getUri()->getPath(), '/sendMail')) {
                $payload = json_decode((string) $request->getBody(), true);
                $this->sendMails[] = (string) ($payload['message']['toRecipients'][0]['emailAddress']['address'] ?? '');
                $this->duringSend?->__invoke();

                return Create::promiseFor(new Response(202));
            }

            return Create::promiseFor(new Response(404));
        };
        $this->app->instance(GraphClient::class, new GraphClient([
            'tenant_id' => 'synthetic-tenant', 'client_id' => 'synthetic-client', 'client_secret' => 'synthetic-secret',
            'request_timeout' => 5, 'token_timeout' => 5, 'handler' => HandlerStack::create($handler),
        ], new Repository(new ArrayStore)));
    }

    /** An in_progress ticket; the mailbox is set after creation, so no creation notice is sent. */
    private function ticket(bool $mailbox = true): Ticket
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        if ($mailbox) {
            Setting::setValue('graph_mailbox', 'support@example.test');
        }

        return $ticket;
    }

    /** @return array<string, array{0: string}> */
    public static function surfaces(): array
    {
        return ['send_email' => ['send_email'], 'stage_email approved' => ['stage_email'], 'send_reply approved' => ['send_reply']];
    }

    /**
     * Run one client send on $surface asking for pending_client, and return the message and
     * the email_sent flag (null when the surface has none).
     *
     * @return array{message: string, email_sent: ?bool, raw: string}
     */
    private function sendOn(string $surface, Ticket $ticket, string $status = 'pending_client'): array
    {
        if ($surface === 'send_email') {
            $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => $status]));

            return ['message' => (string) ($result['message'] ?? ''), 'email_sent' => $result['email_sent'] ?? null, 'raw' => (string) json_encode($result)];
        }

        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $surface,
            'content_hash' => hash('sha256', 'outcome-'.$surface.$ticket->id), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => $status, RequiredTicketStatus::SEEN_META_KEY => $ticket->status->value],
        ]);
        $service = app(TechnicianApprovalService::class);
        $result = $surface === 'stage_email'
            ? $service->approveStagedEmail($run, 'Synthetic approved body.', $this->actor->id)
            : $service->approveAndSend($run, 'Synthetic approved body.', $this->actor->id);

        return ['message' => (string) $result->message, 'email_sent' => null, 'raw' => $result->status.' '.$result->message];
    }

    private function statusMoves(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count();
    }

    private function assertStatusUntouched(Ticket $ticket, string $raw): void
    {
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, $raw);
        $this->assertSame(0, $this->statusMoves($ticket), 'no status_change row: '.$raw);
    }

    // ── diff:6, arm 1: the null return (no mailbox). Nothing went: "NOT sent" is true. ──

    #[DataProvider('surfaces')]
    public function test_the_null_return_says_not_sent_and_leaves_the_status(string $surface): void
    {
        $ticket = $this->ticket(mailbox: false);

        $out = $this->sendOn($surface, $ticket);

        $this->assertSame(0, count($this->sendMails), 'no Graph call');
        $this->assertStringContainsString('The email was NOT sent', $out['message'], $out['raw']);
        $this->assertStringContainsString('The status was NOT changed (still in_progress)', $out['message']);
        $this->assertStringNotContainsString('could not be confirmed', $out['message']);
        if ($surface === 'send_email') {
            $this->assertFalse($out['email_sent'], $out['raw']);
        }
        $this->assertStatusUntouched($ticket, $out['raw']);
    }

    // ── diff:6, arm 2: a refusal before the Graph call (contained intake). Nothing went. ──

    #[DataProvider('surfaces')]
    public function test_a_refusal_before_the_graph_call_says_not_sent_and_leaves_the_status(string $surface): void
    {
        $ticket = $this->ticket();
        // The ticket becomes unverified intake once the reply note is written, so the send's
        // own containment check (before the Graph call) refuses it.
        TicketNote::created(function (TicketNote $note) use ($ticket): void {
            if ((int) $note->ticket_id === (int) $ticket->id && $note->note_type === NoteType::Reply) {
                Ticket::whereKey($ticket->id)->update(['contact_intake_origin' => true, 'contact_intake_verified_at' => null]);
            }
        });

        $out = $this->sendOn($surface, $ticket);

        $this->assertSame(0, count($this->sendMails), 'no Graph call');
        $this->assertStringContainsString('The email was NOT sent', $out['message'], $out['raw']);
        $this->assertStringContainsString('The status was NOT changed (still in_progress)', $out['message']);
        if ($surface === 'send_email') {
            $this->assertFalse($out['email_sent'], $out['raw']);
        }
        $this->assertStatusUntouched($ticket, $out['raw']);
    }

    // ── diff:6, arm 3: Email::create throws after Graph accepted. It may have gone. ──

    #[DataProvider('surfaces')]
    public function test_a_record_failure_after_graph_accepted_never_says_not_sent(string $surface): void
    {
        $ticket = $this->ticket();
        Email::creating(function (Email $email) use ($ticket): void {
            if ((int) $email->ticket_id === (int) $ticket->id) {
                throw new \RuntimeException('Synthetic Email row failure');
            }
        });

        $out = $this->sendOn($surface, $ticket);

        $this->assertSame(1, count($this->sendMails), 'Graph was called once and not again');
        $this->assertStringNotContainsString('NOT sent', $out['message'], $out['raw']);
        $this->assertStringContainsString('the send could not be confirmed; check the ticket before sending again', $out['message']);
        $this->assertStringContainsString('The status was NOT changed (still in_progress)', $out['message']);
        if ($surface === 'send_email') {
            $this->assertNull($out['email_sent'], $out['raw']);
        }
        $this->assertStatusUntouched($ticket, $out['raw']);
    }

    // ── diff:6, arm 4: the note update throws after a good send. It went. ──

    #[DataProvider('surfaces')]
    public function test_a_note_update_failure_after_a_good_send_never_says_not_sent(string $surface): void
    {
        $ticket = $this->ticket();
        TicketNote::updating(function (TicketNote $note) use ($ticket): void {
            if ((int) $note->ticket_id === (int) $ticket->id && $note->isDirty('email_id')) {
                throw new \RuntimeException('Synthetic note update failure');
            }
        });

        $out = $this->sendOn($surface, $ticket);

        $this->assertSame(1, count($this->sendMails), 'Graph was called once and not again');
        $this->assertSame(1, Email::where('ticket_id', $ticket->id)->count(), 'the send is recorded');
        $this->assertStringNotContainsString('NOT sent', $out['message'], $out['raw']);
        $this->assertStringContainsString('The email was sent, but linking it to the reply note failed. Do not send it again.', $out['message']);
        $this->assertStringContainsString('The status was NOT changed (still in_progress)', $out['message']);
        if ($surface === 'send_email') {
            $this->assertTrue($out['email_sent'], $out['raw']);
        }
        $this->assertStatusUntouched($ticket, $out['raw']);
    }

    // ── positive control: a clean send applies the status. ──

    #[DataProvider('surfaces')]
    public function test_a_clean_send_applies_the_status(string $surface): void
    {
        $ticket = $this->ticket();

        $out = $this->sendOn($surface, $ticket);

        $this->assertGreaterThanOrEqual(1, count($this->sendMails));
        $this->assertSame('contact@example.test', $this->sendMails[0]);
        $this->assertStringContainsString('Status set to pending_client', $out['message'], $out['raw']);
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    // ── diff:7: a refusal in the race after a good send never says "Nothing was written". ──

    #[DataProvider('surfaces')]
    public function test_a_status_refused_after_a_good_send_never_says_nothing_was_written(string $surface): void
    {
        $ticket = $this->ticket();
        // While the email is in flight a person pends the ticket on a third party;
        // pending_client is not an allowed move from there, so the locked re-check refuses it.
        $this->duringSend = function () use ($ticket): void {
            Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::PendingThirdParty->value, 'pending_since' => now()]);
            $this->duringSend = null;
        };

        $out = $this->sendOn($surface, $ticket);

        $this->assertSame(1, count($this->sendMails), 'the email went once');
        $this->assertStringNotContainsString('Nothing was written', $out['raw']);
        $this->assertStringNotContainsString('nothing was written', strtolower($out['raw']));
        $this->assertStringContainsString('The email was sent. The status was NOT changed to pending_client', $out['message'], $out['raw']);
        $this->assertStringContainsString('the ticket is pending_third_party', $out['raw']);
        if ($surface === 'send_email') {
            $this->assertTrue($out['email_sent'], $out['raw']);
        }
        $this->assertSame(TicketStatus::PendingThirdParty, $ticket->fresh()->status);
        $this->assertSame(0, $this->statusMoves($ticket));
        $this->assertSame(1, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::Reply->value)->count(), 'the reply note was written');
    }

    /** The parameter description no longer claims nothing is written when a client send's status is refused after the send. */
    public function test_the_parameter_description_tells_the_truth_about_a_refusal_after_a_send(): void
    {
        $description = RequiredTicketStatus::parameterDescription();

        $this->assertStringContainsString('the email stays sent and only the status is refused', $description);
    }
}
