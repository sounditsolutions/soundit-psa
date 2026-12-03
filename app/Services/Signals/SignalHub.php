<?php

namespace App\Services\Signals;

use App\Jobs\RouteSignalEvent;
use App\Models\SignalEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class SignalHub
{
    private const ALLOWED_CONTEXT_KEYS = [
        'category',
        'priority',
        'client_id',
        'destination_id',
        'transcript_unusable',
        // asset.watch_fired (card K3VEcxtw): the observation behind the fire, so
        // the owner can judge it. A null value is not scalar and is dropped below,
        // so last_seen/age_seconds are absent when the payload carried no last_seen.
        'watch_id',
        'state',
        'last_seen',
        'age_seconds',
        'observed_by',
        // intake.webform_received / intake.webform_verified (card JyBDeHPz): metadata only.
        'ticket_id',
        'review_url',
    ];

    public function emit(
        string $typeKey,
        ?Model $entity,
        string $summary,
        array $context = [],
        ?int $originEventId = null,
    ): ?SignalEvent {
        try {
            if (! SignalEventTypes::has($typeKey)) {
                Log::warning('[Signals] Unknown event type', ['type_key' => $typeKey]);

                return null;
            }

            $event = SignalEvent::create([
                'type_key' => $typeKey,
                'entity_type' => $entity?->getMorphClass(),
                'entity_id' => $entity?->getKey(),
                'summary' => $this->sanitizeSummary($summary),
                'context' => $this->sanitizeContext($context),
                'origin_event_id' => $originEventId,
                'occurred_at' => now(),
            ]);

            RouteSignalEvent::dispatch($event->id);

            return $event;
        } catch (\Throwable $e) {
            Log::error('[Signals] Emit failed', [
                'type_key' => $typeKey,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The summary is stored as written, capped at 500 characters. There is no
     * output scan: the operator removed the withhold-on-scan-hit from every
     * outbound surface (card 2197PDm2), and the email and webhook sinks send
     * this stored value.
     */
    private function sanitizeSummary(string $summary): string
    {
        return mb_substr($summary, 0, 500);
    }

    private function sanitizeContext(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            if (! in_array($key, self::ALLOWED_CONTEXT_KEYS, true) || ! is_scalar($value)) {
                continue;
            }

            $sanitized[$key] = $value;
        }

        while ($sanitized !== [] && strlen(json_encode($sanitized)) > 2048) {
            array_pop($sanitized);
        }

        return $sanitized;
    }
}
