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

        $this->assertNoPrivateTextAboveDebug();

        return $resolution;
    }

    /** The names and email address of every person, and the names on every device and client, in the test's database. */
    private function assertNoPrivateTextAboveDebug(): void
    {
        $private = Person::withTrashed()->get(['first_name', 'last_name', 'email'])->map->getAttributes()
            ->concat(Asset::withTrashed()->get(['hostname', 'name', 'last_user'])->map->getAttributes())
            ->concat(Client::withTrashed()->get(['name'])->map->getAttributes())
            ->flatten()->filter()->unique();
        $this->assertNotEmpty($private);
        foreach ($private as $text) {
            $this->assertStringNotContainsStringIgnoringCase((string) $text, json_encode($this->log, JSON_THROW_ON_ERROR));
        }
    }

    /** Runs $change once, right after the stored ticket is read for the write: after the lookup, before the check. */
    private function betweenLookupAndCheck(callable $change): void
    {
        $level = DB::transactionLevel();
        $done = false;
        DB::listen(function ($query) use (&$done, $change, $level): void {
            if (! $done && DB::transactionLevel() > $level && str_starts_with($query->sql, 'select * from '.DB::getQueryGrammar()->wrapTable('tickets'))) {
                $done = true;
                $change();
            }
        });
        $this->beforeApplicationDestroyed(function () use (&$done): void {
            $this->assertTrue($done, 'the change must have run');
        });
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

    public function test_no_further_candidate_is_tried_after_staff_changed_the_ticket(): void
    {
        $this->person($this->other);
        $this->person($this->own, 'lee@example.test');
        $ticket = $this->ticket(null, 'dana@example.test then lee@example.test');
        Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]);
        $looked = [];
        DB::listen(function ($query) use (&$looked): void {
            foreach (['dana@example.test', 'lee@example.test'] as $address) {
                if (str_contains($query->sql, DB::getQueryGrammar()->wrapTable('people')) && in_array($address, $query->bindings, true)) {
                    $looked[$address] = true;
                }
            }
        });

        $this->assertNull($this->runResolver($ticket));

        $this->assertNull($ticket->fresh()->contact_id);
        $this->assertSame(['dana@example.test'], array_keys($looked));
    }

    /** What staff do after the pipeline has loaded the ticket, with and without a match before the AI step. */
    #[DataProvider('staffChanges')]
    public function test_a_staff_change_ends_the_step_without_an_ai_call(string $change, bool $emailMatches): void
    {
        $this->person($this->other);
        $this->device($this->other, 'ai');
        $chosen = $this->person($this->own, 'lee@example.test');
        $ticket = $this->ticket($change === 'client set' ? null : $this->other, ($emailMatches ? 'dana@example.test wrote: ' : '').'trouble on the testboxone box');
        match ($change) {
            'client cleared' => Ticket::whereKey($ticket->id)->update(['client_id' => null]),
            'client changed', 'client set' => Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]),
            'contact set' => Ticket::whereKey($ticket->id)->update(['contact_id' => $chosen->id]),
            'deleted' => Ticket::whereKey($ticket->id)->delete(),
        };
        $before = Ticket::withTrashed()->find($ticket->id)->getAttributes();
        Setting::setValue('triage_stage_contact_allcaps', '');
        config(['services.ai.api_key' => 'test-value']);
        $this->assertTrue(AiConfig::isConfigured());
        $ai = $this->mock(AiClient::class);
        $ai->shouldNotReceive('complete');
        $this->log = [];

        $this->assertNull(ContactResolver::resolve($ticket, $ai));

        $this->assertSame($before, Ticket::withTrashed()->find($ticket->id)->getAttributes());
        $this->assertSame([['info', '[Triage] Contact resolution: nothing applied', ['ticket_id' => $ticket->id]]], $this->log);
        if ($change !== 'deleted') {
            $this->assertSame([$before['client_id'], $before['contact_id']], [$ticket->client_id, $ticket->contact_id]);
        }
    }

    public static function staffChanges(): array
    {
        $rows = [];
        foreach (['client cleared', 'client changed', 'client set', 'contact set', 'deleted'] as $change) {
            $rows["$change, an address matches"] = [$change, true];
            $rows["$change, nothing matches before the AI step"] = [$change, false];
        }

        return $rows;
    }

    /** The change comes at the last lookup before the AI step, so only a check after that lookup sees it. */
    public function test_a_staff_change_during_the_last_lookup_before_the_ai_step_ends_the_step(): void
    {
        $ticket = $this->ticket(null, 'trouble on TESTBOXONE');
        Setting::setValue('triage_stage_contact_allcaps', '1');
        config(['services.ai.api_key' => 'test-value']);
        $this->assertTrue(AiConfig::isConfigured());
        $ai = $this->mock(AiClient::class);
        $ai->shouldNotReceive('complete');
        $lookups = 0;
        DB::listen(function ($query) use (&$lookups, $ticket): void {
            // Two lookups for the one name: by hostname, then by device name.
            if (in_array('TESTBOXONE', $query->bindings, true) && ++$lookups === 2) {
                Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]);
            }
        });

        $this->assertNull(ContactResolver::resolve($ticket, $ai));

        $this->assertSame(2, $lookups);
        $this->assertSame([$this->own->id, null], [$ticket->client_id, $ticket->contact_id]);
    }

    #[DataProvider('staleMatches')]
    public function test_a_match_that_changed_after_the_lookup_is_refused(string $strategy, string $what, array $new, bool $ticketHasClient): void
    {
        $person = $this->person($this->own);
        $device = $this->device($this->own, 'hostname');
        [$text] = self::strategy($strategy);
        $ticket = $this->ticket($ticketHasClient ? $this->own : null, $text);
        $before = $ticket->getAttributes();
        $new = array_map(fn ($value) => $value === 'other' ? $this->other->id : $value, $new);
        $id = ['people' => $person->id, 'assets' => $device->id, 'clients' => $this->own->id][$what];
        $this->betweenLookupAndCheck(fn () => DB::table($what)->where('id', $id)->update($new));

        $this->assertNull($this->runResolver($ticket));

        $this->assertSame($before, $ticket->fresh()->getAttributes());
        $this->assertSame('[Triage] Contact match refused', $this->log[0][1]);
    }

    public static function staleMatches(): array
    {
        $rows = [];
        foreach ([true, false] as $hasClient) {
            $on = $hasClient ? 'ticket with a client' : 'ticket without a client';
            foreach (['inactive' => ['is_active' => false], 'deleted' => ['deleted_at' => '2026-01-01 00:00:00'], 'without a client' => ['client_id' => null]] as $name => $new) {
                $rows["person $name, by address, $on"] = ['email', 'people', $new, $hasClient];
                $rows["person $name, by computer name, $on"] = ['hostname', 'people', $new, $hasClient];
            }
            $rows["person moved, by computer name, $on"] = ['hostname', 'people', ['client_id' => 'other'], $hasClient];
            $rows["client deleted, by address, $on"] = ['email', 'clients', ['deleted_at' => '2026-01-01 00:00:00'], $hasClient];
            $rows["client deleted, by computer name, $on"] = ['hostname', 'clients', ['deleted_at' => '2026-01-01 00:00:00'], $hasClient];
            $rows["device moved, $on"] = ['hostname', 'assets', ['client_id' => 'other'], $hasClient];
            $rows["device deleted, $on"] = ['hostname', 'assets', ['deleted_at' => '2026-01-01 00:00:00'], $hasClient];
        }
        $rows['person moved, by address, ticket with a client'] = ['email', 'people', ['client_id' => 'other'], true];

        return $rows;
    }

    public function test_the_client_written_is_the_one_the_person_has_now(): void
    {
        $person = $this->person($this->other);
        $ticket = $this->ticket(null, 'mail from dana@example.test');
        $this->betweenLookupAndCheck(fn () => DB::table('people')->where('id', $person->id)->update(['client_id' => $this->own->id]));

        $resolution = $this->runResolver($ticket);

        $this->assertSame([$this->own->id, $person->id], [$ticket->fresh()->client_id, $ticket->fresh()->contact_id]);
        $this->assertSame($this->own->id, $resolution?->toArray()['client_id']);
    }

    public function test_the_client_written_is_the_one_a_device_without_people_has_now(): void
    {
        $device = $this->device($this->other, 'hostname');
        $ticket = $this->ticket(null, 'trouble on DESKTOP-ABC123');
        $this->betweenLookupAndCheck(fn () => DB::table('assets')->where('id', $device->id)->update(['client_id' => $this->own->id]));

        $this->assertNotNull($this->runResolver($ticket));

        $this->assertSame([$this->own->id, null], [$ticket->fresh()->client_id, $ticket->fresh()->contact_id]);
    }

    /** A ticket with a contact and no client. */
    #[DataProvider('contactWithoutClient')]
    public function test_the_stored_contact_decides_the_client(string $contactIs, bool $applied): void
    {
        $this->person($this->own);
        $contact = $this->person($contactIs === 'at another client' ? $this->other : $this->own, 'lee@example.test');
        match ($contactIs) {
            'inactive' => $contact->forceFill(['is_active' => false])->save(),
            'without a client' => $contact->forceFill(['client_id' => null])->save(),
            'deleted' => $contact->delete(),
            default => null,
        };
        $ticket = $this->ticket(null, 'mail from dana@example.test');
        $ticket->update(['contact_id' => $contact->id]);

        $this->assertSame($applied, $this->runResolver($ticket) !== null);

        // The contact is never replaced by the match.
        $this->assertSame([$applied ? $this->own->id : null, $contact->id], [$ticket->fresh()->client_id, $ticket->fresh()->contact_id]);
    }

    public static function contactWithoutClient(): array
    {
        return [
            'at the client of the match' => ['at the client of the match', true],
            'at another client' => ['at another client', false],
            'inactive' => ['inactive', false],
            'without a client' => ['without a client', false],
            'deleted' => ['deleted', false],
        ];
    }

    /** Later steps use the same ticket object: they must see the new client and contact, and no pending change. */
    public function test_the_ticket_object_shows_what_was_stored(): void
    {
        $person = $this->person($this->own);
        $ticket = $this->ticket(null, 'mail from dana@example.test')->load(['client', 'contact']);

        $this->assertNotNull($this->runResolver($ticket));

        $ticket->loadMissing(['client', 'contact']);
        $this->assertSame([$this->own->id, $person->id], [$ticket->client?->id, $ticket->contact?->id]);
        $this->assertSame([], $ticket->getDirty());
    }

    public function test_the_ticket_object_is_up_to_date_after_a_staff_change(): void
    {
        $this->person($this->other);
        $ticket = $this->ticket($this->other, 'mail from dana@example.test')->load(['client', 'contact']);
        Ticket::whereKey($ticket->id)->update(['client_id' => $this->own->id]);

        $this->assertNull($this->runResolver($ticket));

        $ticket->loadMissing('client');
        $this->assertSame($this->own->id, $ticket->client?->id);
        $this->assertSame([], $ticket->getDirty());
    }

    public function test_a_person_named_in_the_text_is_found_and_not_logged(): void
    {
        $this->person($this->own);
        $lee = $this->person($this->own, 'lee@example.test');
        $lee->forceFill(['first_name' => 'Lee', 'last_name' => 'Sample'])->save();
        $this->device($this->own, 'hostname');
        $ticket = $this->ticket($this->own, 'Lee Sample has trouble on DESKTOP-ABC123');

        $this->assertNotNull($this->runResolver($ticket));

        $this->assertSame($lee->id, $ticket->fresh()->contact_id);
    }

    public function test_a_failed_ai_call_logs_the_kind_of_error_and_not_its_text(): void
    {
        Setting::setValue('triage_stage_contact_allcaps', '');
        config(['services.ai.api_key' => 'test-value']);
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('complete')->once()->andThrow(new \RuntimeException('answer about Dana Example'));
        $ticket = $this->ticket($this->own, 'it is slow');
        $this->log = [];

        $this->assertNull(ContactResolver::resolve($ticket, $ai));

        $this->assertSame(
            ['warning', '[Triage] AI hostname extraction failed', ['ticket_id' => $ticket->id, 'error' => \RuntimeException::class]],
            $this->log[0],
        );
    }

    public function test_a_person_with_no_client_is_refused(): void
    {
        $this->person($this->other)->forceFill(['client_id' => null])->save();
        $ticket = $this->ticket($this->own, 'mail from dana@example.test');

        $this->assertNull($this->runResolver($ticket));
        $this->assertNull($ticket->fresh()->contact_id);
    }

    public function test_a_devices_last_user_who_is_inactive_is_not_the_contact(): void
    {
        $this->person($this->own)->forceFill(['is_active' => false])->save();
        $active = $this->person($this->own, 'lee@example.test');
        $active->forceFill(['first_name' => 'Lee', 'last_name' => 'Sample'])->save();
        $this->device($this->own, 'hostname', ['last_user' => 'dana.example']);
        $ticket = $this->ticket($this->own, 'trouble on DESKTOP-ABC123');

        $this->runResolver($ticket);

        $this->assertSame($active->id, $ticket->fresh()->contact_id);
    }

    public function test_an_inactive_person_is_not_found_by_address(): void
    {
        $this->person($this->own)->forceFill(['is_active' => false])->save();

        foreach ([$this->own, null] as $client) {
            $ticket = $this->ticket($client, 'mail from dana@example.test');
            $this->assertNull($this->runResolver($ticket));
            $this->assertNull($ticket->fresh()->contact_id);
        }
    }

    #[DataProvider('letterCases')]
    public function test_a_hostname_match_comes_before_a_name_match(string $hostname, string $name, string $inText): void
    {
        $dana = $this->person($this->own);
        $this->person($this->own, 'lee@example.test')->forceFill(['first_name' => 'Lee', 'last_name' => 'Sample'])->save();
        $this->device($this->own, 'hostname', ['hostname' => 'X1', 'name' => $name, 'last_user' => 'lee.sample']);
        $this->device($this->own, 'hostname', ['hostname' => $hostname, 'last_user' => 'dana.example']);

        foreach ([$this->own, null] as $client) {
            $ticket = $this->ticket($client, 'trouble on '.$inText);
            $this->runResolver($ticket);
            $this->assertSame($dana->id, $ticket->fresh()->contact_id);
        }
    }

    #[DataProvider('letterCases')]
    public function test_a_name_is_found_when_no_hostname_matches(string $hostname, string $name, string $inText): void
    {
        $person = $this->person($this->own);
        $this->device($this->own, 'hostname', ['hostname' => 'X1', 'name' => $name]);
        $ticket = $this->ticket($this->own, 'trouble on '.$inText);

        $this->runResolver($ticket);

        $this->assertSame($person->id, $ticket->fresh()->contact_id);
    }

    /** @return array<string, array{string, string, string}> stored hostname, stored name, text */
    public static function letterCases(): array
    {
        $cases = ['upper' => 'DESKTOP-ABC123', 'lower' => 'desktop-abc123', 'mixed' => 'Desktop-Abc123'];
        $rows = [];
        foreach ($cases as $stored => $value) {
            foreach ($cases as $text => $inText) {
                $rows["$stored stored, $text in the text"] = [$value, $value, $inText];
            }
        }

        return $rows;
    }

    /** Both texts sent to the AI are compared whole, for one ticket. */
    public function test_the_ai_prompt_has_exactly_these_example_computer_names(): void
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
        $this->assertSame(
            'Extract the computer hostname or device name from this IT support ticket text. '
            .'Look for the machine name that the ticket is about (e.g. DESKTOP-ABC123, MAPLE, BLUEBIRD, ACCOUNTING, PC42, etc.).'
            ."\n\nRespond with ONLY the hostname in uppercase, or NONE if no hostname is found.\n\nTICKET TEXT:\nplease look\nit is slow",
            $prompts[1],
        );
    }
}
