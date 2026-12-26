<?php

namespace App\Services\Triage;

use App\Models\Asset;
use App\Models\Person;
use App\Models\Ticket;
use App\Services\Ai\AiClient;
use App\Support\AiConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Resolves the correct client/contact for tickets that arrive unlinked.
 * Ported from HaloClaude triage/user_matcher.py, using local DB instead of Halo API.
 */
class ContactResolver
{
    /**
     * Attempt to resolve and link the correct client/contact for a ticket.
     *
     * When a match is accepted, or when the step ends because the stored ticket
     * was changed, the attributes of $ticket are replaced by the stored ones and
     * its loaded relations are dropped. Unsaved changes on $ticket are then lost.
     * When the stored ticket was deleted, $ticket stays as it was.
     */
    public static function resolve(Ticket $ticket, ?AiClient $ai = null): ?ContactResolution
    {
        // Skip if ticket already has both client and contact
        if ($ticket->client_id && $ticket->contact_id) {
            Log::debug('[Triage] Contact resolution skipped — already linked', ['ticket_id' => $ticket->id]);

            return null;
        }

        $text = self::collectTicketText($ticket);
        if (! trim($text)) {
            Log::debug('[Triage] No searchable text for contact resolution', ['ticket_id' => $ticket->id]);

            return null;
        }

        $start = self::link($ticket);

        foreach (self::candidates($ticket, $text, $ai) as $candidate) {
            $applied = $candidate ? self::applyResolution($ticket, $candidate, $start) : self::storedIfUnchanged($ticket, $start);

            if ($applied instanceof ContactResolution) {
                return $applied;
            }
            if ($applied === null) {
                // The stored ticket was changed or deleted: that stands, nothing more is tried.
                if ($stored = Ticket::find($ticket->getKey())) {
                    self::takeOver($ticket, $stored);
                }
                break;
            }
        }

        Log::info('[Triage] Contact resolution: nothing applied', ['ticket_id' => $ticket->id]);

        return null;
    }

    /**
     * The matches of each strategy in turn, each looked up when the one before it
     * was refused. A null comes before the AI call, so that the caller can see
     * whether the ticket is still the same.
     *
     * @return \Generator<int, ?ContactResolution>
     */
    private static function candidates(Ticket $ticket, string $text, ?AiClient $ai): \Generator
    {
        // Narrow text for hostname extraction (subject + description only, no notes)
        $summaryText = ($ticket->subject ?? '')."\n".strip_tags($ticket->description ?? '');

        // === Strategy 1: Email address matching ===
        $emails = HostnameExtractor::extractEmails($text);
        if ($emails) {
            Log::debug('[Triage] Extracted emails for resolution', [
                'ticket_id' => $ticket->id,
                'emails' => array_slice($emails, 0, 5),
            ]);

            foreach ($emails as $email) {
                $resolution = self::tryEmailMatch($ticket, $email);
                if ($resolution) {
                    yield $resolution;
                }
            }
        }

        // === Strategy 2: Regex hostname matching ===
        $hostnames = HostnameExtractor::extractHostnames($summaryText);
        if ($hostnames) {
            Log::debug('[Triage] Extracted hostnames for resolution', [
                'ticket_id' => $ticket->id,
                'hostnames' => array_slice($hostnames, 0, 5),
            ]);

            foreach ($hostnames as $hostname) {
                $resolution = self::tryHostnameMatch($ticket, $hostname);
                if ($resolution) {
                    yield $resolution;
                }
            }
        }

        // === Strategy 3: All-caps tokens (on unless its setting is off) ===
        if (\App\Support\TriageConfig::stageEnabled('contact_allcaps')) {
            $alreadyTried = array_flip($hostnames);
            $capsTokens = HostnameExtractor::extractAllCapsTokens($summaryText, $hostnames);
            if ($capsTokens) {
                Log::debug('[Triage] Trying all-caps tokens', [
                    'ticket_id' => $ticket->id,
                    'tokens' => array_slice($capsTokens, 0, 5),
                ]);

                foreach ($capsTokens as $token) {
                    $resolution = self::tryHostnameMatch($ticket, $token);
                    if ($resolution) {
                        yield new ContactResolution(
                            person: $resolution->person,
                            client: $resolution->client,
                            asset: $resolution->asset,
                            method: 'allcaps_token',
                        );
                    }
                }
            }
        }

        // === Strategy 4: AI hostname extraction (last resort) ===
        if ($ai && AiConfig::isConfigured()) {
            yield null;
            $aiHostname = self::aiExtractHostname($ai, $summaryText, $ticket);
            if ($aiHostname && ! in_array($aiHostname, $hostnames)) {
                Log::debug('[Triage] AI extracted hostname', [
                    'ticket_id' => $ticket->id,
                    'hostname' => $aiHostname,
                ]);

                $resolution = self::tryHostnameMatch($ticket, $aiHostname);
                if ($resolution) {
                    yield new ContactResolution(
                        person: $resolution->person,
                        client: $resolution->client,
                        asset: $resolution->asset,
                        method: 'ai_extraction',
                    );
                }
            }
        }
    }

    // ── Strategy Implementations ──

    /**
     * Strategy 1: Search People by email address.
     */
    private static function tryEmailMatch(Ticket $ticket, string $email): ?ContactResolution
    {
        // The ticket's own client first: an address can be on file at two clients.
        $person = ($ticket->client_id
            ? Person::whereEmailMatch($email)->active()->where('client_id', $ticket->client_id)->first()
            : null)
            ?? Person::whereEmailMatch($email)->active()->first();

        if (! $person) {
            return null;
        }

        Log::debug('[Triage] Email match', [
            'ticket_id' => $ticket->id,
            'email' => $email,
            'person_id' => $person->id,
            'client_id' => $person->client_id,
        ]);

        return new ContactResolution(
            person: $person,
            client: $person->client,
            method: 'email',
        );
    }

    /**
     * Strategy 2: Search Assets by hostname, then resolve person under that client.
     */
    private static function tryHostnameMatch(Ticket $ticket, string $hostname): ?ContactResolution
    {
        // The ticket's own client first: two clients can have a device of one name.
        $asset = ($ticket->client_id ? self::findAsset($hostname, (int) $ticket->client_id) : null)
            ?? self::findAsset($hostname);

        if (! $asset || ! $asset->client_id) {
            return null;
        }

        Log::debug('[Triage] Hostname match', [
            'ticket_id' => $ticket->id,
            'hostname' => $hostname,
            'asset_id' => $asset->id,
            'client_id' => $asset->client_id,
        ]);

        // Resolve the contact under this client
        $person = self::resolvePersonForClient($asset->client_id, $ticket, $asset);

        return new ContactResolution(
            person: $person,
            client: $asset->client,
            asset: $asset,
            method: 'hostname',
        );
    }

    /**
     * Find a device by hostname, then by name (case-insensitive), at one client or at all.
     */
    private static function findAsset(string $hostname, ?int $clientId = null): ?Asset
    {
        foreach (['hostname', 'name'] as $column) {
            $asset = Asset::whereRaw("UPPER({$column}) = ?", [strtoupper($hostname)])
                ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
                ->first();

            if ($asset) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * Try to find the correct person under a client.
     */
    private static function resolvePersonForClient(int $clientId, Ticket $ticket, ?Asset $asset = null): ?Person
    {
        $people = Person::where('client_id', $clientId)
            ->active()
            ->get();

        if ($people->isEmpty()) {
            return null;
        }

        // Single active person — use them
        if ($people->count() === 1) {
            return $people->first();
        }

        // Try name matching against ticket text
        $ticketText = strtolower(($ticket->subject ?? '').' '.($ticket->description ?? ''));
        foreach ($people as $person) {
            $name = strtolower($person->full_name);
            if ($name && strlen($name) > 2 && str_contains($ticketText, $name)) {
                return $person;
            }
        }

        // Try matching from asset's last_user field
        if ($asset && $asset->last_user) {
            foreach ($people as $person) {
                if (self::nameMatchesUser($asset->last_user, $person->full_name, $person->email)) {
                    Log::debug('[Triage] Person resolved via asset last_user', [
                        'last_user' => $asset->last_user,
                        'person' => $person->full_name,
                    ]);

                    return $person;
                }
            }
        }

        return null;
    }

    // ── AI Hostname Extraction ──

    private static function aiExtractHostname(AiClient $ai, string $text, Ticket $ticket): ?string
    {
        $truncated = mb_substr(strip_tags($text), 0, 4000);

        try {
            $response = $ai->complete(
                'You are a hostname extraction assistant.',
                'Extract the computer hostname or device name from this IT support ticket text. '
                ."Look for the machine name that the ticket is about (e.g. DESKTOP-ABC123, MAPLE, BLUEBIRD, ACCOUNTING, PC42, etc.).\n\n"
                ."Respond with ONLY the hostname in uppercase, or NONE if no hostname is found.\n\n"
                ."TICKET TEXT:\n{$truncated}",
                100,
            );

            $hostname = strtoupper(trim($response->text));
            if ($hostname && $hostname !== 'NONE' && strlen($hostname) <= 30) {
                return $hostname;
            }
        } catch (\Throwable $e) {
            Log::warning('[Triage] AI hostname extraction failed', ['ticket_id' => $ticket->id, 'error' => $e::class]);
        }

        return null;
    }

    // ── Helpers ──

    /**
     * Apply a contact resolution to a ticket (update client_id and/or contact_id).
     *
     * Every strategy ends here. The stored ticket is read under a lock, then the
     * person, the device and a contact the ticket already has are read again and the
     * check uses those rows. These reads take no lock, so a change to them between
     * this read and the commit is not seen. After a deadlock or a lock wait timeout
     * these rows are read again and the write is tried once more, unless a caller
     * has a transaction open: then the error goes to that caller.
     *
     * @param  array{int, int}  $start  the client and contact on the caller's ticket when the step began
     * @return ContactResolution|false|null what was applied; false when the match is
     *                                      refused; null when the stored ticket is deleted or differs from $start
     */
    private static function applyResolution(Ticket $ticket, ContactResolution $match, array $start): ContactResolution|false|null
    {
        $stored = null;
        $applied = DB::transaction(function () use ($ticket, $match, $start, &$stored) {
            $stored = self::storedIfUnchanged($ticket, $start, lock: true);

            return $stored ? self::applyToStoredTicket($stored, $match) : null;
        }, 2);

        if ($applied) {
            self::takeOver($ticket, $stored);
        }

        return $applied;
    }

    /**
     * The person and the device must be there, the person active, and both at one
     * existing client. That client must be the ticket's client or, on a ticket with
     * a contact and no client, the client of that contact, who must be active.
     */
    private static function applyToStoredTicket(Ticket $stored, ContactResolution $match): ContactResolution|false
    {
        $person = $match->person ? Person::active()->find($match->person->id) : null;
        $asset = $match->asset ? Asset::find($match->asset->id) : null;
        $client = ($person ?? $asset)?->client;

        $expected = match (true) {
            (bool) $stored->client_id => (int) $stored->client_id,
            (bool) $stored->contact_id => (int) Person::active()->find($stored->contact_id)?->client_id,
            default => null,
        };

        if (! $client
            || ($match->person && ! $person)
            || ($match->asset && (int) $asset?->client_id !== $client->id)
            || ($expected !== null && $expected !== $client->id)) {
            Log::info('[Triage] Contact match refused', [
                'ticket_id' => $stored->id,
                'client_id' => $stored->client_id,
                'match_client_id' => $client?->id,
            ]);

            return false;
        }

        $updates = [];

        if (! $stored->client_id) {
            $updates['client_id'] = $client->id;
        }

        if ($person && ! $stored->contact_id) {
            $updates['contact_id'] = $person->id;
        }

        if ($updates) {
            $stored->update($updates);
            Log::info('[Triage] Contact resolution applied', [
                'ticket_id' => $stored->id,
                'method' => $match->method,
                'updates' => $updates,
            ]);
        }

        return new ContactResolution(person: $person, client: $client, asset: $asset, method: $match->method);
    }

    /**
     * The stored ticket, or null when it is deleted or its client or contact is not
     * the one the step began with.
     *
     * @param  array{int, int}  $start
     */
    private static function storedIfUnchanged(Ticket $ticket, array $start, bool $lock = false): ?Ticket
    {
        $stored = Ticket::whereKey($ticket->getKey())->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $stored && self::link($stored) === $start ? $stored : null;
    }

    /** @return array{int, int} the ids of the ticket's client and contact, 0 for none */
    private static function link(Ticket $ticket): array
    {
        return [(int) $ticket->client_id, (int) $ticket->contact_id];
    }

    private static function takeOver(Ticket $ticket, Ticket $stored): void
    {
        $ticket->setRawAttributes($stored->getAttributes(), true)->unsetRelations();
    }

    /**
     * Collect searchable text from a ticket (subject, description, notes).
     */
    private static function collectTicketText(Ticket $ticket): string
    {
        $parts = [];

        if ($ticket->subject) {
            $parts[] = $ticket->subject;
        }
        if ($ticket->description) {
            $parts[] = strip_tags($ticket->description);
        }
        if ($ticket->reported_by) {
            $parts[] = $ticket->reported_by;
        }

        // Include first few note bodies for email extraction
        $notes = $ticket->notes()->automationVisible()->limit(5)->get();
        foreach ($notes as $note) {
            if ($note->body) {
                $parts[] = strip_tags($note->body);
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Check if a device username plausibly matches a person's name.
     * Handles: DOMAIN\first.last, first.last, FirstName LastName, flastname.
     * Ported from HaloClaude asset_matcher.py _name_matches_user().
     */
    public static function nameMatchesUser(string $deviceUser, string $userName, ?string $userEmail = null): bool
    {
        if (! $deviceUser || ! $userName) {
            return false;
        }

        $deviceLower = strtolower(trim($deviceUser));
        // Strip domain prefix (DOMAIN\user)
        if (str_contains($deviceLower, '\\')) {
            $deviceLower = explode('\\', $deviceLower, 2)[1];
        }

        $userLower = strtolower(trim($userName));
        $parts = explode(' ', $userLower);

        if (count($parts) < 2) {
            return str_contains($deviceLower, $parts[0]);
        }

        $first = $parts[0];
        $last = end($parts);

        // Exact patterns
        $patterns = [
            "{$first}.{$last}", "{$first} {$last}", "{$first}{$last}",
            "{$last}.{$first}", "{$last} {$first}", "{$last}{$first}",
        ];

        if (in_array($deviceLower, $patterns, true)) {
            return true;
        }

        // flast pattern (first initial + last name)
        if ($deviceLower === $first[0].$last) {
            return true;
        }

        // Email prefix match
        if ($userEmail) {
            $emailPrefix = strtolower(explode('@', $userEmail, 2)[0]);
            if ($deviceLower === $emailPrefix) {
                return true;
            }
        }

        // Both first AND last in string
        if (str_contains($deviceLower, $first) && str_contains($deviceLower, $last)) {
            return true;
        }

        return false;
    }
}
