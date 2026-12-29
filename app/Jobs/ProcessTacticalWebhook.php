<?php

namespace App\Jobs;

use App\Models\TacticalWebhook;
use App\Services\AlertClientConflictException;
use App\Services\AlertClientRemovedException;
use App\Services\Tactical\TacticalAlertService;
use App\Support\TacticalConfig;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessTacticalWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public readonly int $webhookId,
    ) {}

    public function handle(TacticalAlertService $alertService): void
    {
        $webhook = TacticalWebhook::find($this->webhookId);

        // Idempotent: a retry (or a duplicate dispatch) of an already-handled row no-ops.
        if (! $webhook || ! $webhook->isPending()) {
            return;
        }

        if (! TacticalConfig::isEnabled()) {
            $webhook->markSkipped('Tactical integration is disabled');

            return;
        }

        $event = $webhook->event;
        $payload = $webhook->payload ?? [];

        switch ($event) {
            case 'alert_failure':
                try {
                    $alert = $alertService->handleAlertFailure($payload);
                } catch (AlertClientConflictException $e) {
                    // A retry would be refused again, so the row is failed now. Its payload stays.
                    $webhook->markFailed($e->getMessage());
                    Log::warning('[Tactical Webhook] Alert refused: it was not matched to the client of the alert under this key', $e->logContext());

                    return;
                } catch (AlertClientRemovedException $e) {
                    // The service has run it several times already, so the row is failed now. Its payload stays.
                    $webhook->markFailed("No alert was written. {$e->getMessage()}");
                    Log::error('[Tactical Webhook] No alert was written: the client was removed', ['webhook_id' => $webhook->id] + $e->logContext());

                    return;
                }
                break;

            case 'alert_resolved':
                try {
                    $alert = $alertService->handleAlertResolved($payload);
                } catch (AlertClientConflictException $e) {
                    // The alert stays open, so staff still see it.
                    $webhook->markSkipped($e->getMessage());
                    Log::warning('[Tactical Webhook] Resolved event refused: it was not matched to the client of the alert under this key', $e->logContext());

                    return;
                }
                break;

            default:
                // Unknown event is a no-op we acknowledge, not a failure.
                $webhook->markSkipped("Unhandled event: {$event}");

                return;
        }

        // A null result means the service intentionally dropped it (below severity threshold,
        // transient/noise filter, or no matching open alert for a resolve) — retain the row as
        // skipped with its payload intact, rather than marking it processed or failed.
        if ($alert === null) {
            $webhook->markSkipped("Event '{$event}' produced no alert (filtered or no match)");

            return;
        }

        $webhook->markProcessed();

        // Fast-path (bd psa-xr84): a resolved alert for an agent with queued actions is
        // a low-latency signal the device may be back — trigger a targeted sweep so its
        // queue runs without waiting for the next device sync. Best-effort: Tactical
        // drops availability alerts for workstations (G4), so the device-sync hook is
        // the authoritative/complete trigger; this only accelerates the server case.
        if ($event === 'alert_resolved' && $webhook->agent_id) {
            SweepQueuedActionsForAgent::dispatchIfQueued((string) $webhook->agent_id);
        }
    }

    public function failed(\Throwable $e): void
    {
        $webhook = TacticalWebhook::find($this->webhookId);

        if ($webhook) {
            $webhook->markFailed($e->getMessage());
            // Never log the full payload — only the routing keys.
            Log::error('[Tactical Webhook] Processing failed', [
                'webhook_id' => $this->webhookId,
                'event' => $webhook->event,
                'agent_id' => $webhook->agent_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
