<?php

namespace App\Services;

use App\Models\Client;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/** Saves the client links of one vendor's mapping page in one transaction. */
class ClientMappingSave
{
    public const NOT_SAVED = 'Nothing was saved. One of the links could not be written.';

    public const NOT_KNOWN = 'It is not known whether the links were saved. Reload this page and check them.';

    /** The client whose link is being written. */
    private ?int $writing = null;

    public function __construct(private readonly string $vendor) {}

    /**
     * Runs $save in a transaction. A database error is logged without its text
     * and comes back as a sentence for staff: NOT_SAVED when $save did not start,
     * or when its own error comes back after the undo; NOT_KNOWN for an error from
     * the commit, from the undo, or after either. Any other error is thrown on,
     * unless a database error from the undo, or after it, takes its place.
     *
     * @param  Closure(self): void  $save
     * @return string|null the sentence, or null when the save is done
     */
    public function run(Closure $save): ?string
    {
        $started = false;
        $saveError = null;

        try {
            DB::transaction(function () use ($save, &$started, &$saveError): void {
                $started = true;
                try {
                    $save($this);
                } catch (Throwable $e) {
                    $saveError = $e;
                    throw $e;
                }
            });

            return null;
        } catch (PDOException $e) {
            Log::error('[ClientLinks] Mapping page save ended with a database error', [
                'exception' => $e::class,
                'sqlstate' => $e->errorInfo[0] ?? null,
                'driver_code' => $e->errorInfo[1] ?? null,
                'code' => $e->getCode(),
                'vendor' => $this->vendor,
                'client_id' => $this->writing,
            ]);

            // DB::transaction() throws the save's own error only after its undo returned.
            if ($started && $e !== $saveError) {
                return self::NOT_KNOWN;
            }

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
