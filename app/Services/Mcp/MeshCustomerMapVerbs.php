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
 * other client holds it (trimmed, case-insensitive, as MeshReadTools
 * compares). There is no override: changing a mapping or sharing a customer
 * is staff work on the web page. It is a direct write, not staged, and
 * every attempt leaves one audit row through auditAttempt().
 */
trait MeshCustomerMapVerbs
{
    public const CUSTOMER_LIST_TOOL = 'mesh_list_customers';

    public const MAP_CLIENT_TOOL = 'mesh_map_client';

    /** The staff remedy every refusal names: the bulk page rewrites mappings; one client's card links or unlinks. */
    private const MAP_STAFF_ROUTE = 'Changing an existing mapping, or mapping one Mesh customer to two clients, is staff work on the web page (Settings > Mesh Customer Mapping, or the client\'s Integrations tab), not this verb.';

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
            return ['error' => 'The Mesh customer list could not be read: '.$e->statusPhrase('the customer list read').' This is not an empty list; nothing is known about which clients are mapped.'];
        }

        $mapped = Client::query()->whereNotNull('mesh_customer_id')->orderBy('id')->get(['id', 'name', 'mesh_customer_id']);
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
                'psa_client' => $clients->isEmpty() ? null : ['id' => $clients->first()->id, 'name' => (string) $clients->first()->name],
                'also_mapped_to' => $clients->count() > 1
                    ? $clients->slice(1)->map(fn (Client $c): array => ['id' => $c->id, 'name' => (string) $c->name])->values()->all()
                    : [],
            ];
        }

        $stale = $mapped->filter(fn (Client $c): bool => ! isset($listed[MeshReadTools::normaliseId($c->mesh_customer_id)]))
            ->map(fn (Client $c): array => [
                'client_id' => $c->id,
                'client_name' => (string) $c->name,
                'mesh_customer_id' => (string) $c->mesh_customer_id,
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

    /**
     * WRITE: map ONE unmapped client to one live, unmapped Mesh customer.
     * Every return path but the argument guard's own (which audits itself)
     * goes through $refuse or the success audit, so each attempt leaves
     * exactly one audit row.
     *
     * @return array<string, mixed>
     */
    private function mapMeshClient(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = self::MAP_CLIENT_TOOL;
        $requested = is_string($arguments['mesh_customer_uuid'] ?? null) ? trim($arguments['mesh_customer_uuid']) : '';
        $hash = $this->contentHash($tool, $clientId, $requested, []);
        $refuse = function (string $message, ?string $old) use ($tool, $clientId, $hash, $actorLabel, $requested): array {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $hash,
                "Refused: {$message} Old mesh_customer_id: ".($old ?? 'none').'; requested: '.($requested === '' ? 'none' : $requested).'; nothing was written.', $actorLabel);

            return ['error' => "{$message} Nothing was written."];
        };

        // baseGuard() audits its own refusals except an over-long reason, so that one is refused here.
        if (is_string($arguments['reason'] ?? null) && mb_strlen(trim($arguments['reason'])) > self::REASON_MAX) {
            return $refuse('reason must be '.self::REASON_MAX.' characters or fewer.', null);
        }
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error'].'. Nothing was written.'];
        }

        $client = $clientId !== null && $clientId > 0 ? Client::find($clientId) : null;
        if (! $client) {
            return $refuse('Client not found.', null);
        }
        if (! preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $requested)) {
            return $refuse('mesh_customer_uuid must be one Mesh customer uuid (see mesh_list_customers).', $client->mesh_customer_id);
        }
        if ($client->mesh_customer_id !== null) {
            return $refuse("{$client->name} is already mapped to a Mesh customer (".$client->mesh_customer_id.'), so this verb does not change it. '.self::MAP_STAFF_ROUTE, $client->mesh_customer_id);
        }

        try {
            $rows = app(MeshClient::class)->listAllCustomers();
        } catch (MeshClientException $e) {
            return $refuse('Mesh\'s customer list could not be read ('.rtrim($e->statusPhrase('the customer list read'), '.').'), so the uuid could not be checked against it.', null);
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
            return $refuse("{$requested} is not on Mesh's live customer list.", null);
        }
        $uuid = trim($live['id']);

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
                ->lockForUpdate()->get(['id', 'mesh_customer_id'])
                ->first(fn (Client $other): bool => MeshReadTools::normaliseId($other->mesh_customer_id) === $key);
            if ($holder !== null) {
                return ['refused' => "Mesh customer {$uuid} is already mapped to another PSA client (id {$holder->id}). ".self::MAP_STAFF_ROUTE, 'old' => null];
            }
            // Targeted: this row, this column, and only while it is still unset.
            $written = Client::query()->whereKey($client->id)->whereNull('mesh_customer_id')->toBase()->update(['mesh_customer_id' => $uuid]);

            return $written === 1 ? ['old' => null] : ['refused' => 'The client\'s mapping changed while this call ran.', 'old' => null];
        });
        if (isset($outcome['refused'])) {
            return $refuse($outcome['refused'], $outcome['old']);
        }

        \Illuminate\Support\Facades\Cache::forget('integration_entities_mesh');
        $this->auditAttempt($tool, 'executed', $client->id, null, $hash,
            "Mapped {$client->name} to Mesh customer {$uuid}. Old mesh_customer_id: none; new: {$uuid}. Reason: {$guard['reason']}", $actorLabel);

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

    /** @return array<int, array<string, mixed>> */
    private static function customerMapDefinitions(): array
    {
        return [
            self::tool(
                self::CUSTOMER_LIST_TOOL,
                'List EVERY Mesh Email Security customer (all pages of Mesh\'s customer list) and the PSA client each one is mapped to. READ-ONLY. '
                .'Per customer: mesh_customer_uuid, company_name, primary_domain, secondary_domains (as Mesh returns them), and psa_client (id and name) or null when no PSA client is mapped to it; also_mapped_to lists any further client holding the same customer. '
                .'stale_mappings lists PSA clients whose stored Mesh customer id is not on Mesh\'s list. A failed or incomplete Mesh read (including the page ceiling) is an error, never an empty or partial list. Takes no client_id. Requires an explicit grant.',
                [],
                [],
            ),
            self::tool(
                self::MAP_CLIENT_TOOL,
                'Map ONE PSA client to its Mesh Email Security customer: writes only that client\'s Mesh customer id, immediately (not staged), and leaves an audit row with the old and new value for every attempt. '
                .'REFUSES: a client that already has a Mesh mapping (even to the same uuid); a uuid already mapped to another PSA client; a uuid that is not on Mesh\'s live customer list, which is read in full first; and any call when that list cannot be read. There is no override or force option. '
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
