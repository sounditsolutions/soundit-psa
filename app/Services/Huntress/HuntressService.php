<?php

namespace App\Services\Huntress;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\NoteType;
use App\Enums\TicketPriority;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Ticket;
use App\Services\AlertClientRemovedException;
use App\Services\AlertService;
use App\Services\T2T\T2TFieldMapper;
use App\Services\TicketService;
use App\Support\HuntressConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HuntressService
{
    public function __construct(
        private readonly TicketService $ticketService,
        private readonly AlertService $alertService,
    ) {}

    /**
     * Create a ticket from CW-format data sent by Huntress incident webhooks.
     *
     * Huntress titles follow: "(CRITICAL|HIGH|LOW) - Incident on $agent ($org)"
     * Client resolution (see resolveClient): the org id in a body https://huntress.io/org/{id}/
     * URL that starts a token, through clients.huntress_organization_id, when the body carries
     * exactly one distinct such org id and exactly one operational client maps it; otherwise
     * the payload company.id, then a name match on the org name parsed from the title.
     * Dedup, scoped to the resolved client_id: the incident-report URL in the body when there
     * is one, otherwise the subject hash within a 15-minute window.
     *
     * AlertService::transaction() runs it again when the client was removed, or after a deadlock
     * or a lock wait timeout, and the client is then resolved again.
     *
     * @throws HuntressIncidentRefusedException when the client is removed at the last run, or
     *                                          when a run finds none and a client that an
     *                                          earlier run found is removed
     */
    public function createTicketFromCw(array $data): array
    {
        // The link window compares this anchor against UTC-normalized event times,
        // so it must be stamped in UTC regardless of the app display timezone.
        $cwReceivedAt = now('UTC')->toDateTimeString();

        // Serialize the dedup read, ticket creation, alert upsert and immutable capture
        // with promotion/polling. An upsert must never reassign an alert between the
        // poller's final authority check and resolution, or commit without its candidate.
        // This is local database work only; no vendor request is made under the mutex.
        $foundClientIds = [];
        try {
            return $this->alertService->transaction(function () use ($data, $cwReceivedAt, &$foundClientIds) {
                DB::table('huntress_link_mutex')->where('id', 1)->increment('version');

                return $this->createTicketFromCwLocked($data, $cwReceivedAt, $foundClientIds);
            });
        } catch (AlertClientRemovedException|HuntressIncidentRefusedException $e) {
            // Numbers only: no title, text or link.
            Log::error('[Huntress CW] Incident refused, no ticket was made: its client is not available any more', [
                'record_id' => $this->incidentRecordId($this->sanitizeString($data['initialDescription'] ?? '', 65535)),
                'client_id' => $e->clientId,
            ]);

            throw new HuntressIncidentRefusedException($e->clientId);
        }
    }

    /** @param  list<int>  $foundClientIds  the clients that the runs found, kept for the next run */
    private function createTicketFromCwLocked(array $data, string $cwReceivedAt, array &$foundClientIds): array
    {
        $rawSubject = $data['summary'] ?? 'Huntress Incident Report';
        $subject = $this->sanitizeString($rawSubject, 255);
        $description = $this->sanitizeString($data['initialDescription'] ?? '', 65535);

        // Parse severity from title for priority mapping
        $parsed = $this->parseIncidentTitle($rawSubject);
        $priority = HuntressFieldMapper::severityToTicketPriority($parsed['severity']);

        // Resolve client: body URL org id via huntress_organization_id (one distinct id, one
        // operational client), else payload company.id, else org-name match.
        $client = $this->resolveClient($data, $parsed['organization'], $description);

        if (! $client && $foundClientIds !== []) {
            foreach (array_reverse($foundClientIds) as $foundClientId) {
                if (AlertService::clientIsRemoved($foundClientId)) {
                    throw new HuntressIncidentRefusedException($foundClientId);
                }
            }

            // Every client that was found still exists: its number or name was changed, or it was
            // made inactive. The incident is dropped as unmapped. Numbers only: no title, text or link.
            Log::warning('[Huntress CW] Could not resolve client — incident will be dropped as unmapped', [
                'record_id' => $this->incidentRecordId($description),
                'client_id' => end($foundClientIds),
            ]);

            return $this->droppedAsUnmapped($subject);
        }

        // Silently drop incidents for unmapped organizations
        if (! $client) {
            Log::warning('[Huntress CW] Could not resolve client — incident will be dropped as unmapped', [
                'company_id' => $data['company']['id'] ?? null,
                'org_name' => $parsed['organization'],
            ]);
            Log::info('[Huntress CW] Dropping incident for unmapped organization', [
                'org_name' => $parsed['organization'],
                'subject' => $subject,
            ]);

            return $this->droppedAsUnmapped($subject);
        }

        // This waits for a merge of the client that is running, and holds the client to the end
        // of the transaction. It comes before the ticket is written, because writing a ticket
        // starts jobs. Lock order: huntress_link_mutex, client, ticket, alert.
        $foundClientIds[] = $client->id;
        if (AlertService::clientIsRemoved($client->id)) {
            throw new AlertClientRemovedException(AlertSource::Huntress, $client->id, null);
        }

        // Dedup: extract incident report ID from body URL, fall back to subject hash.
        // BOTH URL forms count: `infection_reports/{id}` is the legacy spelling and
        // `incident_reports/{id}` the current one. These are ingest dedup locators,
        // not polling authority. Matching only the legacy form left current-form incident
        // reports without a dedup key, without an alert source id, and without a type signal.
        // Host is matched the same way as the record-path guard below: huntress.io or a
        // subdomain of it, never a host that merely ends in that string (`phish-huntress.io`).
        // This capture drives the incident signal, the dedup key and the Alert source_alert_id,
        // so a lookalike host here would let a bulletin control classification and alert identity.
        $incidentReportUrl = $this->incidentReportUrl($description);

        // Retain the legacy escalation locator as metadata for display/diagnostics only.
        // Polling cannot trust it: HuntressLinkService separately captures an immutable
        // candidate and requires signed-event correlation before it can authorize a read.
        $escalationId = null;
        if (preg_match('#escalations/(\d+)#', $description, $m)) {
            $escalationId = (int) $m[1];
        }

        // Vendor marketing bulletins ride this same endpoint. Classification is AFFIRMATIVE in
        // both directions, and the incident default is what survives anything ambiguous.
        //
        // Incident signal: a word-bounded severity token or the "Incident on agent (org)" shape
        // in the title, or an org-scoped per-tenant RECORD link in the body — the incident-report
        // URL (legacy and current spelling alike), the escalation URL, or any other per-tenant
        // record path these parsers do not know yet (e.g. the per-identity ITDR paths going live
        // 2026-08-19), recognised by record-type path segments ending in a numeric id. The id may
        // be followed by a sub-resource (/identities/7788/logins is still a per-tenant record).
        //
        // "Org-scoped" ALONE is not that signal. A bulletin's call to action is routinely an
        // org-scoped link — the observed "new ITDR dashboard" announcement links the tenant
        // dashboard, and bulk mail carries per-org preferences/unsubscribe footers — so a
        // landing page or a preferences path stays marketing. What keeps bulk mail out is the
        // segment vocabulary: EVERY segment of the path — not just the first — must be outside
        // the bulk-mail vocabulary (singular and plural alike, and a one-character segment is a
        // link-wrapper hop, never a record type). That guard, not the id's position, is what
        // rejects a year or a click-tracker id (/webinar/2026/register, /c/12345/unsubscribe) —
        // requiring the digits to end the path would bury a nested real record. The link host
        // must also be huntress.io or a subdomain of it, not merely a host containing that
        // string.
        //
        // Vendor comms requires zero incident signals AND announcement language in the title.
        // Absence of signal alone is NOT vendor comms: the signals are derived from the observed
        // legacy EDR shapes, so an unrecognised real event — an ITDR "Unexpected Login Activity"
        // notice carrying none of them — keeps the fail-open incident/Alert default rather than
        // being buried at service_request/p4 with no monitoring visibility.
        $hasIncidentSignal = $incidentReportUrl !== null
            || $escalationId !== null
            || preg_match(
                '#https://(?:[\w-]+\.)*huntress\.io/org/\d+'
                .'(?:/(?!(?:unsubscribe|opt[_-]?out|subscribe|preferences|email[_-]?preferences'
                .'|emails?|mail|campaigns?|webinars?|blogs?|newsletters?|events?|news'
                .'|resources?|pricing|[a-z])(?![\w-]))[\w-]+)+'
                .'/\d+(?![\w-])#i',
                $description
            ) === 1
            || preg_match('/\b(CRITICAL|HIGH|LOW)\b/i', $rawSubject) === 1
            || preg_match('/Incident\s+on\s+.+\(/i', $rawSubject) === 1;

        $hasAnnouncementLanguage = preg_match(
            '/\b(?:tomorrow|coming\s+(?:soon|on\s|\w+\s+\d+)|now\s+available|early\s+access|introducing|announcing|announcement|webinar|sign\s+up|register\s+now|new\s+feature|release\s+notes|generally\s+available|goes?\s+live|now\s+live)\b/i',
            $rawSubject
        ) === 1;

        $isVendorComms = ! $hasIncidentSignal && $hasAnnouncementLanguage;

        $type = TicketType::Incident;
        if ($isVendorComms) {
            $type = TicketType::ServiceRequest;
            $priority = TicketPriority::P4;

            Log::info('[Huntress CW] Announcement language with no incident signals — classifying as vendor communication', [
                'subject' => $subject,
            ]);
        }

        $duplicate = null;
        if ($incidentReportUrl) {
            $duplicate = Ticket::where('source', TicketSource::Huntress->value)
                ->where('client_id', $client->id)
                ->where('description', 'like', '%'.$incidentReportUrl.'%')
                ->first();
        } else {
            // Fallback: same client + subject hash within 15-min window
            $subjectHash = md5($subject);
            $duplicate = Ticket::where('source', TicketSource::Huntress->value)
                ->where('client_id', $client->id)
                ->whereRaw('MD5(subject) = ?', [$subjectHash])
                ->where('created_at', '>=', now()->subMinutes(15))
                ->first();
        }

        if ($duplicate) {
            $duplicate->load(['client', 'contact']);
            Log::info('[Huntress CW] Duplicate incident detected, returning existing', [
                'ticket_id' => $duplicate->id,
            ]);

            return HuntressFieldMapper::ticketToCwFormat($duplicate);
        }

        // source_alert_id for the unified Alert — use incident report URL if extracted, else synthesize
        $alertSourceId = $incidentReportUrl ?? md5($subject.($client?->id ?? ''));
        $parsedSeverity = $parsed['severity'];

        // Link asset by hostname match if available
        $assetId = null;
        if ($parsed['agent'] && $client) {
            $asset = Asset::where('client_id', $client->id)
                ->where('hostname', $parsed['agent'])
                ->active()
                ->first();

            if ($asset) {
                $assetId = $asset->id;
            } else {
                Log::info('[Huntress CW] No asset match for hostname', [
                    'hostname' => $parsed['agent'],
                    'client_id' => $client->id,
                ]);
            }
        }

        $systemUserId = HuntressConfig::systemUserId();

        if (! $systemUserId) {
            throw new \RuntimeException('Huntress system user not configured and no users exist in the system');
        }

        $ticketData = [
            'subject' => $subject,
            'description' => $description,
            'client_id' => $client?->id,
            'priority' => $priority->value,
            'type' => $type->value,
            'source' => TicketSource::Huntress->value,
        ];

        $ticket = DB::transaction(function () use ($ticketData, $assetId, $systemUserId, $isVendorComms) {
            $ticket = $this->ticketService->createTicket($ticketData, $systemUserId);

            // Attach asset if found
            if ($assetId) {
                $ticket->assets()->attach($assetId, ['is_primary' => true]);
            }

            // Audit note
            $this->ticketService->addNote(
                $ticket,
                $isVendorComms
                    ? 'Submitted via Huntress integration; classified as vendor communication (vendor announcement language, no incident signals in payload).'
                    : 'Submitted via Huntress incident report.',
                NoteType::StatusChange,
                true,
                $systemUserId,
            );

            return $ticket;
        });

        $ticket->load(['client', 'contact']);

        // Vendor comms are not monitoring events — no Alert row, the ticket is the whole record.
        if ($isVendorComms) {
            Log::info('[Huntress CW] Created vendor-communication ticket', [
                'ticket_id' => $ticket->id,
                'client_id' => $client?->id,
                'priority' => $priority->value,
                'source' => 'huntress',
            ]);

            return HuntressFieldMapper::ticketToCwFormat($ticket);
        }

        // An alert, in any status, is linked or changed only when its client is the ticket's
        // client. None on both sides counts as the same: as integers none is 0, which no client
        // has. Otherwise the ticket is kept on its own, with no alert and no link record.
        $keyedAlert = Alert::where('source', AlertSource::Huntress)
            ->where('source_alert_id', $alertSourceId)
            ->first();

        if ($keyedAlert && (int) $keyedAlert->client_id !== (int) $ticket->client_id) {
            // Numbers only: no title, text or link.
            Log::warning('[Huntress CW] Alert client is not the ticket client; alert left unchanged', [
                'alert_id' => $keyedAlert->id,
                'alert_client_id' => $keyedAlert->client_id,
                'ticket_id' => $ticket->id,
                'ticket_client_id' => $ticket->client_id,
            ]);

            Log::info('[Huntress CW] Created ticket without an alert', [
                'ticket_id' => $ticket->id,
                'client_id' => $ticket->client_id,
                'priority' => $priority->value,
                'source' => 'huntress',
            ]);

            return HuntressFieldMapper::ticketToCwFormat($ticket);
        }

        // Create unified Alert in Ticketed status — CW compat requires ticket, alert provides monitoring visibility
        $assetForAlert = $assetId ? Asset::find($assetId) : null;
        $hostname = $assetForAlert?->hostname ?? $parsed['agent'] ?? 'Unknown';
        $unifiedSeverity = AlertSeverity::fromVendor(AlertSource::Huntress, $parsedSeverity);

        $alert = $this->alertService->upsert(
            AlertSource::Huntress,
            $alertSourceId,
            [
                'asset_id' => $assetId,
                'client_id' => $client?->id,
                'severity' => $unifiedSeverity,
                'title' => mb_substr($subject, 0, 255),
                'message' => mb_substr($description, 0, 65535),
                'hostname' => $hostname,
                'fired_at' => now(),
                'metadata' => [
                    'incident_report_url' => $incidentReportUrl,
                    'escalation_id' => $escalationId,
                    'organization' => $parsed['organization'],
                    'agent' => $parsed['agent'],
                    'vendor_severity' => $parsedSeverity,
                ],
            ],
        );

        // Mark alert as Ticketed immediately since CW compat always creates a ticket
        $alert->update([
            'status' => AlertStatus::Ticketed,
            'ticket_id' => $ticket->id,
        ]);

        app(HuntressLinkService::class)->capture($alert, $ticket, $data['initialDescription'] ?? '', $cwReceivedAt);

        Log::info('[Huntress CW] Created ticket and alert', [
            'ticket_id' => $ticket->id,
            'alert_id' => $alert->id,
            'client_id' => $client?->id,
            'priority' => $priority->value,
            'source' => 'huntress',
        ]);

        return HuntressFieldMapper::ticketToCwFormat($ticket);
    }

    /**
     * Update a ticket from CW-format PATCH data sent by Huntress.
     *
     * Post-remediation maps to Resolved (not Closed) — require human verification.
     * Only allows modification of Huntress-sourced tickets.
     */
    public function updateTicketFromCw(Ticket $ticket, array $data): array
    {
        if ($ticket->source !== TicketSource::Huntress) {
            throw new \InvalidArgumentException('Cannot modify non-Huntress ticket');
        }

        $systemUserId = HuntressConfig::systemUserId();

        if (! $systemUserId) {
            throw new \RuntimeException('Huntress system user not configured and no users exist in the system');
        }

        // Handle JSON Patch format: [{op, path, value}, ...]
        if (isset($data[0]['op'])) {
            foreach ($data as $op) {
                $this->applyPatchOperation($ticket, $op, $systemUserId);
            }
        } else {
            // Flat update format
            if (isset($data['status']['id'])) {
                $cwStatus = T2TFieldMapper::cwStatusToTicketStatus((int) $data['status']['id']);
                // Map Closed → Resolved for human verification
                $newStatus = ($cwStatus === TicketStatus::Closed) ? TicketStatus::Resolved : $cwStatus;

                if ($ticket->status !== $newStatus) {
                    $this->ticketService->changeStatus(
                        $ticket, $newStatus, $systemUserId, 'Updated via Huntress incident webhook'
                    );
                    $ticket->refresh();
                }
            }

            if (isset($data['priority']['id'])) {
                $newPriority = T2TFieldMapper::cwPriorityToTicketPriority((int) $data['priority']['id']);
                $this->ticketService->updateTicket($ticket, [
                    'priority' => $newPriority->value,
                    'priority_order' => $newPriority->sortOrder(),
                ]);
                $ticket->refresh();
            }
        }

        $ticket->load(['client', 'contact']);

        // If the ticket was moved to Resolved, also resolve the linked alert
        if ($ticket->status === TicketStatus::Resolved) {
            $linkedAlert = Alert::where('source', AlertSource::Huntress)
                ->where('ticket_id', $ticket->id)
                ->whereIn('status', [AlertStatus::Active, AlertStatus::Acknowledged, AlertStatus::Ticketed])
                ->first();

            if ($linkedAlert) {
                $this->alertService->resolve(
                    $linkedAlert,
                    'Resolved via Huntress post-remediation webhook.',
                );
            }
        }

        return HuntressFieldMapper::ticketToCwFormat($ticket);
    }

    /**
     * Parse Huntress incident title to extract severity, agent hostname, and org name.
     *
     * Old format: "[Huntress Detection] CRITICAL - ISOLATED - Incident on $agent ($org)"
     * New format: "Huntress {Product} {Severity} {Category} | Incident on $agent ($org)"
     *   e.g.: "Huntress EDR Critical Incident Report | Incident on DESKTOP-ARL0EQ1 (Infinite Improbability)"
     * Falls back gracefully if parse fails.
     */
    private function parseIncidentTitle(string $title): array
    {
        $default = [
            'severity' => 'HIGH', // Default to P2 if parse fails
            'agent' => null,
            'organization' => null,
        ];

        // Match severity + "Incident on agent (org)" — works for both old and new formats
        if (preg_match('/(CRITICAL|HIGH|LOW).*?Incident\s+on\s+(.+?)\s*\((.+?)\)\s*$/i', $title, $matches)) {
            return [
                'severity' => strtoupper($matches[1]),
                'agent' => $this->sanitizeString($matches[2], 255),
                'organization' => $this->sanitizeString($matches[3], 255),
            ];
        }

        // Fallback: just severity anywhere in title (handles escalations and other categories)
        if (preg_match('/(CRITICAL|HIGH|LOW)/i', $title, $matches)) {
            $default['severity'] = strtoupper($matches[1]);
        }

        Log::warning('[Huntress CW] Could not fully parse incident title, using defaults', [
            'title' => mb_substr($title, 0, 200),
        ]);

        return $default;
    }

    /**
     * Resolve client from Huntress CW payload.
     *
     * Priority:
     *  1. The org id in the body's https://(sub.)huntress.io/org/{id}/ URLs, mapped through
     *     clients.huntress_organization_id. A URL counts only where it starts a token (see
     *     orgIdFromBody). Used only when the body yields exactly ONE distinct org id (two or
     *     more: warning, no pick) and exactly ONE operational client carries it. The count is
     *     over operational clients only, never first(): two operational clients on one org id
     *     fall through to (2), while one operational client plus any number of non-operational
     *     ones resolves to the operational one. That duplicate mapping is not logged; the
     *     disagreement warning below still fires when company.id names a different id. The
     *     schema keeps the column unique today; the count is the guard regardless.
     *  2. The payload company.id (our internal client id), if that client is operational.
     *     Huntress's CW integration can send the MSP's own client here, which is why it
     *     no longer comes first.
     *  3. A name match on the org name parsed from the title: clients.name equality under the
     *     database collation (case-insensitive on MariaDB's default collation).
     *  4. null (the caller drops the incident as unmapped, or refuses it when a client that
     *     an earlier run found is removed).
     * When (1) resolves and the payload company.id is numeric (is_numeric, so "abc" or "5x"
     * never count) and its integer value is positive and differs from the resolved client's id,
     * a warning is logged with ids only. Whether that company.id is an existing client is not
     * checked. Local database reads only; no vendor request.
     */
    private function resolveClient(array $data, ?string $orgName, string $description): ?Client
    {
        $companyId = $data['company']['id'] ?? null;

        // 1. Org id from a body URL (one distinct id, one operational client).
        $urlOrgId = $this->orgIdFromBody($description, $companyId);
        if ($urlOrgId !== null) {
            $mapped = Client::where('huntress_organization_id', $urlOrgId)
                ->operational()
                ->limit(2)
                ->get();
            if ($mapped->count() === 1) {
                $client = $mapped->first();
                if (is_numeric($companyId) && (int) $companyId > 0 && (int) $companyId !== (int) $client->id) {
                    Log::warning('[Huntress CW] Payload company.id differs from the client resolved by the body URL org; using the URL org', [
                        'url_org_id' => (int) $urlOrgId,
                        'resolved_client_id' => (int) $client->id,
                        'company_id' => (int) $companyId,
                    ]);
                }

                return $client;
            }
        }

        // 2. CW company ID (our internal client ID)
        if ($companyId && $companyId > 0) {
            $client = Client::where('id', $companyId)->operational()->first();
            if ($client) {
                return $client;
            }
        }

        // 3. Name match on the title's org name against operational clients (any client, not
        // only huntress_organization_id-mapped ones; equality under the database collation).
        if ($orgName) {
            $client = Client::where('name', $orgName)->operational()->first();
            if ($client) {
                Log::info('[Huntress CW] Client resolved by org name match', [
                    'org_name' => $orgName,
                    'client_id' => $client->id,
                ]);

                return $client;
            }
        }

        return null;
    }

    private function droppedAsUnmapped(string $subject): array
    {
        return [
            'id' => 0,
            'summary' => $subject,
            '_info' => ['notes' => 'Dropped — organization not mapped to a client'],
        ];
    }

    private function incidentReportUrl(string $description): ?string
    {
        return preg_match('#https://(?:[\w-]+\.)*huntress\.io/org/\d+/(?:infection|incident)_reports/\d+#', $description, $m) === 1
            ? $m[0]
            : null;
    }

    /** The record number at the end of the incident report URL; null without one, or when it has more than 18 digits. */
    private function incidentRecordId(string $description): ?int
    {
        return preg_match('#/(\d{1,18})$#', $this->incidentReportUrl($description) ?? '', $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * The single distinct Huntress org id named by huntress.io/org/{id}/ URLs in the body, or
     * null when there is none or more than one (the latter logs a warning with ids only; its
     * company_id is null when company.id is not numeric).
     *
     * The match is case-insensitive (/i). A URL counts when it is https, its host is huntress.io
     * or a subdomain of it (lookalike hosts such as phish-huntress.io or huntress.io.evil.example
     * never count), the org id is 1 to 18 digits followed by "/" (any path may follow), AND it
     * starts a token: at the start of the body or right after ASCII whitespace, a quote, "<",
     * ">", "(" or "[".
     *
     * The left boundary rejects a URL glued to any other preceding character: xhttps://...,
     * a redirect parameter such as ?u=https://..., or a URL right after ":", "/", "#", "&", ","
     * or ";". It does not detect embedding as such: a URL inside another URL still counts when
     * the character before it is one of the boundary characters above. For example
     * https://evil.example/r?(https://huntress.io/org/5/x yields 5, and so does the same string
     * with "[" or a quote in place of "(".
     *
     * Compared with the two huntress.io regexes in createTicketFromCwLocked (the incident-report
     * URL capture and the incident-signal record-path match), which share this host pattern:
     * neither has a left boundary; both take the org id as \d+ with no length bound; the
     * incident-report capture is case-sensitive while the incident-signal match is /i like this
     * one; and both require a record path after /org/{id} ((infection|incident)_reports/{id},
     * or record-type segments ending in a numeric id), where this one accepts any path.
     */
    private function orgIdFromBody(string $description, mixed $companyId): ?int
    {
        if (preg_match_all('#(?<![^\s"\'<>(\[])https://(?:[\w-]+\.)*huntress\.io/org/(\d{1,18})/#i', $description, $m) < 1) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', $m[1])));
        if (count($ids) !== 1) {
            Log::warning('[Huntress CW] Body names more than one Huntress org; not resolving by URL org', [
                'url_org_ids' => $ids,
                'company_id' => is_numeric($companyId) ? (int) $companyId : null,
            ]);

            return null;
        }

        return $ids[0];
    }

    private function applyPatchOperation(Ticket $ticket, array $op, int $systemUserId): void
    {
        $path = $op['path'] ?? '';
        $value = $op['value'] ?? null;

        // Extract status ID from either CW format:
        // Standard: path="status/id", value=5
        // Huntress: path="status", value={"id":"5","name":"Resolved"}
        $statusId = null;
        if ($op['op'] === 'replace' && $path === 'status/id' && $value) {
            $statusId = (int) $value;
        } elseif ($op['op'] === 'replace' && $path === 'status' && is_array($value) && isset($value['id'])) {
            $statusId = (int) $value['id'];
        }

        if ($statusId) {
            $cwStatus = T2TFieldMapper::cwStatusToTicketStatus($statusId);
            // Map Closed → Resolved for human verification
            $newStatus = ($cwStatus === TicketStatus::Closed) ? TicketStatus::Resolved : $cwStatus;

            if ($ticket->status !== $newStatus) {
                $this->ticketService->changeStatus(
                    $ticket, $newStatus, $systemUserId, 'Updated via Huntress incident webhook'
                );
                $ticket->refresh();
            }
        }

        // Extract priority ID from either format
        $priorityId = null;
        if ($op['op'] === 'replace' && $path === 'priority/id' && $value) {
            $priorityId = (int) $value;
        } elseif ($op['op'] === 'replace' && $path === 'priority' && is_array($value) && isset($value['id'])) {
            $priorityId = (int) $value['id'];
        }

        if ($priorityId) {
            $newPriority = T2TFieldMapper::cwPriorityToTicketPriority($priorityId);
            $this->ticketService->updateTicket($ticket, [
                'priority' => $newPriority->value,
                'priority_order' => $newPriority->sortOrder(),
            ]);
            $ticket->refresh();
        }
    }

    /**
     * Sanitize a string: trim, strip control characters, enforce length limit.
     */
    private function sanitizeString(string $value, int $maxLength): string
    {
        // Strip control characters (except newlines and tabs)
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return mb_substr(trim($clean), 0, $maxLength);
    }
}
