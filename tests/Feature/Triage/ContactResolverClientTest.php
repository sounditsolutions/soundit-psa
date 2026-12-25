<?php

namespace Tests\Feature\Triage;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiResponse;
use App\Services\Triage\ContactResolution;
use App\Services\Triage\ContactResolver;
use App\Support\AiConfig;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /** @var list<array{string, string, array<mixed>}> every line above debug level */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->own = Client::factory()->create();
        $this->other = Client::factory()->create();
        Log::listen(function ($m) {
            if ($m->level !== 'debug') {
                $this->log[] = [$m->level, $m->message, $m->context];
            }
        });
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
            'allcaps' => ['trouble on TESTBOXONE', null],
            'ai' => ['trouble on the testboxone box', 'TESTBOXONE'],
        };
    }

    private function runResolver(Ticket $ticket, ?string $aiAnswer = null, ?callable $whileTheAiRuns = null): ?ContactResolution
    {
        $ai = null;
        if ($aiAnswer !== null) {
            // The all-caps step is on when unset, and would find the name before the AI step.
            Setting::setValue('triage_stage_contact_allcaps', '');
            config(['services.ai.api_key' => 'test-value']);
            $this->assertTrue(AiConfig::isConfigured());
            $ai = $this->mock(AiClient::class);
            $ai->shouldReceive('complete')->once()->andReturnUsing(function () use ($aiAnswer, $whileTheAiRuns) {
                $whileTheAiRuns && $whileTheAiRuns();

                return new AiResponse(text: $aiAnswer);
            });
        }
        $this->log = [];

        $resolution = ContactResolver::resolve($ticket, $ai);

        // No line above debug level holds a name, an address or a computer name.
        foreach (['dana', 'lee@', 'example.test', 'abc123', 'xyz789', 'testbox'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, json_encode($this->log, JSON_THROW_ON_ERROR));
        }

        return $resolution;
    }

    private function device(Client $client, string $strategy, array $extra = []): Asset
    {
        return Asset::factory()->create($extra + [
            'client_id' => $client->id,
            'hostname' => $strategy === 'hostname' ? 'DESKTOP-ABC123' : 'TESTBOXONE',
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

        $this->assertNull($this->runResolver($ticket, $answer));

        $this->assertSame($before, $ticket->fresh()->getAttributes());
        $this->assertSame(0, $ticket->assets()->count());
        $this->assertSame([
            ['info', '[Triage] Contact match refused', [
                'ticket_id' => $ticket->id,
                'client_id' => $this->own->id,
                'match_client_id' => $this->other->id,
            ]],
            ['info', '[Triage] Contact resolution: nothing applied', ['ticket_id' => $ticket->id]],
        ], $this->log);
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

        $this->runResolver($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public function test_a_refused_email_does_not_stop_the_computer_name(): void
    {
        $this->person($this->other);
        $person = $this->person($this->own, 'lee@example.test');
        $this->device($this->own, 'hostname');
        $ticket = $this->ticket($this->own, 'dana@example.test wrote about DESKTOP-ABC123');

        $this->runResolver($ticket);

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
        $this->device($this->own, 'allcaps', ['hostname' => 'TESTBOXTWO']);
        $ticket = $this->ticket($this->own, $text);

        $this->runResolver($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public static function refusedThenGood(): array
    {
        return [
            'two addresses' => ['dana@example.test then lee@example.test'],
            'two computer names' => ['DESKTOP-ABC123 then DESKTOP-XYZ789'],
            'two all-caps words' => ['someone wrote about TESTBOXONE and later about TESTBOXTWO'],
        ];
    }

    #[DataProvider('deviceStrategies')]
    public function test_a_device_at_another_client_without_people_is_refused_too(string $strategy): void
    {
        $this->device($this->other, $strategy);
        [$text, $answer] = self::strategy($strategy);
        $ticket = $this->ticket($this->own, $text);

        $this->assertNull($this->runResolver($ticket, $answer));
        $this->assertNull($ticket->fresh()->contact_id);
    }

    public static function deviceStrategies(): array
    {
        return array_diff_key(self::strategies(), ['email' => true]);
    }

    /** A client set by staff after the ticket was loaded counts, for a ticket loaded with and without one. */
    #[DataProvider('loadedWithAClient')]
    public function test_a_client_that_staff_set_after_the_ticket_was_loaded_is_kept(bool $loadedWithAClient): void
    {
        $this->person($this->other);
        $ticket = $this->ticket($loadedWithAClient ? $this->other : null, 'mail from dana@example.test');
        Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]);

        $this->assertNull($this->runResolver($ticket));

        $this->assertSame([$this->own->id, null], [$ticket->fresh()->client_id, $ticket->fresh()->contact_id]);
        $this->assertSame([$this->own->id, null], [$ticket->client_id, $ticket->contact_id]);
    }

    public static function loadedWithAClient(): array
    {
        return ['loaded with another client' => [true], 'loaded without a client' => [false]];
    }

    public function test_a_client_and_a_contact_that_staff_set_during_the_ai_call_are_kept(): void
    {
        $this->person($this->own);
        $chosen = $this->person($this->own, 'lee@example.test');
        $this->device($this->own, 'ai', ['last_user' => 'dana.example']);
        $ticket = $this->ticket(null, 'trouble on the testboxone box');

        $this->assertNull($this->runResolver($ticket, 'TESTBOXONE', fn () => Ticket::whereKey($ticket->id)
            ->update(['client_id' => $this->own->id, 'contact_id' => $chosen->id])));

        $this->assertSame([$this->own->id, $chosen->id], [$ticket->fresh()->client_id, $ticket->fresh()->contact_id]);
    }

    public function test_a_ticket_deleted_after_it_was_loaded_is_left_as_it_is(): void
    {
        $this->person($this->other);
        $ticket = $this->ticket(null, 'mail from dana@example.test');
        Ticket::whereKey($ticket->id)->delete();
        $before = Ticket::withTrashed()->find($ticket->id)->getAttributes();

        $this->assertNull($this->runResolver($ticket));

        $this->assertSame($before, Ticket::withTrashed()->find($ticket->id)->getAttributes());
    }

    /** SQLite has no row locks, so this records what the query asks for. */
    public function test_the_stored_ticket_is_read_with_a_lock_in_a_transaction(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses the SQLite grammar.');
        }
        $this->person($this->own);
        $ticket = $this->ticket($this->own, 'mail from dana@example.test');
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public array $locks = [];

            protected function compileLock(Builder $query, $value)
            {
                $this->locks[] = [$query->from, $value, $query->getConnection()->transactionLevel()];

                return '';
            }
        };
        $level = $connection->transactionLevel();
        $connection->setQueryGrammar($grammar);

        $this->assertNotNull($this->runResolver($ticket));

        $this->assertSame([['tickets', true, $level + 1]], $grammar->locks);
    }

    public function test_the_next_candidate_is_looked_up_at_the_client_that_staff_set(): void
    {
        $this->person($this->other);
        $this->person($this->other, 'lee@example.test');
        $person = $this->person($this->own, 'lee@example.test');
        $ticket = $this->ticket(null, 'dana@example.test then lee@example.test');
        Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]);

        $this->assertNotNull($this->runResolver($ticket));

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    public function test_a_person_with_no_client_is_refused(): void
    {
        $this->person($this->other)->forceFill(['client_id' => null])->save();
        $ticket = $this->ticket($this->own, 'mail from dana@example.test');

        $this->assertNull($this->runResolver($ticket));
        $this->assertNull($ticket->fresh()->contact_id);
    }

    public function test_an_inactive_person_is_never_the_contact(): void
    {
        $this->person($this->own)->forceFill(['is_active' => false])->save();

        foreach ([$this->own, null] as $client) {
            $ticket = $this->ticket($client, 'mail from dana@example.test');
            $this->assertNull($this->runResolver($ticket));
            $this->assertNull($ticket->fresh()->contact_id);
        }
    }

    public function test_a_hostname_match_comes_before_a_name_match_in_any_letter_case(): void
    {
        $dana = $this->person($this->own);
        $this->person($this->own, 'lee@example.test')->forceFill(['first_name' => 'Lee', 'last_name' => 'Sample'])->save();
        $this->device($this->own, 'hostname', ['hostname' => 'X1', 'name' => 'DESKTOP-ABC123', 'last_user' => 'lee.sample']);
        $this->device($this->own, 'hostname', ['hostname' => 'desktop-abc123', 'last_user' => 'dana.example']);

        foreach ([$this->own, null] as $client) {
            $ticket = $this->ticket($client, 'trouble on DESKTOP-ABC123');
            $this->runResolver($ticket);
            $this->assertSame($dana->id, $ticket->fresh()->contact_id);
        }
    }

    /** The whole text is compared, so a computer name can only come in by changing this test. */
    public function test_the_ai_prompt_holds_only_made_up_computer_names(): void
    {
        Setting::setValue('triage_stage_contact_allcaps', '');
        config(['services.ai.api_key' => 'test-value']);
        $prompts = [];
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('complete')->once()->andReturnUsing(function (string $system, string $user) use (&$prompts) {
            $prompts = [$system, $user];

            return new AiResponse(text: 'NONE');
        });

        ContactResolver::resolve($this->ticket($this->own, 'it is slow'), $ai);

        $this->assertCount(2, $prompts);
        $this->assertSame('You are a hostname extraction assistant.', $prompts[0]);
        [$instructions, $ticketText] = explode("TICKET TEXT:\n", $prompts[1], 2);
        $this->assertSame(
            'Extract the computer hostname or device name from this IT support ticket text. '
            .'Look for the machine name that the ticket is about (e.g. DESKTOP-ABC123, MAPLE, BLUEBIRD, ACCOUNTING, PC42, etc.).'
            ."\n\nRespond with ONLY the hostname in uppercase, or NONE if no hostname is found.\n\n",
            $instructions,
        );
        $this->assertStringContainsString('it is slow', $ticketText);
    }
}
