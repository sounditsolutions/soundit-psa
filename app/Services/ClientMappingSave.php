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

    /** The client whose link is being written. */
    private ?int $writing = null;

    public function __construct(private readonly string $vendor) {}

    /**
     * Runs $save in a transaction. A database error undoes it, is logged without
     * its text, and comes back as the sentence for staff. Any other error is
     * thrown on.
     *
     * @param  Closure(self): void  $save
     * @return string|null why nothing was saved, or null when the save is done
     */
    public function run(Closure $save): ?string
    {
        try {
            DB::transaction(fn () => $save($this));

            return null;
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
