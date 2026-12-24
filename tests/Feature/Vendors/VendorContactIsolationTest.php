<?php

namespace Tests\Feature\Vendors;

use App\Enums\ClientStage;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\ClientReportService;
use App\Services\Email\EmailRecipientResolver;
use App\Services\EmailService;
use App\Services\Vendors\VendorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** A vendor contact is not a person. Each test also proves the surface does return a real person. */
class VendorContactIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const VENDOR_ADDRESS = 'jordan@vendor.example';

    private Client $client;

    private Person $person;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();

        $this->client = Client::factory()->create(['name' => 'Example Dental Co.', 'stage' => ClientStage::Active]);
        $this->person = Person::create([
            'client_id' => $this->client->id, 'first_name' => 'Alex', 'last_name' => 'Sample', 'email' => 'alex@example.test', 'is_active' => true,
        ]);
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'contact_id' => $this->person->id]);

        $service = app(VendorService::class);
        $vendor = $service->createVendor(['name' => 'Example Backup Co.', 'support_email' => 'support@vendor.example']);
        $service->createContact($vendor, ['name' => 'Jordan Vendorperson', 'email' => self::VENDOR_ADDRESS]);
        $service->linkTicket($this->ticket, $vendor);
    }

    public function test_people_lists_do_not_show_vendor_contacts(): void
    {
        $this->actingAs(User::factory()->create());

        foreach ([route('people.index', ['status' => 'all']), route('clients.people', $this->client)] as $url) {
            $this->get($url)->assertOk()->assertSee('alex@example.test')
                ->assertDontSee(self::VENDOR_ADDRESS)->assertDontSee('Vendorperson')->assertDontSee('support@vendor.example');
        }
    }

    public function test_person_search_does_not_return_vendor_contacts(): void
    {
        foreach ([null, $this->client->id] as $clientId) {
            $search = fn (string $query): string => json_encode((new AssistantToolExecutor(ticket: null, clientId: $clientId, userId: null))
                ->execute('find_persons', ['query' => $query, 'include_inactive' => true]));

            $this->assertStringContainsString('alex@example.test', $search('alex'));
            foreach (['Vendorperson', 'vendor.example'] as $query) {
                $this->assertStringNotContainsString(self::VENDOR_ADDRESS, $search($query));
            }
        }
    }

    public function test_recipient_candidates_do_not_include_linked_vendor_addresses(): void
    {
        $emails = app(EmailRecipientResolver::class)->candidates($this->ticket)->allEmails();

        $this->assertContains('alex@example.test', $emails);
        $this->assertNotContains(self::VENDOR_ADDRESS, $emails);
        $this->assertNotContains('support@vendor.example', $emails);
    }

    public function test_client_reports_do_not_mention_or_reach_vendor_contacts(): void
    {
        $this->ticket->forceFill(['resolved_at' => now(), 'subject' => 'Example report ticket'])->save();
        $service = app(ClientReportService::class);
        [$start, $end] = [now()->subDay(), now()->addDay()];
        $data = $service->gatherData($this->client, $start, $end);
        $report = json_encode($data).$service->buildMarkdown($this->client, $start, $end, $data, null);

        $this->assertStringContainsString('Example report ticket', $report);
        $this->assertStringNotContainsString('vendor.example', $report);
        $this->assertStringNotContainsString('Vendorperson', $report);

        $this->mock(EmailService::class)->shouldReceive('sendNew')->once()
            ->withArgs(fn (string $to): bool => $to === 'alex@example.test');
        $this->assertFalse($service->emailReport($this->client, $report, $start, $end)['sent']);
        $this->person->update(['is_primary' => true]);
        $this->assertTrue($service->emailReport($this->client, $report, $start, $end)['sent']);
    }

    public function test_portal_login_lookup_does_not_find_vendor_contacts(): void
    {
        Setting::setValue('portal_enabled', '1');
        $this->person->forceFill(['portal_enabled' => true, 'password' => 'example-passphrase'])->save();
        $provider = Auth::guard('portal')->getProvider();

        $this->assertSame($this->person->id, $provider->retrieveByCredentials(['email' => 'alex@example.test'])?->id);
        $this->assertNotNull(Password::broker('portal')->getUser(['email' => 'alex@example.test']));
        foreach ([self::VENDOR_ADDRESS, 'support@vendor.example'] as $address) {
            $this->assertNull($provider->retrieveByCredentials(['email' => $address]));
            $this->assertNull(Password::broker('portal')->getUser(['email' => $address]));
        }
    }
}
