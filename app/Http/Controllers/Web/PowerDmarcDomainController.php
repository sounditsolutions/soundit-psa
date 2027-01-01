<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientPowerdmarcDomain;
use App\Models\ClientPowerdmarcKey;
use App\Services\PowerDmarc\PowerDmarcClient;
use App\Services\PowerDmarc\PowerDmarcClientException;
use App\Support\PowerDmarcConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Settings > Integrations > PowerDMARC > Domain Mapping (issue #689).
 *
 * Mirrors UnifiSiteController. The mapping stores the PAIR powerdmarc_domain_id
 * (the vendor's numeric domain id — the read grain) + domain_name (the display
 * copy the tool surface matches a `domain` argument against). The name is
 * resolved SERVER-SIDE from the vendor's own /api/v1/domains listing at save
 * time, never from the submitted form: PowerDmarcReadOnlyToolset's domain
 * resolution trusts the pair, and letting the browser supply the name would let
 * a tampered request alias a client onto an arbitrary domain string.
 *
 * Mappings live in the client_powerdmarc_domains pivot: a client may map to
 * MANY domains (several mail domains), while a DOMAIN still maps to at most one
 * client (the pivot's UNIQUE on powerdmarc_domain_id). The page is one row per
 * domain with a client dropdown, so N domains → 1 client is expressed by
 * choosing the same client on several rows.
 *
 * Field names in the projection below come from the vendor's OpenAPI spec via
 * PowerDmarcClient::listDomains — see that docblock and
 * tests/Fixtures/powerdmarc/list_domains.json.
 */
class PowerDmarcDomainController extends Controller
{
    /**
     * Masked placeholder for an already-stored per-client key — same convention
     * as IntegrationsController::SECRET_MASK: submitting it back (or blank)
     * means "keep the stored value".
     */
    private const SECRET_MASK = '••••••••';

    /**
     * The one aggregate status the key test asks for, to keep it to one call.
     * Chosen on the expectation that a domain in normal use has passing mail.
     * It can still be empty while another status has rows, so the empty reply
     * names the status and the dates it asked for.
     */
    private const KEY_TEST_STATUS = 'compliant';

    private const KEY_TEST_DAYS = 7;

    private const KEY_TEST_PER_PAGE = 5;

    public function index()
    {
        if (! PowerDmarcConfig::isConfigured()) {
            return redirect()->route('settings.integrations')
                ->with('error', 'PowerDMARC is not configured. Add an API key first.');
        }

        // A failed account-level listing renders INLINE rather than bouncing to
        // the Integrations page (ops 440/442): on an MSSP account the /domains
        // route can 403 under the account key, and the per-client key entry
        // below is exactly the remedy — a redirect would make the fix
        // unreachable from its own error.
        $domainsError = null;
        try {
            $domains = $this->fetchDomains();
        } catch (\Throwable $e) {
            $domains = [];
            $domainsError = $e->getMessage();
        }

        // domain id => the client mapped to it, for per-row preselection. Joining
        // through Client::query() keeps the soft-delete scope (a trashed client
        // reads unmapped).
        $mappedClients = Client::query()
            ->join('client_powerdmarc_domains', 'client_powerdmarc_domains.client_id', '=', 'clients.id')
            ->get(['clients.id', 'clients.name', 'client_powerdmarc_domains.powerdmarc_domain_id'])
            ->keyBy('powerdmarc_domain_id');

        $allClients = Client::operational()->orderBy('name')->get(['id', 'name']);

        // A client that has LEFT the operational() scope (inactive, prospect, …)
        // can still hold mappings. It must stay in the dropdown: otherwise its row
        // renders '— Not mapped —' while the Status column says 'Mapped', and the
        // next save of ANY row posts '' for it and silently deletes the mapping.
        $missingClientIds = $mappedClients->pluck('id')->diff($allClients->pluck('id'));
        if ($missingClientIds->isNotEmpty()) {
            $allClients = $allClients
                ->concat(Client::whereIn('id', $missingClientIds->all())->get(['id', 'name']))
                ->sortBy('name')
                ->values();
        }

        // Per-client API keys (ops 440/442): the operational clients, plus any
        // client that has a mapped domain or already holds a key. A soft-deleted
        // client counts as unmapped here, so it is listed only for its key. A mapped
        // client that has left the operational scope can still need a key for its
        // reports, and a key on such a client must stay visible, or it could
        // never be cleared or rotated. withTrashed() because SOFT-DELETING a client
        // (ordinary offboarding) leaves the key row behind — the FK cascade only
        // fires on a hard delete — and a credential nobody can see is a
        // credential nobody can revoke.
        $clientKeys = ClientPowerdmarcKey::get()->keyBy('client_id');
        $keyClients = Client::operational()->orderBy('name')->get(['id', 'name']);
        $mappedClientIds = $mappedClients->pluck('id')->unique()->values();
        $missingKeyClientIds = $clientKeys->keys()->merge($mappedClientIds)->unique()->diff($keyClients->pluck('id'));
        if ($missingKeyClientIds->isNotEmpty()) {
            $keyClients = $keyClients
                ->concat(Client::withTrashed()->whereIn('id', $missingKeyClientIds->all())->get(['id', 'name']));
        }

        // Clients with a mapped domain first, then the rest (soft-deleted clients
        // among them); by name in each group.
        $isMapped = $mappedClientIds->flip();
        $keyClients = $keyClients
            ->sort(fn ($a, $b) => ($isMapped->has($b->id) <=> $isMapped->has($a->id)) ?: strcasecmp($a->name, $b->name))
            ->values();

        return view('settings.powerdmarc-domains', [
            'domains' => $domains,
            'domainsError' => $domainsError,
            'mappedClients' => $mappedClients,
            'allClients' => $allClients,
            'keyClients' => $keyClients,
            'clientKeys' => $clientKeys,
            'isMapped' => $isMapped,
            'mappedWithoutKey' => $mappedClientIds->diff($clientKeys->keys())->count(),
            'isPartnerAccount' => PowerDmarcConfig::msspBaseUrl() !== null,
        ]);
    }

    public function update(Request $request)
    {
        if (! PowerDmarcConfig::isConfigured()) {
            return redirect()->route('settings.integrations')
                ->with('error', 'PowerDMARC is not configured. Add an API key first.');
        }

        // The form is one row per VISIBLE domain. Keep every submitted domain id
        // (including deselections, value '') so we re-assert exactly the rows the
        // operator saw; domains not on the form are left untouched.
        $submitted = collect((array) $request->input('mappings', []))
            ->mapWithKeys(fn ($clientId, $domainId) => [(string) $domainId => trim((string) $clientId)]);

        $selected = $submitted->filter(fn ($clientId) => $clientId !== '');

        // Domain names come from the live vendor listing at save time (see class
        // docblock). If the listing cannot be fetched, save nothing — a save that
        // wrote domain ids with stale or missing names would half-break the tool
        // surface's domain resolution while looking successful.
        try {
            $domains = $this->fetchDomains();
        } catch (\Throwable $e) {
            return redirect()->route('settings.powerdmarc-domains.index')
                ->with('error', "Could not save mappings — the PowerDMARC domain listing failed ({$e->getMessage()}). Existing mappings were left untouched.");
        }

        // A domain that dropped out of the live listing between render and save
        // cannot be re-asserted (its name is unverifiable) — so it must not be
        // DELETED either. Wiping a row we then refuse to rewrite would destroy a
        // mapping under a success flash. Only still-visible domains are re-asserted.
        $visible = $submitted->keys()->filter(fn ($domainId) => isset($domains[(string) $domainId]));

        // EVERY submitted domain that dropped out of the listing — not only the
        // ones still carrying a client. A row the operator set back to
        // '— Not mapped —' is excluded from the delete above along with the
        // rest, so its mapping SURVIVES; reporting only the still-selected ones
        // would drop an explicit revoke under a green "Saved N" flash, and the
        // row is gone from the reload too, so the operator could never see it.
        $unresolvable = $submitted->reject(fn ($clientId, $domainId) => isset($domains[(string) $domainId]));
        $skipped = $unresolvable->keys()->map(fn ($domainId) => (string) $domainId)->values()->all();
        // A revoke is only real if there is a mapping left to survive it. The
        // form posts '' for every untouched '— Not mapped —' row as well as for
        // a deliberate deselection, so filtering on the posted value alone would
        // report every never-mapped domain that merely dropped out of the
        // listing as an operator-cleared mapping that is 'still in force' — an
        // unhedged claim about DB state that was never checked, and one that
        // buries a genuine surviving revoke among the false ones. Confirm
        // against the pivot instead. (These domains are excluded from the
        // delete below, so the rows are the same before and after it.)
        $deselected = $unresolvable
            ->filter(fn ($clientId) => $clientId === '')
            ->keys()
            ->map(fn ($domainId) => (string) $domainId)
            ->values();
        $revoked = $deselected->isEmpty()
            ? []
            : ClientPowerdmarcDomain::whereIn('powerdmarc_domain_id', $deselected->all())
                ->whereHas('client')
                ->pluck('powerdmarc_domain_id')
                ->map(fn ($domainId) => (string) $domainId)
                ->values()
                ->all();

        DB::transaction(function () use ($visible, $selected, $domains) {
            // Re-assert only the domains shown in this form AND still visible to
            // the API key: drop their current pivot rows, then insert the chosen
            // ones. Deleting by domain id (the pivot is not soft-deleted) also
            // clears a row held by a soft-deleted client, so remapping that domain
            // to a live client cannot collide on the UNIQUE.
            ClientPowerdmarcDomain::whereIn('powerdmarc_domain_id', $visible->all())->delete();

            foreach ($selected as $domainId => $clientId) {
                $domain = $domains[(string) $domainId] ?? null;

                if ($domain === null) {
                    // No longer visible: its existing mapping was deliberately
                    // excluded from the delete above, so it survives untouched.
                    continue;
                }

                ClientPowerdmarcDomain::create([
                    'client_id' => (int) $clientId,
                    'powerdmarc_domain_id' => $domain['domain_id'],
                    'domain_name' => $domain['name'],
                ]);
            }
        });

        // Saved = the rows actually re-asserted: selected AND still visible.
        // Deriving it by subtracting $skipped would now under-count, because
        // $skipped also holds deselections that were never in $selected.
        $saved = $selected->keys()->filter(fn ($domainId) => isset($domains[(string) $domainId]))->count();

        $message = "Saved {$saved} PowerDMARC domain mapping(s).";
        if ($skipped !== []) {
            $message .= ' Skipped '.count($skipped).' domain(s) no longer visible to this API key: '.implode(', ', $skipped).'. Any existing mapping for those domains was left untouched.';
        }
        if ($revoked !== []) {
            // The operator explicitly asked to UNMAP these and we could not do
            // it. Say so by name: a silent drop here leaves every powerdmarc_*
            // read for that client resolving to a domain the key cannot see.
            $message .= ' NOT unmapped: '.implode(', ', $revoked).' — you cleared the client for '
                .(count($revoked) === 1 ? 'that domain' : 'those domains')
                .', but it is no longer in the PowerDMARC listing, so the existing mapping could not be removed and is still in force.';
        }

        return redirect()->route('settings.powerdmarc-domains.index')
            ->with('success', $message);
    }

    /**
     * Auto-match PowerDMARC domains to clients by exact (lowercased) match of the
     * vendor domain name against the client's name. Only fills unmapped domains
     * and unmapped clients — never overwrites existing mappings. Writes the
     * id + name pair, same as a manual save.
     */
    public function autoMatch()
    {
        if (! PowerDmarcConfig::isConfigured()) {
            return redirect()->route('settings.integrations')
                ->with('error', 'PowerDMARC is not configured. Add an API key first.');
        }

        try {
            $domains = $this->fetchDomains();
        } catch (\Throwable $e) {
            return redirect()->route('settings.powerdmarc-domains.index')
                ->with('error', "Could not list PowerDMARC domains: {$e->getMessage()}");
        }

        // Lookup: lowercase client name → client, clients with no domain yet only.
        $clientsByName = Client::operational()
            ->whereDoesntHave('powerdmarcDomains')
            ->get(['id', 'name'])
            ->keyBy(fn ($client) => mb_strtolower(trim($client->name)));

        $matched = 0;

        foreach ($domains as $domain) {
            // A domain already mapped to any client (the pivot's UNIQUE holds it)
            // is never re-assigned by auto-match.
            if (ClientPowerdmarcDomain::where('powerdmarc_domain_id', $domain['domain_id'])->exists()) {
                continue;
            }

            $key = mb_strtolower(trim($domain['name']));
            if ($key === '') {
                continue;
            }

            $client = $clientsByName->get($key);

            if ($client) {
                ClientPowerdmarcDomain::create([
                    'client_id' => $client->id,
                    'powerdmarc_domain_id' => $domain['domain_id'],
                    'domain_name' => $domain['name'],
                ]);
                // Remove from lookup so the same client isn't matched twice.
                $clientsByName->forget($key);
                $matched++;
            }
        }

        $message = $matched > 0
            ? "Auto-matched {$matched} domain(s) by name."
            : 'No new matches found. Domains may need manual mapping.';

        return redirect()->route('settings.powerdmarc-domains.index')
            ->with($matched > 0 ? 'success' : 'info', $message);
    }

    /**
     * Save per-client PowerDMARC API keys (ops 440/442). Follows the
     * IntegrationsController secret conventions: a blank submit or the masked
     * placeholder means "keep the stored key" — removal is only ever the
     * explicit per-row clear checkbox, so a mask that fails to round-trip can
     * never silently delete a credential. A newly stored key resets
     * verified_at: it has not passed a Test Connection yet.
     *
     * Admin-gated in routes (RequireAdmin) — this is a credential write, the
     * same class as powerdmarc.update (#762/#763).
     */
    public function updateKeys(Request $request)
    {
        // PowerDMARC keys are vendor JWTs (>1300 chars today) — the 5000 cap and
        // the rendered page-level errors are the #751 lesson: max:500 bounced
        // Charlie's real token with an invisible error.
        $validated = $request->validate([
            'keys' => 'nullable|array',
            'keys.*' => 'nullable|string|max:5000',
            'clear' => 'nullable|array',
        ]);

        $submitted = collect((array) ($validated['keys'] ?? []))
            ->mapWithKeys(fn ($value, $clientId) => [(string) $clientId => trim((string) $value)]);
        $cleared = collect((array) ($validated['clear'] ?? []))->keys()->map(fn ($id) => (string) $id);

        // Only rows for clients that actually exist are touched — an unknown id
        // in a tampered form is skipped, not an FK error page. withTrashed()
        // matches the index(): a soft-deleted client keeps its key row, so its
        // credential must stay clearable and rotatable here too.
        $validIds = Client::withTrashed()->whereIn('id', $submitted->keys()->merge($cleared)->unique()->all())
            ->pluck('id')
            ->map(fn ($id) => (string) $id);

        $saved = 0;
        $removed = 0;

        foreach ($cleared as $clientId) {
            if (! $validIds->contains($clientId)) {
                continue;
            }
            $removed += ClientPowerdmarcKey::where('client_id', (int) $clientId)->delete();
        }

        foreach ($submitted as $clientId => $value) {
            // A cleared row wins over anything typed into its input — the
            // checkbox is the explicit signal, and honoring a leftover mask or
            // stray paste would resurrect the key the operator just removed.
            if ($value === '' || $value === self::SECRET_MASK || $cleared->contains($clientId) || ! $validIds->contains($clientId)) {
                continue;
            }

            ClientPowerdmarcKey::updateOrCreate(
                ['client_id' => (int) $clientId],
                ['api_key' => $value, 'verified_at' => null],
            );
            $saved++;
        }

        $parts = [];
        if ($saved > 0) {
            $parts[] = "Saved {$saved} per-client PowerDMARC key(s) — use Test to verify each one.";
        }
        if ($removed > 0) {
            $parts[] = "Removed {$removed} per-client key(s).";
        }

        return redirect()->route('settings.powerdmarc-domains.index')
            ->with($parts === [] ? 'info' : 'success', $parts === [] ? 'No per-client key changes.' : implode(' ', $parts));
    }

    /**
     * Test one client's stored per-client key with the reads it exists for.
     *
     * A mapped client gets two reads of the same mapped domain, each caught on
     * its own: domain health, then one small page of the aggregate report by
     * sending source. The reply names both. PowerDMARC support confirmed that
     * the token needs the DMARC Aggregate Report permission, chosen while the
     * token is created, so verified_at follows the aggregate read:
     *  - it returned rows: verified, whatever domain health said;
     *  - it opened but was empty: verified only if domain health passed too;
     *    otherwise verified_at is left alone;
     *  - 401/403: not verified, and an earlier verified_at is cleared;
     *  - anything else (timeout, 429, 5xx, drift): verified_at is left alone.
     * Neither read shows which customer account the key was made in, so no
     * reply may say that the key belongs to this client.
     *
     * An unmapped client has no domain to read, so only /api/v1/me is tried and
     * verified_at is never set.
     *
     * A key that was replaced or removed while the reads ran gets no result: the
     * row is locked and compared with the key that was tested before it is written.
     *
     * A failed read is described by the HTTP status PowerDmarcClient reports with
     * it, if any, and otherwise as no answer or one that could not be read. That
     * status need not be an error: when the connection drops after a 200 has
     * arrived, the reply reads "failed (HTTP 200)". A timeout has no status, also
     * when it comes after the 200. The exception text is not repeated: it can
     * quote the request URL and the start of the vendor's body.
     *
     * Admin-gated in routes (RequireAdmin) like updateKeys: this signs an
     * outbound call with the stored credential, writes verified_at, and its
     * reply reveals which clients hold a key and whether it works.
     */
    public function testKey(Client $client)
    {
        $keyRow = ClientPowerdmarcKey::where('client_id', $client->id)->first();
        if ($keyRow === null) {
            return response()->json(['success' => false, 'message' => 'No per-client API key is stored for this client. Save one first.']);
        }

        $api = app(PowerDmarcClient::class)->withApiKey($keyRow->api_key);
        $mapping = $client->powerdmarcDomains()->first();

        if ($mapping === null) {
            $healthy = false;
            try {
                $healthy = $api->isHealthy();
            } catch (\Throwable) {
                // isHealthy() already swallows client exceptions; anything else falls through to the failure reply.
            }

            return response()->json([
                'success' => $healthy,
                'message' => $healthy
                    ? 'PowerDMARC accepted the key on its sign-in check (/me). This client has no mapped domain, so the report permission was not tested. Map a domain, then test again.'
                    : 'The PowerDMARC sign-in check (/me) did not pass: the key was refused or PowerDMARC did not answer properly. This client has no mapped domain, so the report permission was not tested.',
            ]);
        }

        $domainId = $mapping->powerdmarc_domain_id;
        $from = now()->subDays(self::KEY_TEST_DAYS)->toDateString();
        $to = now()->toDateString();

        $health = $this->probe(fn () => $api->getDomainHealth($domainId));
        $aggregate = $this->probe(fn () => $api->getAggregatePerSendingSource(
            $domainId, $from, $to, self::KEY_TEST_STATUS, page: 1, perPage: self::KEY_TEST_PER_PAGE,
        ));

        $verified = $aggregate['result'] === 'rows'
            || ($aggregate['result'] === 'empty' && $health['result'] === 'rows');

        // The reads can take a while, so the key may have been replaced or removed since.
        $verdict = DB::transaction(function () use ($keyRow, $verified, $aggregate): ?string {
            $current = ClientPowerdmarcKey::whereKey($keyRow->getKey())->lockForUpdate()->first();
            if ($current === null || $current->api_key !== $keyRow->api_key) {
                return null;
            }

            $wasVerified = $current->verified_at !== null;

            if ($verified) {
                $current->update(['verified_at' => now()]);

                return 'Key verified.';
            }

            if ($aggregate['result'] === 'refused') {
                $current->update(['verified_at' => null]);

                return 'Key not verified.'.($wasVerified ? ' Its earlier Verified mark was removed.' : '');
            }

            return 'This test did not confirm the key.'.($wasVerified ? ' Its earlier Verified mark was kept.' : '');
        });

        if ($verdict === null) {
            return response()->json([
                'success' => false,
                'message' => 'The key was changed while it was being tested, so nothing was recorded. Test again.',
            ]);
        }

        $aggregateText = $aggregate['result'] === 'empty'
            ? 'opened, but it had no rows (status '.self::KEY_TEST_STATUS.", {$from} to {$to})"
            : $aggregate['text'];
        $message = "{$verdict} DMARC aggregate report for {$mapping->domain_name}: {$aggregateText}. Domain health: {$health['text']}.";

        if ($aggregate['result'] === 'refused') {
            $message .= ' '.PowerDmarcConfig::CLIENT_TOKEN_STEPS;
        } elseif ($aggregate['result'] === 'empty') {
            $message .= ' This test saw no report data, and it cannot show which customer account the key was made in.';
        }

        return response()->json(['success' => $verified, 'message' => $message]);
    }

    /**
     * Run one read for testKey() and say how it ended. Never throws.
     *
     * The status is the code of a PowerDmarcClientException: that of the HTTP
     * response when the request itself failed with one, and otherwise 0, as for
     * a timeout or an answer without `data`. It is never matched in the
     * exception text, where a domain id of 403 would look like a refusal.
     *
     * `data` must be a list of rows, as the vendor's spec shapes both reads.
     * Anything else is an answer we cannot read, not an empty one. So is a list
     * with an empty row in it; that is our own rule. An empty object is decoded
     * to the same empty array as an empty list, so it counts as empty.
     *
     * @param  callable(): array<string, mixed>  $read
     * @return array{result: 'rows'|'empty'|'refused'|'failed', text: string}
     */
    private function probe(callable $read): array
    {
        try {
            $data = $read()['data'] ?? null;
        } catch (\Throwable $e) {
            $status = $e instanceof PowerDmarcClientException ? $e->getCode() : 0;

            if (in_array($status, [401, 403], true)) {
                return ['result' => 'refused', 'text' => "refused (HTTP {$status})"];
            }

            return ['result' => 'failed', 'text' => $status > 0
                ? "failed (HTTP {$status})"
                : 'failed (no answer, or one that could not be read)'];
        }

        if (! is_array($data) || ! array_is_list($data) || array_filter($data, fn ($row) => is_array($row) && $row !== []) !== $data) {
            return ['result' => 'failed', 'text' => 'failed (no answer, or one that could not be read)'];
        }

        return $data === []
            ? ['result' => 'empty', 'text' => 'opened, but it had no rows']
            : ['result' => 'rows', 'text' => 'passed'];
    }

    /**
     * All domains the API key can see, projected for this page and keyed by the
     * vendor domain id (as a string, for form round-tripping), sorted by name.
     *
     * TWO enumeration lanes (#801), chosen by config, never by fallback:
     * when powerdmarc_mssp_base_url is set the listing comes from the MSSP
     * tenant-portal surface (allMsspDomains) — the ONLY surface an MSSP account
     * key can enumerate, since the end-user /api/v1/domains route 403s that key
     * class as steady state. When it is unset, the end-user listing (allDomains)
     * is used exactly as before. Deliberately not a catch-and-fall-back: a
     * transient outage on the configured lane must render as the error banner
     * (#789's adjudicated behavior), not silently switch to a surface whose
     * rows may differ.
     *
     * ⚠️ FLAGGED ASSUMPTION (#801 open question): the MSSP rows' domain_id is
     * assumed to be THE SAME id space as the end-user /api/v1/domains ids,
     * because powerdmarc_domain_id is the read grain every per-domain read
     * (domain-health, current-score, dns-changes — signed with per-client keys)
     * consumes. Measured 2026-08-28: unverifiable from the MSSP token alone
     * (the end-user surface 403s it by design and no per-client key was stored
     * yet to cross-check). If the id spaces differ, mappings written from the
     * MSSP lane resolve names correctly but per-domain reads break — the
     * per-client key Test button (testKey) is the detector, since it performs a
     * real domain-health read against the stored mapping's id.
     *
     * Both lanes FAIL LOUD if they cannot fetch everything — a partial table
     * here would read as "those domains are gone".
     *
     * @return array<string, array{domain_id: int, name: string, is_dmarc_record_correct: ?bool, is_setup_completed: ?bool}>
     */
    private function fetchDomains(): array
    {
        $api = app(PowerDmarcClient::class);

        if (PowerDmarcConfig::msspBaseUrl() !== null) {
            // MSSP rows: {domain_name, domain_id, account: {account_name, id}}.
            // Field names differ from the end-user rows (name/id), and this
            // surface carries no health booleans — the blade renders its
            // dashes for null.
            $domains = [];
            foreach ($api->allMsspDomains() as $row) {
                $domainId = $row['domain_id'] ?? null;
                $name = $row['domain_name'] ?? null;
                if (! is_int($domainId) || ! is_string($name) || trim($name) === '') {
                    continue;
                }

                $domains[(string) $domainId] = [
                    'domain_id' => $domainId,
                    'name' => trim($name),
                    'is_dmarc_record_correct' => null,
                    'is_setup_completed' => null,
                ];
            }

            uasort($domains, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $domains;
        }

        $domains = [];
        foreach ($api->allDomains() as $row) {
            $domainId = $row['id'] ?? null;
            $name = $row['name'] ?? null;
            if (! is_int($domainId) || ! is_string($name) || trim($name) === '') {
                continue;
            }

            $isDmarcCorrect = $row['is_dmarc_record_correct'] ?? null;
            $isSetupCompleted = $row['is_setup_completed'] ?? null;

            $domains[(string) $domainId] = [
                'domain_id' => $domainId,
                'name' => trim($name),
                'is_dmarc_record_correct' => is_bool($isDmarcCorrect) ? $isDmarcCorrect : null,
                'is_setup_completed' => is_bool($isSetupCompleted) ? $isSetupCompleted : null,
            ];
        }

        uasort($domains, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $domains;
    }
}
