<?php

namespace App\Services\Triage;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;

class ContactResolution
{
    public function __construct(
        public readonly ?Person $person = null,
        public readonly ?Client $client = null,
        public readonly ?Asset $asset = null,
        public readonly string $method = 'unknown',
    ) {}

    /** Stored with the triage run: the ids and the method, no names. */
    public function toArray(): array
    {
        return [
            'person_id' => $this->person?->id,
            'client_id' => $this->client?->id,
            'asset_id' => $this->asset?->id,
            'method' => $this->method,
        ];
    }
}
