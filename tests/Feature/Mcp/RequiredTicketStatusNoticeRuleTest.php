<?php

namespace Tests\Feature\Mcp;

use App\Enums\EmailDirection;
use App\Enums\PersonType;
use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Models\Email;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb: the portal "pending client" notice on a status move made by a staff verb
 * (RequiredTicketStatus::portalNoticeFor()). Our email is the notice:
 * - send_email, stage_email, send_reply: an email that went to the ticket contact's own
 *   address (To or CC, any case) moves the ticket with no notice; one that went only to
 *   someone else moves it with exactly one notice (which still reaches only a portal-enabled
 *   contact with an email, on a portal-visible ticket);
 * - write_public_note, stage_public_note send no email: exactly one notice;
 * - a restatement sends nothing.
 * Covered on the direct call, the cockpit approval and the send_email / write_public_note
 * replay. Synthetic data only.
 */
class RequiredTicketStatusNoticeRuleTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    private const OTHER = 'other.person@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User,
            'first_name' => 'Other', 'last_name' => 'Person', 'email' => self::OTHER,
            'is_active' => true, 'portal_enabled' => true,
        ]);
        // The direct send_email may address a known contact who is not yet on the thread.
        Setting::setValue('direct_email_new_recipients', '1');
        Setting::setValue('mcp_direct_send_email_cooldown_seconds', '0');
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
    }

    /** @return array<string, array{0: string}> */
    public static function emailVerbs(): array
    {
        return ['send_email' => ['send_email'], 'stage_email' => ['stage_email'], 'send_reply' => ['send_reply']];
    }

    /** @return array<string, array{0: string}> */
    public static function noteVerbs(): array
    {
        return ['write_public_note' => ['write_public_note'], 'stage_public_note' => ['stage_public_note']];
    }

    /** @return array<string, array{0: string}> */
    public static function allFiveVerbs(): array
    {
        return self::emailVerbs() + self::noteVerbs();
    }

    /**
     * The contact among the recipients, three ways: To by default (no to/cc given), CC only
     * with someone else in To, and To with the contact's stored address in another case.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function emailVerbsToTheContact(): array
    {
        $rows = [];
        foreach (array_keys(self::emailVerbs()) as $verb) {
            foreach (['default To', 'CC only', 'stored in another case'] as $way) {
                $rows["{$verb}, {$way}"] = [$verb, $way];
            }
        }

        return $rows;
    }

    #[DataProvider('emailVerbsToTheContact')]
    public function test_an_email_to_the_contact_moving_to_pending_client_sends_no_portal_notice(string $verb, string $way): void
    {
        $ticket = $this->ticketFor($verb, TicketStatus::InProgress);
        [$to, $cc] = match ($way) {
            'default To' => [[], []],
            'CC only' => [[self::OTHER], [$this->contact->email]],
            'stored in another case' => [[$this->contact->email], []],
        };
        if ($way === 'stored in another case') {
            // The contact's stored address differs in case from the address the email went to.
            $this->contact->forceFill(['email' => 'Contact@Example.TEST'])->save();
        }

        $this->moveToPendingClient($verb, $ticket, $to, $cc);

        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status moves');
        $this->assertSame(1, $this->outboundEmails($ticket), 'the email itself is sent');
        $this->assertSame(0, $this->pendingClientNotices(), 'our email to the contact is the notice');
    }

    #[DataProvider('emailVerbs')]
    public function test_an_email_not_to_the_contact_moving_to_pending_client_sends_exactly_one_portal_notice(string $verb): void
    {
        $ticket = $this->ticketFor($verb, TicketStatus::InProgress);

        $this->moveToPendingClient($verb, $ticket, [self::OTHER], []);

        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status moves');
        $this->assertSame(1, $this->outboundEmails($ticket), 'the email itself is sent');
        $this->assertSame(1, $this->pendingClientNotices(), 'the contact got no email, so the notice goes');
    }

    #[DataProvider('noteVerbs')]
    public function test_a_public_note_moving_to_pending_client_sends_exactly_one_portal_notice(string $verb): void
    {
        $ticket = $this->ticketFor($verb, TicketStatus::InProgress);

        $this->moveToPendingClient($verb, $ticket, [], []);

        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status moves');
        $this->assertSame(0, $this->outboundEmails($ticket), 'a public note sends no email');
        $this->assertSame(1, $this->pendingClientNotices(), 'a public note is not an email, so the notice goes');
    }

    #[DataProvider('allFiveVerbs')]
    public function test_restating_pending_client_sends_no_portal_notice_on_any_of_the_five(string $verb): void
    {
        $ticket = $this->ticketFor($verb, TicketStatus::PendingClient);

        // Someone else, so that only the restatement can stop the notice.
        $this->moveToPendingClient($verb, $ticket, in_array($verb, ['send_email', 'stage_email', 'send_reply'], true) ? [self::OTHER] : [], []);

        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(0, $this->pendingClientNotices(), 'a restatement sends nothing');
    }

    /**
     * The send_email replay (statusOnReplay): the first identical send restated in_progress;
     * the replay moves to pending_client with no second email, and the notice follows the
     * audience of the delivered send it matched.
     *
     * @return array<string, array{0: list<string>, 1: list<string>, 2: int}>
     */
    public static function replayAudiences(): array
    {
        return [
            'to the contact' => [[], [], 0],
            'contact in CC only' => [[self::OTHER], ['contact@example.test'], 0],
            'to someone else (control)' => [[self::OTHER], [], 1],
        ];
    }

    #[DataProvider('replayAudiences')]
    public function test_a_send_email_replay_moving_to_pending_client_follows_the_delivered_sends_audience(array $to, array $cc, int $notices): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $args = $this->argsFor('send_email', $ticket) + array_filter(['to' => $to, 'cc' => $cc]);
        $first = $this->toolResult($this->callTool('send_email', $args + ['status' => 'in_progress']));
        $this->assertTrue($first['success'] ?? false, (string) json_encode($first));

        $replay = $this->toolResult($this->callTool('send_email', $args + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, 'this must be the replay path: '.json_encode($replay));
        $this->assertTrue($replay['status_changed'] ?? false, (string) json_encode($replay));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(1, $this->outboundEmails($ticket), 'the replay sends no second email');
        $this->assertSame($notices, $this->pendingClientNotices());
    }

    public function test_a_write_public_note_replay_moving_to_pending_client_sends_exactly_one_portal_notice(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $args = $this->argsFor('write_public_note', $ticket);
        $this->toolResult($this->callTool('write_public_note', $args + ['status' => 'in_progress']));

        $replay = $this->toolResult($this->callTool('write_public_note', $args + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, 'this must be the replay path: '.json_encode($replay));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(1, $this->pendingClientNotices());
    }

    public function test_set_ticket_status_to_pending_client_sends_the_portal_notice(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool('set_ticket_status', ['ticket_id' => $ticket->id, 'status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, (string) json_encode($result));
        $this->assertSame(1, $this->pendingClientNotices());
    }

    public function test_the_decision_itself_compares_the_contact_address_without_case(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $this->assertFalse(RequiredTicketStatus::portalNoticeFor('send_email', $ticket, [' CONTACT@example.test ']));
        $this->assertTrue(RequiredTicketStatus::portalNoticeFor('send_email', $ticket, [self::OTHER]));
        $this->assertTrue(RequiredTicketStatus::portalNoticeFor('send_email', $ticket, []), 'no address known to have gone: the notice goes');
        $this->assertTrue(RequiredTicketStatus::portalNoticeFor('write_public_note', $ticket, [$this->contact->email]), 'a note verb always notifies');
        $former = $this->contact->email;
        $this->assertFalse(RequiredTicketStatus::portalNoticeFor('send_email', $ticket->fresh(), [$former]), 'control: with the contact, their address suppresses');
        $ticket->forceFill(['contact_id' => null])->save();
        $this->assertTrue(RequiredTicketStatus::portalNoticeFor('send_email', $ticket->fresh(), [$former]), 'no contact: the former contact\'s address no longer suppresses');
    }

    public function test_the_decision_trims_the_contacts_stored_address(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->contact->forceFill(['email' => '  contact@example.test  '])->save();
        $this->assertSame('  contact@example.test  ', $this->contact->fresh()->email, 'the stored address keeps its whitespace');

        $this->assertFalse(RequiredTicketStatus::portalNoticeFor('send_email', $ticket->fresh(), ['contact@example.test']));
    }

    public function test_an_email_verb_with_no_ticket_allows_the_notice(): void
    {
        $this->assertTrue(RequiredTicketStatus::portalNoticeFor('send_email', null, [$this->contact->email]));
        $this->assertFalse(RequiredTicketStatus::portalNoticeFor('send_email', $this->ticketIn(TicketStatus::InProgress), [$this->contact->email]), 'control: the same address with the ticket suppresses');
    }

    private function ticketFor(string $verb, TicketStatus $status): Ticket
    {
        $ticket = $this->ticketIn($status);

        return $verb === 'send_reply' ? $this->withClientReply($ticket) : $ticket;
    }

    /**
     * Stage or call $verb with status=pending_client; a staged verb is then approved in the
     * cockpit service with To $to and CC $cc (empty To = the ticket contact).
     *
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    private function moveToPendingClient(string $verb, Ticket $ticket, array $to, array $cc): void
    {
        $args = $this->argsFor($verb, $ticket) + ['status' => 'pending_client'];
        if ($verb === 'send_email') {
            $args += array_filter(['to' => $to, 'cc' => $cc]);
        }
        $result = $this->toolResult($this->callTool($verb, $args));
        $this->assertTrue($result['success'] ?? false, (string) json_encode($result));
        if (! in_array($verb, ['stage_email', 'stage_public_note', 'send_reply'], true)) {
            return;
        }

        $run = TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->sole();
        $service = app(TechnicianApprovalService::class);
        $approved = match ($verb) {
            'stage_email' => $service->approveStagedEmail($run, 'Synthetic.', $this->actor->id, $to, $cc),
            'stage_public_note' => $service->approveStagedPublicNote($run, 'Synthetic.', $this->actor->id),
            'send_reply' => $service->approveAndSend($run, 'Synthetic.', $this->actor->id, $to, $cc),
        };
        $this->assertContains($approved->status, ['sent', 'published'], (string) $approved->message);
    }

    private function outboundEmails(Ticket $ticket): int
    {
        return Email::where('ticket_id', $ticket->id)->where('direction', EmailDirection::Outbound->value)->count();
    }

    private function pendingClientNotices(): int
    {
        return Bus::dispatched(SendPortalNotification::class, fn (SendPortalNotification $job): bool => (string) (new \ReflectionProperty($job, 'eventType'))->getValue($job) === 'status_pending_client')->count();
    }
}
