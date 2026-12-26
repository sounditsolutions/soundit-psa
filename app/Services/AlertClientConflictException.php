<?php

namespace App\Services;

use App\Enums\AlertSource;

/**
 * AlertService refused to update or resolve an open alert, or to revive a
 * resolved one, because the incoming occurrence names a different client than
 * the row that owns the key, or names no client while that row has one.
 *
 * A RuntimeException subclass, so a caller that already catches
 * RuntimeException keeps working; a caller that wants to answer with a clean
 * refusal (an HTTP 422, say) can catch this class specifically. It is thrown
 * before any write, so nothing about the existing row changes.
 */
class AlertClientConflictException extends \RuntimeException
{
    public function __construct(
        public readonly int $alertId,
        string $message,
        public readonly AlertSource $source,
        public readonly int $alertClientId,
        public readonly ?int $incomingClientId,
    ) {
        parent::__construct($message);
    }

    /**
     * What a log line about the refusal may hold: the source and numbers. No
     * title, text or host name, because they belong to one of two clients.
     *
     * @return array{source: string, alert_id: int, alert_client_id: int, incoming_client_id: int|null}
     */
    public function logContext(): array
    {
        return [
            'source' => $this->source->value,
            'alert_id' => $this->alertId,
            'alert_client_id' => $this->alertClientId,
            'incoming_client_id' => $this->incomingClientId,
        ];
    }
}
