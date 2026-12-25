<?php

namespace Tests\Feature\Triage;

use App\Enums\TicketStatus;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TriageRun;
use App\Services\Triage\AssetMatcher;
use App\Services\Triage\ContactResolution;
use App\Services\Triage\TriagePipeline;
use App\Services\Wiki\Mining\WikiTicketContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** What a triage run stores about the contact it found and the device it linked: ids, no names. */
class TriageRunStoredNamesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Person $person;

    private Asset $device;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->client = Client::factory()->create(['name' => 'Example Bakery']);
        $this->person = Person::create([
            'client_id' => $this->client->id, 'first_name' => 'Dana', 'last_name' => 'Sample',
            'email' => 'dana@example.test', 'is_active' => true,
        ]);
        $this->device = Asset::factory()->create([
            'client_id' => $this->client->id, 'hostname' => 'DESKTOP-ABC123', 'name' => 'DESKTOP-ABC123',
            'asset_type' => 'Workstation', 'last_user' => 'dana.sample',
        ]);
        $this->ticket = Ticket::factory()->create([
            'client_id' => null, 'contact_id' => null, 'status' => TicketStatus::New,
            'subject' => 'please look', 'description' => 'trouble on DESKTOP-ABC123',
        ])->fresh();
    }

    private function assertNoNames(string $text): void
    {
        foreach (['dana', 'sample', 'bakery', 'abc123'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, $text);
        }
    }

    public function test_the_stored_run_holds_ids_and_the_method_and_no_name(): void
    {
        foreach (['junk_filter', 'classification', 'technical_triage'] as $stage) {
            Setting::setValue("triage_stage_{$stage}", '');
        }

        $run = app(TriagePipeline::class)->run($this->ticket)->fresh();

        $this->assertSame([], $run->errors);
        // JSON columns do not keep the order of keys on every database.
        $this->assertEqualsCanonicalizing(['contact_resolution', 'asset_assignment'], array_keys($run->stage_results));
        $this->assertEquals([
            'person_id' => $this->person->id, 'client_id' => $this->client->id,
            'asset_id' => $this->device->id, 'method' => 'hostname',
        ], $run->stage_results['contact_resolution']);
        $this->assertEquals([
            'matched' => true, 'asset_id' => $this->device->id, 'method' => 'auto_match',
        ], $run->stage_results['asset_assignment']);
        $this->assertNoNames($run->getRawOriginal('stage_results'));
    }

    /** The wiki mining context is what reads a stored run as text, and it reads the technical part only. */
    public function test_the_wiki_context_still_gets_the_technical_part(): void
    {
        TriageRun::create([
            'ticket_id' => $this->ticket->id, 'mode' => 'triage', 'status' => 'completed',
            'triggered_by' => 'auto', 'started_at' => now(), 'stages_completed' => [], 'errors' => [],
            'stage_results' => [
                'contact_resolution' => (new ContactResolution($this->person, $this->client, $this->device, 'hostname'))->toArray(),
                'technical_triage' => ['cause' => 'the disk is full'],
            ],
        ]);

        $context = app(WikiTicketContext::class)->build($this->ticket);

        $this->assertStringContainsString("TRIAGE ANALYSIS:\nthe disk is full", $context);
    }

    public function test_the_linked_device_is_logged_by_id_only(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines): void {
            if ($m->level !== 'debug') {
                $lines[] = [$m->message, $m->context];
            }
        });
        $this->ticket->update(['client_id' => $this->client->id, 'contact_id' => $this->person->id]);
        $lines = [];

        $this->assertSame($this->device->id, AssetMatcher::match($this->ticket)?->id);

        $this->assertSame(['[Triage] Asset linked to ticket'], array_column($lines, 0));
        $this->assertSame([$this->ticket->id, $this->device->id], [$lines[0][1]['ticket_id'], $lines[0][1]['asset_id']]);
        $this->assertNoNames(json_encode($lines, JSON_THROW_ON_ERROR));
    }
}
