<?php

namespace App\Services;

use App\Enums\AlertSource;
use App\Helpers\MarkdownRenderer;
use App\Models\Client;
use App\Models\User;
use App\Services\Comet\CometJobCodes;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

class ClientService
{
    public function createClient(array $data): Client
    {
        $this->normalizePhone($data);

        return Client::create($data);
    }

    public function updateClient(Client $client, array $data): Client
    {
        $this->normalizePhone($data);

        // Delegate site notes and credentials to their dedicated methods
        if (array_key_exists('site_notes', $data)) {
            $this->updateSiteNotes($client, $data['site_notes']);
            unset($data['site_notes'], $data['site_notes_html'], $data['site_notes_updated_at'], $data['site_notes_updated_by']);
        }

        if (array_key_exists('credentials', $data)) {
            $this->updateCredentials($client, $data['credentials']);
            unset($data['credentials'], $data['credentials_updated_at'], $data['credentials_updated_by']);
        }

        $client->update($data);

        return $client->fresh();
    }

    public function updateSiteNotes(Client $client, ?string $siteNotes, ?string $expectedUpdatedAt = null, ?int $updatedByUserId = null): Client
    {
        $trimmed = $siteNotes ? trim($siteNotes) : null;
        $trimmed = $trimmed ?: null;

        // Concurrent edit detection
        if ($expectedUpdatedAt && $client->site_notes_updated_at) {
            $expected = \Carbon\Carbon::parse($expectedUpdatedAt);
            if (! $expected->equalTo($client->site_notes_updated_at)) {
                $editor = $client->siteNotesUpdatedBy?->name ?? 'someone';
                throw new \RuntimeException(
                    "Site notes were updated by {$editor} at {$client->site_notes_updated_at->diffForHumans()} while you were editing. Please reload and try again."
                );
            }
        }

        // Skip if unchanged
        if ($trimmed === $client->site_notes) {
            return $client;
        }

        $client->update([
            'site_notes' => $trimmed,
            'site_notes_html' => $trimmed ? MarkdownRenderer::render($trimmed) : null,
            'site_notes_updated_at' => now(),
            'site_notes_updated_by' => $updatedByUserId ?? auth()->id(),
        ]);

        return $client;
    }

    public function updateCredentials(Client $client, ?string $credentials, ?string $expectedUpdatedAt = null): Client
    {
        $trimmed = $credentials ? trim($credentials) : null;
        $trimmed = $trimmed ?: null;

        // Concurrent edit detection
        if ($expectedUpdatedAt && $client->credentials_updated_at) {
            $expected = \Carbon\Carbon::parse($expectedUpdatedAt);
            if (! $expected->equalTo($client->credentials_updated_at)) {
                $editor = $client->credentialsUpdatedBy?->name ?? 'someone';
                throw new \RuntimeException(
                    "Credentials were updated by {$editor} at {$client->credentials_updated_at->diffForHumans()} while you were editing. Please reload and try again."
                );
            }
        }

        // Skip if unchanged
        if ($trimmed === $client->credentials) {
            return $client;
        }

        $client->update([
            'credentials' => $trimmed,
            'credentials_updated_at' => now(),
            'credentials_updated_by' => auth()->id(),
        ]);

        return $client;
    }

    public function deleteClient(Client $client): void
    {
        // Block deletion if client has open tickets
        $openTickets = $client->tickets()->whereIn('status', ['new', 'in_progress', 'pending_client', 'pending_third_party'])->count();
        if ($openTickets > 0) {
            throw new \RuntimeException("Cannot delete client with {$openTickets} open ticket(s). Resolve or close them first.");
        }

        // Block deletion if client has active contracts
        $activeContracts = $client->contracts()->where('status', 'active')->count();
        if ($activeContracts > 0) {
            throw new \RuntimeException("Cannot delete client with {$activeContracts} active contract(s). Cancel or expire them first.");
        }

        // Block deletion if client has unpaid invoices (issued but not paid or voided)
        $unpaidInvoices = $client->invoices()->unpaid()->count();
        if ($unpaidInvoices > 0) {
            throw new \RuntimeException("Cannot delete client with {$unpaidInvoices} unpaid invoice(s). Mark them as paid or void first.");
        }

        $client->delete();
    }

    /**
     * Merge a duplicate client into a surviving client.
     *
     * Repoints every client-owned domain record — tickets, assets, people,
     * phone calls, emails, contracts, invoices, licenses, alerts, tags — onto the survivor,
     * re-parents the duplicate's reseller children, fills only the survivor's
     * BLANK profile fields from the duplicate, writes an audit note on both,
     * then soft-deletes the duplicate. Mirrors PersonService::mergePeople():
     * query-builder repoints (no model events), pessimistic locking, all inside
     * one transaction. Not every write here is a query-builder repoint: the tag
     * carry-over, for one, goes through TagService::moveAll, which writes
     * TagAssignmentLog through the model, so its model events fire. Raw
     * `DB::table` updates deliberately move soft-deleted rows too, so nothing is
     * left pointing at the tombstoned client. The merge also registers the
     * after-commit held-debit release: a DB::afterCommit callback that calls
     * PrepayService::releaseHeldDebits for the survivor.
     *
     * Alerts move in every status, so a ticketed alert stays with its ticket's
     * client. See moveAlerts() for the Comet keys that hold a client number. The
     * former ninja_alerts table no longer exists: the create_alerts_table
     * migration moved its rows into alerts and dropped it.
     *
     * Scope boundary: the wiki knowledge base and the technician/tooling-gap AI
     * logs are intentionally NOT repointed. They don't define client identity and
     * stay on the soft-deleted duplicate, out of the survivor's operational views.
     *
     * Unlike deleteClient(), merge does NOT block on open tickets / active
     * contracts / unpaid invoices — consolidating those is the whole point.
     *
     * @return array{tickets:int,assets:int,people:int,calls:int,emails:int,contracts:int,invoices:int,licenses:int,alerts:int,reseller_children:int}
     */
    public function mergeClients(Client $survivor, Client $duplicate, int $mergedByUserId): array
    {
        if ($survivor->id === $duplicate->id) {
            throw new \InvalidArgumentException('Cannot merge a client into itself.');
        }

        return DB::transaction(function () use ($survivor, $duplicate, $mergedByUserId) {
            // Pessimistic lock both rows for the duration of the merge
            $survivor = Client::lockForUpdate()->findOrFail($survivor->id);
            $duplicate = Client::lockForUpdate()->findOrFail($duplicate->id);

            // Repoint the client-owned FKs via the query builder: no observers
            // fire and soft-deleted rows move too (people/contracts/invoices use
            // SoftDeletes), so no reference is orphaned on the tombstoned client.
            $counts = [];
            foreach ([
                'tickets' => 'tickets',
                'assets' => 'assets',
                'people' => 'people',
                'calls' => 'phone_calls',
                'emails' => 'emails',
                'contracts' => 'contracts',
                'invoices' => 'invoices',
            ] as $key => $table) {
                $counts[$key] = DB::table($table)
                    ->where('client_id', $duplicate->id)
                    ->update(['client_id' => $survivor->id]
                        // No observer runs here: mark the stored health score out of date.
                        + ($table === 'assets' ? ['health_computed_at' => null] : []));
            }

            // Licenses carry a unique index on (license_type_id, client_id,
            // vendor_ref). Move the ones that won't collide; a duplicate row that
            // would collide (same type + same NON-NULL vendor_ref) is redundant
            // with the survivor's and is dropped. A NULL vendor_ref never
            // collides (NULLs are distinct in a unique index), so it always moves.
            $movedLicenses = 0;
            foreach (DB::table('licenses')->where('client_id', $duplicate->id)->get() as $license) {
                $collides = $license->vendor_ref !== null
                    && DB::table('licenses')
                        ->where('client_id', $survivor->id)
                        ->where('license_type_id', $license->license_type_id)
                        ->where('vendor_ref', $license->vendor_ref)
                        ->exists();
                if ($collides) {
                    DB::table('licenses')->where('id', $license->id)->delete();
                } else {
                    DB::table('licenses')->where('id', $license->id)->update(['client_id' => $survivor->id]);
                    $movedLicenses++;
                }
            }
            $counts['licenses'] = $movedLicenses;

            $counts['alerts'] = $this->moveAlerts($survivor->id, $duplicate->id);

            // Re-parent the duplicate's reseller children onto the survivor.
            // Exclude the survivor itself so a "survivor resold BY the duplicate"
            // link can't become a self-reseller — that dangling link is nulled
            // below instead.
            $counts['reseller_children'] = DB::table('clients')
                ->where('reseller_id', $duplicate->id)
                ->where('id', '!=', $survivor->id)
                ->update(['reseller_id' => $survivor->id]);
            if ((int) $survivor->reseller_id === $duplicate->id) {
                $survivor->reseller_id = null; // a client cannot be its own reseller
            }

            // Tags — move the ones the survivor lacks, then detach all from the
            // duplicate, through TagService so each change is logged (source 'merge').
            app(TagService::class)->moveAll($duplicate, $survivor, User::find($mergedByUserId), 'merge');

            // Fill only BLANK profile fields on the survivor — never overwrite.
            // None of these columns are unique, so copying can't collide.
            // Integration mapping IDs (stripe/qbo/ninja/…) are intentionally NOT
            // carried: they are 1:1 external links that retire with the duplicate
            // and can be re-mapped in Settings.
            foreach ([
                'phone', 'phone_display', 'email', 'website',
                'address_line1', 'address_line2', 'city', 'state', 'postcode',
                'primary_tech_id',
            ] as $field) {
                if (blank($survivor->{$field}) && filled($duplicate->{$field})) {
                    $survivor->{$field} = $duplicate->{$field};
                }
            }

            // Audit: a record line on the survivor and a tombstone on the duplicate
            $merger = User::find($mergedByUserId)?->name ?? 'Unknown';
            $when = now()->toDateString();
            $moved = [];
            foreach ([
                [$counts['tickets'], 'ticket', 'tickets'],
                [$counts['assets'], 'device', 'devices'],
                [$counts['people'], 'contact', 'contacts'],
                [$counts['calls'], 'call', 'calls'],
                [$counts['emails'], 'email', 'emails'],
                [$counts['contracts'], 'contract', 'contracts'],
                [$counts['invoices'], 'invoice', 'invoices'],
                [$counts['licenses'], 'license', 'licenses'],
                [$counts['alerts'], 'alert', 'alerts'],
            ] as [$n, $one, $many]) {
                if ($n) {
                    $moved[] = "{$n} ".($n === 1 ? $one : $many);
                }
            }
            $movedSummary = $moved ? ' Moved: '.implode(', ', $moved).'.' : '';

            $survivor->notes = trim(($survivor->notes ? $survivor->notes."\n\n" : '')
                ."Merged client '{$duplicate->name}' (#{$duplicate->id}) on {$when} by {$merger}.{$movedSummary}");
            $duplicate->notes = trim(($duplicate->notes ? $duplicate->notes."\n\n" : '')
                ."Merged into '{$survivor->name}' (#{$survivor->id}) on {$when} by {$merger}.");

            $duplicate->save();
            $survivor->save();

            $duplicate->delete();

            // The merge moved tickets and contracts by query builder, so no model hook saw it:
            // re-run the survivor's held debits once it commits (card I3EvQKUV r2). A release
            // failure is logged and never takes the merge down with it.
            $survivorId = (int) $survivor->id;
            DB::afterCommit(function () use ($survivorId) {
                try {
                    app(PrepayService::class)->releaseHeldDebits($survivorId);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('[Prepay] Held debits release failed', [
                        'client_id' => $survivorId,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

            return $counts;
        });
    }

    /**
     * Move every alert of the duplicate to the survivor. Only client_id changes,
     * and the key of a second Comet alert (CometJobCodes::clientSeriesKey) that
     * ends in the duplicate's number: it gets the survivor's number, so later
     * events of the series find it. When the survivor's key is taken, the moved
     * alert keeps its old key and both rows stay. No later event reaches that one,
     * so staff resolve it by hand. The same is true of the first alert of a series
     * when it and the second one end up at the survivor: events use the second.
     *
     * The merge holds both client rows. Writing a new alert for one of them needs
     * that row (foreign key), so no event can take a free key while this runs. An
     * event that has just looked for that free key can deadlock with the rename.
     * The database then undoes one of the two. The event is run again, up to its
     * limit of tries; a merge is not run again.
     *
     * A Comet event can read its device before the merge ends and then wait here
     * for the second alert. It goes on with the duplicate's key. If that alert
     * kept its key, the event counts on it or closes it, not the survivor's own
     * one. If the key was renamed, a success closes nothing and the alert stays
     * open until the next success. Either way the alert is at the survivor.
     */
    private function moveAlerts(int $survivorId, int $duplicateId): int
    {
        $ending = CometJobCodes::clientSeriesKey('', $duplicateId);
        $comet = fn () => DB::table('alerts')->where('source', AlertSource::Comet->value);

        foreach ($comet()->where('client_id', $duplicateId)->pluck('source_alert_id', 'id') as $id => $key) {
            if (! str_ends_with($key, $ending)) {
                continue;
            }
            $newKey = CometJobCodes::clientSeriesKey(substr($key, 0, -strlen($ending)), $survivorId);
            if (! $comet()->where('source_alert_id', $newKey)->exists()) {
                DB::table('alerts')->where('id', $id)->update(['source_alert_id' => $newKey]);
            }
        }

        return DB::table('alerts')->where('client_id', $duplicateId)->update(['client_id' => $survivorId]);
    }

    private function normalizePhone(array &$data): void
    {
        if (! empty($data['phone'])) {
            $data['phone_display'] = PhoneNumber::format($data['phone']);
            $data['phone'] = PhoneNumber::normalize($data['phone']);
        } else {
            $data['phone'] = null;
            $data['phone_display'] = null;
        }
    }
}
