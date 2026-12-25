<?php

namespace App\Services;

use App\Models\Client;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/** Saves the client links of one vendor's mapping page in one transaction. */
class ClientMappingSave
{
    public const NOT_SAVED = 'Nothing was saved. One of the links could not be written.';

    /** Vendors with a unique number that a removed client keeps, and the column that holds it. */
    private const COLUMNS = [
        'mesh' => 'mesh_customer_id',
        'cipp' => 'cipp_tenant_domain',
        'zorus' => 'zorus_customer_id',
        'servosity' => 'servosity_company_id',
        'stripe' => 'stripe_customer_id',
        'qbo' => 'qbo_customer_id',
        'appriver' => 'appriver_customer_id',
        'printix' => 'printix_tenant_id',
    ];

    /** The client whose link is being written. */
    private ?int $writing = null;

    /** @param  array<int, int|string>  $numbers  the numbers submitted with a client */
    public function __construct(private readonly string $vendor, private readonly array $numbers = []) {}

    /**
     * The sentence for the first of these numbers that a removed client holds,
     * or null when none is held or the vendor is not in the list above.
     *
     * @param  array<int, int|string>  $numbers
     */
    public static function heldByRemovedClient(string $vendor, array $numbers): ?string
    {
        if (! isset(self::COLUMNS[$vendor]) || $numbers === []) {
            return null;
        }

        // An all-digit array key is an integer in PHP; the columns are compared as text.
        $holder = Client::onlyTrashed()->whereIn(self::COLUMNS[$vendor], array_map(strval(...), $numbers))
            ->orderBy('id')->first(['name']);

        return $holder === null ? null
            : "This number is still held by a removed client ({$holder->name}). It was not saved.";
    }

    /**
     * Runs $save in a transaction, unless a removed client holds one of the numbers.
     * A database error undoes it, is logged without its text, and comes back as
     * the sentence for staff. Any other error is thrown on.
     *
     * @param  Closure(self): void  $save
     * @return string|null why nothing was saved, or null when the save is done
     */
    public function run(Closure $save): ?string
    {
        try {
            return DB::transaction(function () use ($save): ?string {
                $held = self::heldByRemovedClient($this->vendor, $this->numbers);
                if ($held === null) {
                    $save($this);
                }

                return $held;
            });
        } catch (PDOException $e) {
            Log::error('[ClientLinks] Mapping page save failed', [
                'exception' => $e::class,
                'sqlstate' => $e->errorInfo[0] ?? $e->getCode(),
                'driver_code' => $e->errorInfo[1] ?? null,
                'vendor' => $this->vendor,
                'client_id' => $this->writing,
            ]);

            $name = $this->failedClientName();

            return self::NOT_SAVED.($name === null ? '' : " Client: {$name}");
        }
    }

    /** @param  array<string, mixed>  $columns */
    public function write(mixed $clientId, array $columns): void
    {
        $this->writing = is_numeric($clientId) ? (int) $clientId : null;
        Client::where('id', $clientId)->update($columns);
        $this->writing = null;
    }

    private function failedClientName(): ?string
    {
        try {
            return $this->writing === null ? null : Client::whereKey($this->writing)->value('name');
        } catch (PDOException) {
            return null;
        }
    }
}
