<?php

namespace Tests\Feature\Mcp\Concerns;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\EmailDirection;
use App\Enums\NoteType;
use App\Enums\PersonType;
use App\Enums\TicketStatus;
use App\Enums\WhoType;
use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Support\McpConfig;
use Illuminate\Testing\TestResponse;

/**
 * Card lA3Go3Sb: synthetic fixtures for the required-status tests. No real names, hosts or ids.
 */
trait RequiredTicketStatusFixtures
{
    protected User $actor;

    protected Client $client;

    protected Person $contact;

    protected function setUpFixtures(): void
    {
        $this->actor = User::factory()->create(['name' => 'Synthetic AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $this->actor->id);
        Setting::setValue('technician_action_tiers', json_encode([]));
        $this->client = Client::factory()->create(['name' => 'Synthetic Client Co']);
        $this->contact = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User,
            'first_name' => 'Synthetic', 'last_name' => 'Contact', 'email' => 'contact@example.test',
            'is_active' => true, 'portal_enabled' => true,
        ]);
    }

    protected function ticketIn(TicketStatus $status): Ticket
    {
        return Ticket::factory()->create([
            'client_id' => $this->client->id, 'contact_id' => $this->contact->id,
            'status' => $status, 'closed_at' => null, 'resolved_at' => null,
            'subject' => 'Synthetic printer offline',
        ]);
    }

    /** A client reply the held send_reply path can answer. */
    protected function withClientReply(Ticket $ticket): Ticket
    {
        TicketNote::create([
            'ticket_id' => $ticket->id, 'body' => 'Synthetic client question.', 'note_type' => NoteType::Reply,
            'is_private' => false, 'who_type' => WhoType::EndUser, 'ai_authored' => false, 'noted_at' => now()->subMinute(),
        ]);

        return $ticket;
    }

    protected function unticketedEmail(): Email
    {
        return Email::create([
            'direction' => EmailDirection::Inbound, 'from_address' => 'contact@example.test',
            'subject' => 'Synthetic inbound request', 'body_text' => 'Synthetic body', 'received_at' => now(),
            'client_id' => $this->client->id, 'person_id' => $this->contact->id,
        ]);
    }

    protected function unticketedCall(): PhoneCall
    {
        $call = PhoneCall::create([
            'call_uuid' => 'synthetic-'.uniqid(), 'direction' => CallDirection::Inbound,
            'from_number' => '+15555550123', 'status' => CallStatus::Completed, 'started_at' => now(),
        ]);
        $call->client_id = $this->client->id;
        $call->save();

        return $call;
    }

    /**
     * Arguments for one staff verb, without status.
     *
     * @return array<string, mixed>
     */
    protected function argsFor(string $verb, ?Ticket $ticket): array
    {
        return match ($verb) {
            'add_ticket_note' => ['client_id' => $this->client->id, 'ticket_id' => $ticket->id, 'body' => 'Synthetic private note.'],
            'send_email', 'stage_email', 'write_public_note', 'stage_public_note' => ['client_id' => $this->client->id, 'ticket_id' => $ticket->id, 'reason' => 'Synthetic reason.', 'body' => 'Synthetic client-facing body.'],
            'send_reply' => ['ticket_id' => $ticket->id, 'reason' => 'Synthetic reason.', 'body' => 'Synthetic held reply.'],
            'update_ticket' => ['ticket_id' => $ticket->id, 'subject' => 'Synthetic new subject'],
            'create_ticket' => ['client_id' => $this->client->id, 'subject' => 'Synthetic subject', 'description' => 'Synthetic description', 'reason' => 'Synthetic reason.'],
            'create_ticket_from_email' => ['email_id' => $this->unticketedEmail()->id, 'reason' => 'Synthetic reason.'],
            'create_ticket_from_call' => ['phone_call_id' => $this->unticketedCall()->id, 'reason' => 'Synthetic reason.', 'billable' => false],
        };
    }

    protected function callTool(string $verb, array $arguments, ?array $grants = null): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: $grants ?? [$verb], label: 'synthetic-bot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $verb, 'arguments' => $arguments],
        ]);
    }

    /** @return array<string, mixed> */
    protected function toolResult(TestResponse $response): array
    {
        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : ['__raw' => $text];
    }

    /** @return array<string, int> */
    protected function rowCounts(): array
    {
        return [
            'tickets' => Ticket::withTrashed()->count(),
            'ticket_notes' => TicketNote::withTrashed()->count(),
            'status_change_notes' => TicketNote::withTrashed()->where('note_type', NoteType::StatusChange->value)->count(),
            'technician_runs' => TechnicianRun::count(),
            'technician_action_logs' => TechnicianActionLog::count(),
            'emails' => Email::count(),
        ];
    }

    /** A real EmailService (ticket creation from email works) whose send must never be reached. */
    protected function forbidSends(): void
    {
        $real = $this->app->build(\App\Services\EmailService::class);
        $this->instance(\App\Services\EmailService::class, \Mockery::mock($real, function (\Mockery\MockInterface $m): void {
            $m->shouldNotReceive('sendTicketReplyNote');
        }));
    }

    /**
     * A real EmailService whose send succeeds, recording an outbound Email row with the
     * recipients the real sendTicketReplyNote records (To, then the ordered CC or null).
     */
    protected function sendsSucceed(?\Closure $onSend = null): void
    {
        $real = $this->app->build(\App\Services\EmailService::class);
        $this->instance(\App\Services\EmailService::class, \Mockery::mock($real, function (\Mockery\MockInterface $m) use ($onSend): void {
            $m->shouldReceive('sendTicketReplyNote')->andReturnUsing(function (Ticket $t, TicketNote $n, ?string $to = null, array $cc = []) use ($onSend) {
                $onSend?->__invoke($t, $n);
                $to = $to ?: $t->contact?->email;

                return Email::create([
                    'direction' => EmailDirection::Outbound, 'from_address' => 'support@example.test',
                    'subject' => 'Synthetic', 'received_at' => now(), 'ticket_id' => $t->id, 'client_id' => $t->client_id,
                    'to_recipients' => [['address' => strtolower(trim((string) $to)), 'name' => null]],
                    'cc_recipients' => $cc !== [] ? array_map(fn (string $a): array => ['address' => strtolower(trim($a)), 'name' => null], $cc) : null,
                ]);
            });
        }));
    }

    /** A real EmailService whose send fails the way Graph does. */
    protected function sendsFail(): void
    {
        $real = $this->app->build(\App\Services\EmailService::class);
        $this->instance(\App\Services\EmailService::class, \Mockery::mock($real, function (\Mockery\MockInterface $m): void {
            $m->shouldReceive('sendTicketReplyNote')->andThrow(new \RuntimeException('Synthetic Graph send failure'));
        }));
    }

    /** @return list<string> */
    public static function staffVerbs(): array
    {
        return ['add_ticket_note', 'send_email', 'stage_email', 'write_public_note', 'stage_public_note', 'update_ticket', 'create_ticket_from_email', 'create_ticket_from_call', 'send_reply', 'create_ticket'];
    }
}
