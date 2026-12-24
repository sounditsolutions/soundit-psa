<?php

namespace Tests\Feature\Triage;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiResponse;
use App\Services\Triage\ContactResolver;
use App\Support\AiConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A ticket that has a client gets a contact only from that client, whichever
 * strategy finds the match.
 */
class ContactResolverClientTest extends TestCase
{
    use RefreshDatabase;

    private Client $own;

    private Client $other;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->own = Client::factory()->create();
        $this->other = Client::factory()->create();
    }

    private function person(Client $client, string $email = 'dana@example.test'): Person
    {
        return Person::create([
            'client_id' => $client->id, 'first_name' => 'Dana', 'last_name' => 'Example',
            'email' => $email, 'is_active' => true,
        ]);
    }

    private function ticket(?Client $client, string $description): Ticket
    {
        return Ticket::factory()->create([
            'client_id' => $client?->id, 'contact_id' => null,
            'subject' => 'please look', 'description' => $description,
        ])->fresh();
    }

    /** @return array{0: string, 1: ?string} ticket text and the AI's answer */
    private static function strategy(string $name): array
    {
        return match ($name) {
            'email' => ['mail from dana@example.test', null],
            'hostname' => ['trouble on DESKTOP-ABC123', null],
            'allcaps' => ['trouble on BASSMAN', null],
            'ai' => ['trouble on the bassman box', 'BASSMAN'],
        };
    }

    private function runResolver(Ticket $ticket, ?string $aiAnswer): mixed
    {
        if ($aiAnswer === null) {
            return ContactResolver::resolve($ticket);
        }
        // The all-caps step is on when unset, and would find the name before the AI step.
        Setting::setValue('triage_stage_contact_allcaps', '');
        config(['services.ai.api_key' => 'test-value']);
        $this->assertTrue(AiConfig::isConfigured());
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('complete')->once()->andReturn(new AiResponse(text: $aiAnswer));

        return ContactResolver::resolve($ticket, $ai);
    }

    private function device(Client $client, string $strategy, array $extra = []): Asset
    {
        return Asset::factory()->create($extra + [
            'client_id' => $client->id,
            'hostname' => $strategy === 'hostname' ? 'DESKTOP-ABC123' : 'BASSMAN',
        ]);
    }

    public static function strategies(): array
    {
        return ['email' => ['email'], 'hostname' => ['hostname'], 'all-caps' => ['allcaps'], 'ai' => ['ai']];
    }

    #[DataProvider('strategies')]
    public function test_a_match_at_another_client_changes_nothing(string $strategy): void
    {
        $this->person($this->other);
        $this->device($this->other, $strategy);
        [$text, $answer] = self::strategy($strategy);
        $ticket = $this->ticket($this->own, $text);
        $before = $ticket->getAttributes();
        $lines = [];
        Log::listen(function ($m) use (&$lines) {
            if ($m->level === 'info' && str_contains($m->message, 'Contact match refused')) {
                $lines[] = $m->context;
            }
            if ($m->level !== 'debug') {
                $this->assertStringNotContainsStringIgnoringCase('dana', json_encode($m->context));
                $this->assertStringNotContainsStringIgnoringCase('abc123', json_encode($m->context));
                $this->assertStringNotContainsStringIgnoringCase('bassman', json_encode($m->context));
            }
        });

        $this->assertNull($this->runResolver($ticket, $answer));

        $this->assertSame($before, $ticket->fresh()->getAttributes());
        $this->assertSame(0, $ticket->assets()->count());
        $this->assertSame([[
            'ticket_id' => $ticket->id,
            'client_id' => $this->own->id,
            'match_client_id' => $this->other->id,
        ]], $lines);
    }

    #[DataProvider('strategies')]
    public function test_a_match_at_the_tickets_client_gives_the_contact(string $strategy): void
    {
        $person = $this->person($this->own);
        $this->device($this->own, $strategy);
        [$text, $answer] = self::strategy($strategy);
        $ticket = $this->ticket($this->own, $text);

        $resolution = $this->runResolver($ticket, $answer);

        $this->assertSame(
            ['email' => 'email', 'hostname' => 'hostname', 'allcaps' => 'allcaps_token', 'ai' => 'ai_extraction'][$strategy],
            $resolution?->method,
        );
        $this->assertSame($person->id, $ticket->fresh()->contact_id);
        $this->assertSame($this->own->id, $ticket->fresh()->client_id);
    }

    #[DataProvider('strategies')]
    public function test_a_ticket_without_a_client_gets_client_and_contact(string $strategy): void
    {
        $person = $this->person($this->other);
        $this->device($this->other, $strategy);
        [$text, $answer] = self::strategy($strategy);
        $ticket = $this->ticket(null, $text);

        $this->assertNotNull($this->runResolver($ticket, $answer));

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
        $this->assertSame($this->other->id, $ticket->fresh()->client_id);
    }

    #[DataProvider('strategies')]
    public function test_the_tickets_client_wins_when_both_clients_match(string $strategy): void
    {
        $this->person($this->other);
        $this->device($this->other, $strategy);
        $person = $this->person($this->own);
        $this->device($this->own, $strategy);
        [$text, $answer] = self::strategy($strategy);
        $ticket = $this->ticket($this->own, $text);

        $this->assertNotNull($this->runResolver($ticket, $answer));

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public function test_a_name_match_at_the_tickets_client_beats_a_hostname_match_elsewhere(): void
    {
        $this->person($this->other);
        $this->device($this->other, 'hostname');
        $person = $this->person($this->own);
        $this->device($this->own, 'hostname', ['hostname' => 'X1', 'name' => 'DESKTOP-ABC123']);
        $ticket = $this->ticket($this->own, 'trouble on DESKTOP-ABC123');

        ContactResolver::resolve($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public function test_a_refused_email_does_not_stop_the_computer_name(): void
    {
        $this->person($this->other);
        $person = $this->person($this->own, 'lee@example.test');
        $this->device($this->own, 'hostname');
        $ticket = $this->ticket($this->own, 'dana@example.test wrote about DESKTOP-ABC123');

        ContactResolver::resolve($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    #[DataProvider('refusedThenGood')]
    public function test_a_refused_first_match_and_a_good_second_one_gives_the_good_one(string $text): void
    {
        $this->person($this->other);
        $this->device($this->other, 'hostname');
        $this->device($this->other, 'allcaps');
        $person = $this->person($this->own, 'lee@example.test');
        $this->device($this->own, 'hostname', ['hostname' => 'DESKTOP-XYZ789']);
        $this->device($this->own, 'allcaps', ['hostname' => 'TROUTMAN']);
        $ticket = $this->ticket($this->own, $text);

        ContactResolver::resolve($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public static function refusedThenGood(): array
    {
        return [
            'two addresses' => ['dana@example.test then lee@example.test'],
            'two computer names' => ['DESKTOP-ABC123 then DESKTOP-XYZ789'],
            'two all-caps words' => ['someone wrote about BASSMAN and later about TROUTMAN'],
        ];
    }

    public function test_a_device_at_another_client_without_people_is_refused_too(): void
    {
        $this->device($this->other, 'hostname');
        $ticket = $this->ticket($this->own, 'trouble on DESKTOP-ABC123');

        $this->assertNull(ContactResolver::resolve($ticket));
        $this->assertNull($ticket->fresh()->contact_id);
    }
}
