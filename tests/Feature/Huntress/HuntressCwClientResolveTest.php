<?php

namespace Tests\Feature\Huntress;

use App\Enums\TicketSource;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Huntress\HuntressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CW-format ingest client resolution (HuntressService::resolveClient). Huntress's CW
 * integration can send a company.id for the MSP's own client while the body links the
 * real tenant's https://<sub>.huntress.io/org/{id}/... record. The org id in a host-guarded
 * body URL that starts a token is used first, but only when the body yields exactly one
 * distinct org id and exactly one operational client carries that huntress_organization_id.
 * Otherwise the resolution is unchanged: company.id, then the org-name match from the title.
 *
 * Synthetic data only. The HTTP guards here cover Laravel's Http client only: setUp registers
 * no fake response, so with preventStrayRequests a request through the Http facade throws, and
 * assertPostConditions fails the test if one was even attempted (RequestSending) or recorded,
 * so such a request whose exception is swallowed is caught too. They cannot see HuntressClient
 * or HuntressWriteClient, which build their own Guzzle clients. The CW ingest path under test
 * makes no HuntressClient call; that was checked by reading the code, not by a guard in this
 * file: HuntressService, HuntressLinkService, HuntressLinkPolicy, AlertService, TicketService
 * and the Ticket/TicketNote observers reference neither client, and the jobs they dispatch are
 * queued (Queue::fake here).
 */
class HuntressCwClientResolveTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = 900001;

    private Client $mspOwn;

    private Client $tenant;

    private int $httpAttempts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::record();
        Event::listen(RequestSending::class, function () {
            $this->httpAttempts++;
        });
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

    protected function assertPostConditions(): void
    {
        $this->assertSame(0, $this->httpAttempts, 'an HTTP request was attempted on the CW ingest path');
        Http::assertNothingSent();
        parent::assertPostConditions();
    }

    private function ingest(string $description, ?int $companyId = null, string $summary = 'HIGH - Escalation: synthetic activity'): Ticket
    {
        return $this->ingestPayload([
            'summary' => $summary,
            'initialDescription' => $description,
            'company' => ['id' => $companyId ?? $this->mspOwn->id],
        ]);
    }

    private function ingestPayload(array $payload): Ticket
    {
        $result = app(HuntressService::class)->createTicketFromCw($payload);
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

    // (c) Lookalike hosts are ignored. ".huntress.io" (empty leading label) and "-huntress.io"
    // (label starting with "-") end in huntress.io without being a subdomain of it.
    public function test_lookalike_host_is_ignored(): void
    {
        foreach (['phish-huntress.io.invalid', 'huntress.io.evil.example', 'nothuntress.test', '.huntress.io', '-huntress.io', 'phish-huntress.io', 'evilhuntress.io', 'huntress.example'] as $i => $host) {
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
        $this->assertSame([
            'url_org_ids' => [self::ORG, 900002],
            'company_id' => $this->mspOwn->id,
        ], $multi[0][2], 'context is exactly the org ids and company.id');
        $flat = $multi[0][1].json_encode($multi[0][2]);
        foreach (['Synthetic Tenant', 'Synthetic MSP Own', $other->name, 'Escalation detail', 'Review the activity', 'See https'] as $leak) {
            $this->assertStringNotContainsString($leak, $flat);
        }
        $this->assertSame([], $this->warningsWithKey('resolved_client_id'));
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

        $first = $this->ingest($this->escalationBody(self::ORG));
        $this->assertSame($this->mspOwn->id, $first->client_id);

        // A distinct summary, so subject-hash dedup cannot hand back the first ticket.
        $second = $this->ingest($this->escalationBody(900003, esc: 7003), null, 'HIGH - Escalation: synthetic activity two');
        $this->assertNotSame($first->id, $second->id, 'second ingest made a fresh ticket');
        $this->assertSame($this->mspOwn->id, $second->client_id);
        $this->assertNotSame($prospect->id, $second->client_id);
        $this->assertSame(2, Ticket::count());
    }

    // A non-operational duplicate does not stop the one operational mapping from resolving.
    public function test_non_operational_duplicate_does_not_block_operational_mapping(): void
    {
        $this->allowDuplicateOrgMapping();
        Client::factory()->create(['is_active' => false, 'huntress_organization_id' => self::ORG]);

        $this->assertSame($this->tenant->id, $this->ingest($this->escalationBody(self::ORG))->client_id);
    }

    // (g) No org URL: company.id first, then the name match — both branches.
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

    // company.id 0, negative or absent: the URL org resolves and there is no disagreement warning.
    public function test_non_positive_or_missing_company_id_resolves_by_url_org_without_warning(): void
    {
        $this->recordLogs();

        foreach ([0, -1] as $i => $companyId) {
            $ticket = $this->ingest($this->escalationBody(self::ORG, esc: 7200 + $i), $companyId, "HIGH - Escalation: synthetic company {$i}");
            $this->assertSame($this->tenant->id, $ticket->client_id, "company.id {$companyId}");
        }
        $ticket = $this->ingestPayload([
            'summary' => 'HIGH - Escalation: synthetic no company',
            'initialDescription' => $this->escalationBody(self::ORG, esc: 7210),
        ]);
        $this->assertSame($this->tenant->id, $ticket->client_id, 'no company key');

        $this->assertSame(3, Ticket::count());
        $this->assertSame([], $this->warningsWithKey('resolved_client_id'));
    }

    // An http:// org URL does not count; resolution falls back to company.id.
    public function test_http_org_url_is_ignored(): void
    {
        $ticket = $this->ingest('Escalation detail: http://synthetic.huntress.io/org/'.self::ORG.'/escalations/7300');

        $this->assertSame($this->mspOwn->id, $ticket->client_id);
    }

    // The org id must be digits followed by "/": /org/{id} at the end of the body, /org/{id}abc/
    // or /org/{id}?x=1 does not count.
    public function test_org_id_must_be_followed_by_a_slash(): void
    {
        $bodies = [
            'Escalation detail: https://synthetic.huntress.io/org/'.self::ORG,
            'Escalation detail: https://synthetic.huntress.io/org/'.self::ORG.'abc/escalations/7311',
            'Escalation detail: https://synthetic.huntress.io/org/'.self::ORG.'?x=1',
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic slash {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $body);
        }
    }

    // A URL that does not start a token (embedded in another URL, or glued to a word) yields
    // no org id, so resolution falls back to company.id.
    public function test_org_url_not_starting_a_token_is_ignored(): void
    {
        $bodies = [
            'Open https://evil.example/?u=https://huntress.io/org/'.self::ORG.'/x',
            'xhttps://huntress.io/org/'.self::ORG.'/escalations/7321',
            'See:https://huntress.io/org/'.self::ORG.'/escalations/7322',
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic boundary {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $body);
        }
    }

    // A genuine link resolves at the start of the body, after whitespace, and inside quotes,
    // angle brackets, parentheses or square brackets.
    public function test_org_url_starting_a_token_resolves(): void
    {
        $url = 'https://synthetic.huntress.io/org/'.self::ORG.'/escalations/7330';
        $bodies = [
            $url.' is the escalation',
            "Detail:\n".$url,
            "Detail:\t".$url,
            'Link: "'.$url.'"',
            "Link: '".$url."'",
            'Link: <'.$url.'>',
            '<a href="'.$url.'">open</a>',
            '<p>'.$url.'</p>',
            'Detail ('.$url.')',
            'Detail ['.$url.']',
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic token {$i}");
            $this->assertSame($this->tenant->id, $ticket->client_id, $body);
        }
        $this->assertSame(count($bodies), Ticket::count());
    }

    // A URL embedded after "/", "#", "&", "," or ";" does not start a token: no org id, so
    // resolution falls back to company.id.
    public function test_org_url_after_other_separators_is_ignored(): void
    {
        $inner = 'https://huntress.io/org/'.self::ORG.'/';
        $bodies = [
            'Open https://evil.example/'.$inner,
            'Open https://evil.example/#'.$inner,
            'Open https://evil.example/?a=1&'.$inner,
            'a,'.$inner,
            'a;'.$inner,
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic separator {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $body);
        }
    }

    // The dot in huntress.io is literal: huntressxio is not huntress.io.
    public function test_host_with_any_character_for_the_dot_is_ignored(): void
    {
        $bodies = [
            'Escalation detail: https://huntressxio/org/'.self::ORG.'/escalations/7401',
            'Escalation detail: https://sub.huntressxio/org/'.self::ORG.'/escalations/7402',
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic dot {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $body);
        }
    }

    // A URL right after "?", "." or ")" does not start a token: no org id, so resolution falls
    // back to company.id.
    public function test_org_url_after_question_mark_dot_or_closing_paren_is_ignored(): void
    {
        $inner = 'https://huntress.io/org/'.self::ORG.'/escalations/7801';
        $bodies = [
            'x?'.$inner,
            'x.'.$inner,
            'x)'.$inner,
        ];
        foreach ($bodies as $i => $body) {
            $ticket = $this->ingest($body, null, "HIGH - Escalation: synthetic punctuation {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $body);
        }
    }

    // A host label counts only when it is word characters and "-": a label containing "!" or
    // "%" yields no org id, so resolution falls back to company.id.
    public function test_host_label_with_other_characters_is_ignored(): void
    {
        foreach (['a!b.huntress.io', 'a%2eb.huntress.io'] as $i => $host) {
            $ticket = $this->ingest($this->escalationBody(self::ORG, $host, 7810 + $i), null, "HIGH - Escalation: synthetic label {$i}");
            $this->assertSame($this->mspOwn->id, $ticket->client_id, $host);
        }
    }

    // The org id is at most 18 digits: a 19-digit id yields no org id even when a client is
    // mapped to exactly that id, so resolution falls back to company.id.
    public function test_nineteen_digit_org_id_is_ignored(): void
    {
        $big = Client::factory()->create(['is_active' => true, 'huntress_organization_id' => 1234567890123456789]);
        $this->assertSame(1234567890123456789, $big->fresh()->huntress_organization_id, 'the column holds the 19-digit id');

        $ticket = $this->ingest('Escalation detail: https://synthetic.huntress.io/org/1234567890123456789/escalations/7820');

        $this->assertSame($this->mspOwn->id, $ticket->client_id);
        $this->assertNotSame($big->id, $ticket->client_id);
    }

    // Only the /org/ path names an org: a mapped id under another path on a genuine huntress.io
    // host yields no org id, so resolution falls back to company.id.
    public function test_non_org_path_is_ignored(): void
    {
        $ticket = $this->ingest('Escalation detail: https://synthetic.huntress.io/agents/'.self::ORG.'/escalations/7830');

        $this->assertSame($this->mspOwn->id, $ticket->client_id);
    }

    // Ruled behaviour: a genuine token-start link to ORG plus a different mapped org named only
    // inside a redirect parameter resolves by ORG; the embedded URL is not counted, so there is
    // no multi-org warning.
    public function test_genuine_link_plus_embedded_other_org_resolves_by_genuine_link(): void
    {
        Client::factory()->create(['is_active' => true, 'huntress_organization_id' => 900002]);
        $this->recordLogs();

        $body = $this->escalationBody(self::ORG)
            ."\nRedirect: https://evil.example/r?u=https://huntress.io/org/900002/escalations/7501";
        $ticket = $this->ingest($body);

        $this->assertSame($this->tenant->id, $ticket->client_id);
        $this->assertSame([], $this->warningsWithKey('url_org_ids'));
    }

    // A body with no qualifying URL logs no multi-org warning.
    public function test_body_without_org_url_logs_no_multi_org_warning(): void
    {
        $this->recordLogs();

        $ticket = $this->ingest('No links in this body.');

        $this->assertSame($this->mspOwn->id, $ticket->client_id);
        $this->assertSame([], $this->warningsWithKey('url_org_ids'));
        foreach ($this->logs as [$level, $msg]) {
            $this->assertStringNotContainsString('more than one Huntress org', $msg, $level);
        }
    }

    // A non-numeric company.id ("abc", or a numeric-prefixed "<id>x") is logged as null in the
    // multi-org warning context.
    public function test_non_numeric_company_id_is_null_in_multi_org_warning(): void
    {
        Client::factory()->create(['is_active' => true, 'huntress_organization_id' => 900002]);
        $this->recordLogs();

        $body = $this->escalationBody(self::ORG)
            ."\nSee https://synthetic.huntress.io/org/900002/escalations/7602";
        foreach (['abc', $this->mspOwn->id.'x'] as $i => $companyId) {
            $ticket = $this->ingestPayload([
                'summary' => "HIGH - Incident on SYNTH-PC{$i} (Synthetic MSP Own)",
                'initialDescription' => $body,
                'company' => ['id' => $companyId],
            ]);
            $this->assertSame($this->mspOwn->id, $ticket->client_id, "company.id {$companyId}");
        }

        $multi = $this->warningsWithKey('url_org_ids');
        $this->assertCount(2, $multi);
        foreach ($multi as $warning) {
            $this->assertSame([
                'url_org_ids' => [self::ORG, 900002],
                'company_id' => null,
            ], $warning[2]);
        }
    }

    // A non-numeric company.id ("abc", or a numeric-prefixed "<id>x") never triggers the
    // disagreement warning when the URL org resolves.
    public function test_non_numeric_company_id_logs_no_disagreement(): void
    {
        $this->recordLogs();

        foreach (['abc', $this->mspOwn->id.'x'] as $i => $companyId) {
            $ticket = $this->ingestPayload([
                'summary' => "HIGH - Escalation: synthetic non-numeric {$i}",
                'initialDescription' => $this->escalationBody(self::ORG, esc: 7700 + $i),
                'company' => ['id' => $companyId],
            ]);
            $this->assertSame($this->tenant->id, $ticket->client_id, "company.id {$companyId}");
        }

        $this->assertSame(2, Ticket::count());
        $this->assertSame([], $this->warningsWithKey('resolved_client_id'));
    }
}
