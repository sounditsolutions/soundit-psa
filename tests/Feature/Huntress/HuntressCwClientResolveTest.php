<?php

namespace Tests\Feature\Huntress;

use App\Enums\TicketSource;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Huntress\HuntressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CW-format ingest client resolution (HuntressService::resolveClient). Huntress's CW
 * integration can send a company.id for the MSP's own client while the body links the
 * real tenant's https://<sub>.huntress.io/org/{id}/... record. The org id in a host-guarded
 * body URL is used first, but only when the body yields exactly one distinct org id and
 * exactly one operational client carries that huntress_organization_id. Otherwise the
 * resolution is unchanged: company.id, then the exact org-name match from the title.
 *
 * Synthetic data only; no vendor request is made on this path (preventStrayRequests).
 */
class HuntressCwClientResolveTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = 900001;

    private Client $mspOwn;

    private Client $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();
        $user = User::factory()->create();
        Setting::setValue('huntress_system_user_id', (string) $user->id);

        // The client a misbehaving CW integration names in company.id.
        $this->mspOwn = Client::factory()->create([
            'name' => 'Synthetic MSP Own',
            'is_active' => true,
            'huntress_organization_id' => 900999,
        ]);
        // The tenant the body URL's org id is mapped to.
        $this->tenant = Client::factory()->create([
            'name' => 'Synthetic Tenant',
            'is_active' => true,
            'huntress_organization_id' => self::ORG,
        ]);
    }

    private function ingest(string $description, ?int $companyId = null, string $summary = 'HIGH - Escalation: synthetic activity'): Ticket
    {
        $result = app(HuntressService::class)->createTicketFromCw([
            'summary' => $summary,
            'initialDescription' => $description,
            'company' => ['id' => $companyId ?? $this->mspOwn->id],
        ]);
        $this->assertGreaterThan(0, $result['id'], 'ingest dropped the incident');

        return Ticket::where('source', TicketSource::Huntress->value)->findOrFail($result['id']);
    }

    private function escalationBody(int $org, string $host = 'synthetic.huntress.io', int $esc = 7001): string
    {
        return "Escalation detail: https://{$host}/org/{$org}/escalations/{$esc}\nReview the activity.";
    }

    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $logs = [];

    /** Record every log call (level, message, context) on $this->logs. */
    private function recordLogs(): void
    {
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            Log::shouldReceive($level)->andReturnUsing(function ($msg, $ctx = []) use ($level) {
                $this->logs[] = [$level, (string) $msg, (array) $ctx];
            });
        }
    }

    /** @return list<array{0: string, 1: string, 2: array}> */
    private function warningsWithKey(string $key): array
    {
        return array_values(array_filter($this->logs,
            fn ($l) => $l[0] === 'warning' && array_key_exists($key, $l[2])));
    }

    // (a) URL org beats a conflicting company.id; disagreement warning carries ids only.
    public function test_url_org_beats_conflicting_company_id_and_warns_with_ids_only(): void
    {
        $this->recordLogs();

        $ticket = $this->ingest($this->escalationBody(self::ORG));

        $this->assertSame($this->tenant->id, $ticket->client_id);

        $disagree = $this->warningsWithKey('resolved_client_id');
        $this->assertCount(1, $disagree, 'exactly one disagreement warning');
        $ctx = $disagree[0][2];
        $this->assertSame([
            'url_org_id' => self::ORG,
            'resolved_client_id' => $this->tenant->id,
            'company_id' => $this->mspOwn->id,
        ], $ctx, 'context is exactly the three ids');
        $flat = json_encode($ctx).$disagree[0][1];
        $this->assertStringNotContainsString('Synthetic Tenant', $flat);
        $this->assertStringNotContainsString('Synthetic MSP Own', $flat);
        $this->assertStringNotContainsString('Escalation detail', $flat);
    }

    // Control: same org URL twice is one distinct id and still resolves via the URL org.
    public function test_same_org_url_repeated_is_one_distinct_id(): void
    {
        $body = $this->escalationBody(self::ORG)
            ."\nAlso: https://synthetic.huntress.io/org/".self::ORG.'/escalations/7001/details';

        $this->assertSame($this->tenant->id, $this->ingest($body)->client_id);
    }

    // URL org agreeing with company.id: no disagreement warning.
    public function test_agreeing_company_id_logs_no_disagreement(): void
    {
        $this->recordLogs();

        $ticket = $this->ingest($this->escalationBody(self::ORG), $this->tenant->id);

        $this->assertSame($this->tenant->id, $ticket->client_id);
        $this->assertSame([], $this->warningsWithKey('resolved_client_id'));
    }

    // (b) Unmapped org falls back to company.id.
    public function test_unmapped_org_falls_back_to_company_id(): void
    {
        $this->assertSame($this->mspOwn->id, $this->ingest($this->escalationBody(912345))->client_id);
    }

    // (c) Lookalike hosts are ignored.
    public function test_lookalike_host_is_ignored(): void
    {
        foreach (['phish-huntress.io', 'huntress.io.evil.example', 'nothuntress.io'] as $i => $host) {
            $ticket = $this->ingest($this->escalationBody(self::ORG, $host, 7100 + $i));
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $host);
        }
    }

    // (d) Two distinct org ids fall back to company.id and warn.
    public function test_two_distinct_org_ids_fall_back_and_warn(): void
    {
        $other = Client::factory()->create(['is_active' => true, 'huntress_organization_id' => 900002]);
        $this->recordLogs();

        $body = $this->escalationBody(self::ORG)
            ."\nSee https://synthetic.huntress.io/org/900002/escalations/7002";
        $ticket = $this->ingest($body);

        $this->assertSame($this->mspOwn->id, $ticket->client_id);
        $this->assertNotSame($other->id, $ticket->client_id);
        $multi = $this->warningsWithKey('url_org_ids');
        $this->assertCount(1, $multi, 'two-org warning logged once');
        $this->assertSame([self::ORG, 900002], $multi[0][2]['url_org_ids']);
    }

    /**
     * The clients.huntress_organization_id column is UNIQUE in the schema today, so two rows
     * sharing an org id cannot exist there. The resolver still counts rather than taking the
     * first match; this lifts the index in the test database only, so that guard is exercised.
     */
    private function allowDuplicateOrgMapping(): void
    {
        Schema::table('clients', fn ($t) => $t->dropUnique('clients_huntress_organization_id_unique'));
    }

    // (e) Org mapped to two operational clients falls back to company.id.
    public function test_org_mapped_to_two_operational_clients_falls_back(): void
    {
        $this->allowDuplicateOrgMapping();
        Client::factory()->create(['is_active' => true, 'huntress_organization_id' => self::ORG]);

        $this->assertSame($this->mspOwn->id, $this->ingest($this->escalationBody(self::ORG))->client_id);
    }

    // (f) Org mapped only to a non-operational client falls back to company.id.
    public function test_org_mapped_only_to_non_operational_client_falls_back(): void
    {
        $this->tenant->update(['is_active' => false]);
        $prospect = Client::factory()->prospect()->create(['huntress_organization_id' => 900003]);

        $this->assertSame($this->mspOwn->id, $this->ingest($this->escalationBody(self::ORG))->client_id);
        $this->assertNotSame($prospect->id, $this->ingest($this->escalationBody(900003, esc: 7003))->client_id);
    }

    // A non-operational duplicate does not stop the one operational mapping from resolving.
    public function test_non_operational_duplicate_does_not_block_operational_mapping(): void
    {
        $this->allowDuplicateOrgMapping();
        Client::factory()->create(['is_active' => false, 'huntress_organization_id' => self::ORG]);

        $this->assertSame($this->tenant->id, $this->ingest($this->escalationBody(self::ORG))->client_id);
    }

    // (g) No org URL: company.id first, then the exact name match — both branches.
    public function test_no_org_url_uses_company_id(): void
    {
        $ticket = $this->ingest('No links in this body.', $this->tenant->id,
            'HIGH - Incident on SYNTH-PC (Synthetic MSP Own)');

        $this->assertSame($this->tenant->id, $ticket->client_id);
    }

    public function test_no_org_url_falls_back_to_name_match(): void
    {
        $ticket = $this->ingest('No links in this body.', 0,
            'HIGH - Incident on SYNTH-PC (Synthetic Tenant)');

        $this->assertSame($this->tenant->id, $ticket->client_id);
    }

    public function test_no_org_url_unresolvable_is_still_dropped(): void
    {
        $result = app(HuntressService::class)->createTicketFromCw([
            'summary' => 'HIGH - Incident on SYNTH-PC (Nobody Synthetic)',
            'initialDescription' => 'No links in this body.',
            'company' => ['id' => 0],
        ]);

        $this->assertSame(0, $result['id']);
        $this->assertSame(0, Ticket::count());
    }
}
