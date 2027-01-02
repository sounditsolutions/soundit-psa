<?php

namespace App\Services;

use App\Enums\AlertSource;

/**
 * An alert was not written, a ticket was not made from it, or it was not attached
 * to one, because its client is removed (soft-deleted, by a deletion or by a merge
 * into another client).
 * For an alert storm ticket it can be the device's client, when the alert has none.
 * The message names the client by number. The context holds the source, the client
 * number and the device number.
 */
class AlertClientRemovedException extends \RuntimeException
{
    public function __construct(
        public readonly AlertSource $source,
        public readonly int $clientId,
        public readonly ?int $assetId,
    ) {
        parent::__construct("Client {$clientId} was removed.");
    }

    /** @return array{source: string, client_id: int, asset_id: int|null} */
    public function logContext(): array
    {
        return [
            'source' => $this->source->value,
            'client_id' => $this->clientId,
            'asset_id' => $this->assetId,
        ];
    }
}
