<?php

namespace App\Services\Mcp;

use App\Models\Client;
use App\Services\Mesh\MeshClient;
use App\Services\Mesh\MeshClientException;
use App\Services\Mesh\MeshReadTools;
use Illuminate\Support\Facades\DB;

/**
 * PSA-487: the Mesh customer list (read) and the one-client mapping write.
 *
 * mesh_list_customers reads every page of Mesh's customer list
 * (MeshClient::listAllCustomers(), which throws rather than return a partial
 * list) and says which PSA client each customer maps to.
 *
 * mesh_map_client sets ONE client's clients.mesh_customer_id, and only when
 * that client has none, the uuid is on Mesh's live customer list, and no
 * other client holds it, archived clients included (trimmed,
 * case-insensitive, as MeshReadTools compares). There is no override:
 * changing an existing mapping is staff work on the web page, and one Mesh
 * customer cannot be mapped to two PSA clients. It is a direct write, not
 * staged.
 *
 * Audit: every refusal inside mapMeshClient() (its argument, reason and
 * kill-switch checks included) and every success leaves one audit row
 * through auditAttempt(), with the client's old mesh_customer_id and the
 * requested uuid. A call refused before this verb runs (the MCP
 * controller's grant, argument-schema and client_id checks, or Mesh
 * switched off or not configured) leaves no audit row of this kind; through
 * MCP it is recorded in the MCP audit log only.
 */
trait MeshCustomerMapVerbs
{
    public const CUSTOMER_LIST_TOOL = 'mesh_list_customers';

    public const MAP_CLIENT_TOOL = 'mesh_map_client';

    /** The staff remedy every refusal names: the bulk page rewrites mappings; one client's card links or unlinks. */
    private const MAP_STAFF_ROUTE = 'Changing an existing mapping is staff work on the web page (Settings > Mesh Customer Mapping, or the client\'s Integrations tab), not this verb. One Mesh customer cannot be mapped to two PSA clients.';

    /**
     * READ: every Mesh customer and the PSA client each maps to; then every
     * PSA client whose stored Mesh customer id is not on Mesh's list.
     *
     * @return array<string, mixed>
     */
    private function listMeshCustomers(array $arguments): array
    {
        if ($refused = $this->refusedArgumentKeys(self::CUSTOMER_LIST_TOOL, $arguments)) {
            return ['error' => 'These parameters are not accepted by '.self::CUSTOMER_LIST_TOOL.': '.implode('; ', $refused).'. Nothing was read.'];
        }

        try {
            $rows = app(MeshClient::class)->listAllCustomers();
        } catch (MeshClientException $e) {
            return ['error' => 'The Mesh customer list could not be read: '.$e->statusPhrase('the customer list read').' This is not an empty list: Mesh\'s customer list could not be read, so no customer was listed or checked, and nothing was changed.'];
        }

        // Archived clients too: the unique index and mesh_map_client both count
        // them, so a customer an archived client holds is not free to map.
        $mapped = Client::withTrashed()->whereNotNull('mesh_customer_id')->orderBy('id')->get(['id', 'name', 'mesh_customer_id', 'deleted_at']);
        $byKey = $mapped->groupBy(fn (Client $c): string => MeshReadTools::normaliseId($c->mesh_customer_id));

        $customers = [];
        $listed = [];
        $withoutId = 0;
        foreach ($rows as $row) {
            $uuid = is_string($row['id'] ?? null) && trim($row['id']) !== '' ? trim($row['id']) : null;
            $key = $uuid === null ? '' : MeshReadTools::normaliseId($uuid);
            if ($uuid === null) {
                $withoutId++;
            } else {
                $listed[$key] = true;
            }
            $clients = $key === '' ? collect() : ($byKey->get($key) ?? collect());
            $customers[] = [
                'mesh_customer_uuid' => $uuid,
                'company_name' => is_scalar($row['company_name'] ?? null) ? (string) $row['company_name'] : null,
                'primary_domain' => is_scalar($row['primary_domain'] ?? null) ? (string) $row['primary_domain'] : null,
                'secondary_domains' => is_scalar($row['secondary_domains'] ?? null) ? (string) $row['secondary_domains'] : null,
                'psa_client' => $clients->isEmpty() ? null : self::listedClient($clients->first()),
                'also_mapped_to' => $clients->count() > 1
                    ? $clients->slice(1)->map(fn (Client $c): array => self::listedClient($c))->values()->all()
                    : [],
            ];
        }

        $stale = $mapped->filter(fn (Client $c): bool => ! isset($listed[MeshReadTools::normaliseId($c->mesh_customer_id)]))
            ->map(fn (Client $c): array => [
                'client_id' => $c->id,
                'client_name' => (string) $c->name,
                'mesh_customer_id' => (string) $c->mesh_customer_id,
                'archived' => $c->trashed(),
                'stale' => true,
            ])->values()->all();

        return array_filter([
            'customer_count' => count($customers),
            'customers' => $customers,
            'stale_mappings' => $stale,
            'stale_note' => $stale === [] ? null : 'Each stale mapping is a PSA client whose stored Mesh customer id is not on Mesh\'s customer list. Fixing it is staff work on the web page.',
            'customers_without_id' => $withoutId > 0 ? $withoutId : null,
        ], fn ($v) => $v !== null);
    }

    /** @return array{id: int, name: string, archived: bool} */
    private static function listedClient(Client $client): array
    {
        return ['id' => $client->id, 'name' => (string) $client->name, 'archived' => $client->trashed()];
    }

    /**
     * WRITE: map ONE unmapped client to one live, unmapped Mesh customer.
     * The client is loaded first, so every refusal can name its old value.
     * Every return path goes through $refuse or the success audit, so each
     * call that reaches this method leaves exactly one audit row with the
     * client's old mesh_customer_id and the requested uuid. The argument,
     * reason and kill-switch checks are baseGuard()'s, made here so their
     * rows carry those two values too.
     *
     * @return array<string, mixed>
     */
    private function mapMeshClient(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = self::MAP_CLIENT_TOOL;
        $requested = is_string($arguments['mesh_customer_uuid'] ?? null) ? trim($arguments['mesh_customer_uuid']) : '';
        $hash = $this->contentHash($tool, $clientId, $requested, []);
        $refuse = function (string $message, ?string $old, string $status = 'rejected') use ($tool, $clientId, $hash, $actorLabel, $requested): array {
            $this->auditAttempt($tool, $status, $clientId, null, $hash,
                "Refused: {$message} Old mesh_customer_id: ".($old ?? 'none').'; requested: '.($requested === '' ? 'none' : $requested).'; nothing was written.', $actorLabel);

            return ['error' => "{$message} Nothing was written."];
        };

        $client = $clientId !== null && $clientId > 0 ? Client::find($clientId) : null;
        $old = $client?->mesh_customer_id;

        if ($refused = $this->refusedArgumentKeys($tool, $arguments)) {
            return $refuse("These parameters are not accepted by {$tool}: ".implode('; ', $refused).'.', $old);
        }
        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return $refuse('reason is required.', $old);
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            return $refuse('reason must be '.self::REASON_MAX.' characters or fewer.', $old);
        }
        if (\App\Support\TechnicianConfig::killSwitchEngaged()) {
            return $refuse('Technician kill-switch engaged; Mesh MCP admin action refused.', $old, 'blocked');
        }

        if (! $client) {
            return $refuse('Client not found.', null);
        }
        if (! preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $requested)) {
            return $refuse('mesh_customer_uuid must be one Mesh customer uuid (see mesh_list_customers).', $old);
        }
        if ($old !== null) {
            return $refuse("{$client->name} is already mapped to a Mesh customer ({$old}), so this verb does not change it. ".self::MAP_STAFF_ROUTE, $old);
        }

        try {
            $rows = app(MeshClient::class)->listAllCustomers();
        } catch (MeshClientException $e) {
            return $refuse('Mesh\'s customer list could not be read ('.rtrim($e->statusPhrase('the customer list read'), '.').'), so the uuid could not be checked against it.', $old);
        }

        $key = MeshReadTools::normaliseId($requested);
        $live = null;
        foreach ($rows as $row) {
            if (is_string($row['id'] ?? null) && MeshReadTools::normaliseId($row['id']) === $key) {
                $live = $row;
                break;
            }
        }
        if ($live === null) {
            return $refuse("{$requested} is not on Mesh's live customer list.", $old);
        }
        $uuid = trim($live['id']);

        try {
            $outcome = DB::transaction(function () use ($client, $key, $uuid): array {
                $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first(['id', 'mesh_customer_id']);
                if ($locked === null) {
                    return ['refused' => 'Client not found.', 'old' => null];
                }
                if ($locked->mesh_customer_id !== null) {
                    return ['refused' => "{$client->name} is already mapped to a Mesh customer (".$locked->mesh_customer_id.'), so this verb does not change it. '.self::MAP_STAFF_ROUTE, 'old' => $locked->mesh_customer_id];
                }
                // Every other client holding a Mesh id, archived ones included (the
                // unique index counts them), locked as linkEntity locks its check.
                $holder = Client::withTrashed()->whereKeyNot($client->id)->whereNotNull('mesh_customer_id')
                    ->lockForUpdate()->get(['id', 'mesh_customer_id', 'deleted_at'])
                    ->first(fn (Client $other): bool => MeshReadTools::normaliseId($other->mesh_customer_id) === $key);
                if ($holder !== null) {
                    return ['refused' => "Mesh customer {$uuid} is already mapped to another PSA client (id {$holder->id}".($holder->trashed() ? ', archived' : '').'). '.self::MAP_STAFF_ROUTE, 'old' => null];
                }
                // Targeted: this row, this column, and only while it is still unset.
                $written = Client::query()->whereKey($client->id)->whereNull('mesh_customer_id')->toBase()->update(['mesh_customer_id' => $uuid]);
                if ($written === 1) {
                    return ['old' => null];
                }

                // Missed: the row changed (or was archived) after the lock read; name what it holds now.
                return ['refused' => 'The client\'s mapping changed while this call ran.', 'old' => Client::withTrashed()->whereKey($client->id)->value('mesh_customer_id')];
            });
        } catch (\Throwable $e) {
            // The class only, never the message: a QueryException's message is
            // the SQL with its bindings. The transaction was rolled back.
            \Illuminate\Support\Facades\Log::error('[Mesh] mesh_map_client write failed ('.$e::class.')');

            return $refuse('The PSA database could not save the mapping, so the change was rolled back.', $this->meshIdNow($client->id, $old));
        }
        if (isset($outcome['refused'])) {
            return $refuse($outcome['refused'], $outcome['old']);
        }

        \Illuminate\Support\Facades\Cache::forget('integration_entities_mesh');
        $this->auditAttempt($tool, 'executed', $client->id, null, $hash,
            "Mapped {$client->name} to Mesh customer {$uuid}. Old mesh_customer_id: none; new: {$uuid}. Reason: {$reason}", $actorLabel);

        return [
            'status' => 'mapped',
            'client_id' => $client->id,
            'client_name' => (string) $client->name,
            'mesh_customer_uuid' => $uuid,
            'company_name' => is_scalar($live['company_name'] ?? null) ? (string) $live['company_name'] : null,
            'previous_mesh_customer_id' => null,
            'message' => "{$client->name} is now mapped to Mesh customer {$uuid}. Only this client's mapping was written.",
        ];
    }

    /** The client's stored Mesh id read again after a failed write; the value loaded before it when the read fails too. */
    private function meshIdNow(int $clientId, ?string $before): ?string
    {
        try {
            return Client::withTrashed()->whereKey($clientId)->value('mesh_customer_id');
        } catch (\Throwable) {
            return $before;
        }
    }

    /** @return array<int, array<string, mixed>> */
    private static function customerMapDefinitions(): array
    {
        return [
            self::tool(
                self::CUSTOMER_LIST_TOOL,
                'List EVERY Mesh Email Security customer (all pages of Mesh\'s customer list) and the PSA client each one is mapped to. READ-ONLY. '
                .'Per customer: mesh_customer_uuid, company_name, primary_domain, secondary_domains (as Mesh returns them), and psa_client (id, name, archived) or null when no PSA client is mapped to it; also_mapped_to lists any further client holding the same customer. '
                .'Each psa_client carries archived: true when that client is archived (an archived client still holds its customer). stale_mappings lists PSA clients, archived ones included, whose stored Mesh customer id is not on Mesh\'s list. A failed or incomplete Mesh read (including the page ceiling) is an error, never an empty or partial list. Takes no client_id. Requires an explicit grant.',
                [],
                [],
            ),
            self::tool(
                self::MAP_CLIENT_TOOL,
                'Map ONE PSA client to its Mesh Email Security customer: writes only that client\'s Mesh customer id, immediately (not staged). Every success, and every refusal made by this verb, leaves an audit row with the client\'s old Mesh customer id and the requested one; a call refused before the verb runs (not granted, an undeclared argument, no client_id, Mesh switched off) is recorded in the MCP audit log only. '
                .'REFUSES: a client that already has a Mesh mapping (even to the same uuid); a uuid already mapped to another PSA client, archived clients included; a uuid that is not on Mesh\'s live customer list, which is read in full first; and any call when that list cannot be read. There is no override or force option. '
                .self::MAP_STAFF_ROUTE.' Requires client_id, mesh_customer_uuid (from mesh_list_customers) and reason.',
                [
                    'mesh_customer_uuid' => ['type' => 'string', 'description' => 'The Mesh customer uuid to map this client to (mesh_list_customers lists them).'],
                    'reason' => ['type' => 'string', 'description' => 'Why this client is being mapped to this Mesh customer.'],
                ],
                ['mesh_customer_uuid', 'reason'],
            ),
        ];
    }
}
