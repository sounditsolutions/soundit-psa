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

    /** No link write failed. */
    public const NOTHING_SAVED = 'Nothing was saved.';

    public const NOT_KNOWN = 'It is not known whether the links were saved. Reload this page and check them.';

    /**
     * The vendors whose numbers are checked for a removed holder here, and the column of
     * each. Other vendors can have a unique number too, such as Huntress and Control D.
     */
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

    /** Stays true when the write of a link fails. */
    private bool $inWrite = false;

    /** @param  array<int, int|string>  $numbers  the numbers submitted with a client */
    public function __construct(private readonly string $vendor, private readonly array $numbers = []) {}

    /**
     * The sentence that names the removed client that holds one of these numbers, or
     * the one with the lowest id when there are more. Null when none is held or the
     * vendor is not in the list above.
     *
     * @param  array<int, int|string>  $numbers
     */
    public static function heldByRemovedClient(string $vendor, array $numbers): ?string
    {
        if (! isset(self::COLUMNS[$vendor]) || $numbers === []) {
            return null;
        }

        // PHP makes an integer of an array key such as '7'. The numbers are sent as text, since
        // MariaDB reads '7x' as 7 when it compares a text column with an integer.
        $holder = Client::onlyTrashed()->whereIn(self::COLUMNS[$vendor], array_map(strval(...), $numbers))
            ->orderBy('id')->first(['name']);

        return $holder === null ? null
            : "This number is still held by a removed client ({$holder->name}). It was not saved.";
    }

    /**
     * Runs $save in a transaction, unless a removed client holds one of the numbers.
     * A database error is logged without its text and comes back as a sentence for
     * staff: NOTHING_SAVED when $save did not start. When its own error comes back
     * after the undo: NOT_SAVED if write() failed, NOTHING_SAVED if not. NOT_KNOWN when
     * $save started and the error is from the commit, from the undo, or after either.
     * Any other error is thrown on, unless a database error from the undo, or after
     * it, takes its place.
     *
     * @param  Closure(self): void  $save
     * @return string|null the sentence, or null when the save is done
     */
    public function run(Closure $save): ?string
    {
        $started = false;
        $saveError = null;

        try {
            return DB::transaction(function () use ($save, &$started, &$saveError): ?string {
                $held = self::heldByRemovedClient($this->vendor, $this->numbers);
                if ($held !== null) {
                    return $held;
                }

                $started = true;
                try {
                    $save($this);
                } catch (Throwable $e) {
                    $saveError = $e;
                    throw $e;
                }

                return null;
            });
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

            if (! $this->inWrite) {
                return self::NOTHING_SAVED;
            }

            $name = $this->failedClientName();

            return self::NOT_SAVED.($name === null ? '' : " Client: {$name}");
        }
    }

    /** @param  array<string, mixed>  $columns */
    public function write(mixed $clientId, array $columns): void
    {
        $this->writing = is_numeric($clientId) ? (int) $clientId : null;
        $this->inWrite = true;
        Client::where('id', $clientId)->update($columns);
        $this->inWrite = false;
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
