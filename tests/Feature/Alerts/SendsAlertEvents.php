<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Jobs\ProcessNinjaWebhook;
use App\Jobs\ProcessTacticalWebhook;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\NinjaWebhook;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TacticalWebhook;
use Illuminate\Support\Str;

/** One device that Comet, Ninja and Tactical all know, and an event from each of them. */
trait SendsAlertEvents
{
    private const HOST = 'EXAMPLE-SRV-01';

    private const T0 = 1_760_000_000;

    private NinjaWebhook|TacticalWebhook|null $webhook = null;

    private function configureSources(): void
    {
        Setting::setValue('comet_server_url', 'https://comet.example.test');
        Setting::setEncrypted('comet_admin_user', 'admin');
        Setting::setEncrypted('comet_admin_password', 'pw');
        Setting::setEncrypted('comet_webhook_key', 'test-key');
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setValue('ninja_enabled', '1');
    }

    private function device(?Client $client): Asset
    {
        $device = Asset::factory()->create(['client_id' => $client?->id, 'hostname' => self::HOST, 'comet_device_id' => 'dev-1', 'ninja_id' => 4711]);
        TacticalAsset::create(['asset_id' => $device->id, 'agent_id' => 'agent-1', 'hostname' => self::HOST]);

        return $device;
    }

    private function storedAlert(AlertSource $source, ?Client $client, ?Asset $device, AlertStatus $status = AlertStatus::Active): Alert
    {
        return Alert::create([
            'asset_id' => $device?->id, 'client_id' => $client?->id, 'source' => $source,
            'source_alert_id' => ['comet' => 'dev-1:item-1:vault-1:backup', 'ninja' => 'series-1', 'tactical' => '84213'][$source->value],
            'severity' => AlertSeverity::Error, 'status' => $status, 'title' => 'First title', 'hostname' => self::HOST,
            'resolved_at' => $status === AlertStatus::Resolved ? now()->subHour() : null,
            'metadata' => ['last_event_time' => self::T0, 'last_event_guid' => 'first-guid'], 'fired_at' => now()->subDay(),
        ]);
    }

    /** @return string what the sender or the webhook row says afterwards */
    private function raise(AlertSource $source): string
    {
        return $this->sendEvent($source, true);
    }

    private function clear(AlertSource $source): string
    {
        return $this->sendEvent($source, false);
    }

    private function sendEvent(AlertSource $source, bool $fails): string
    {
        if ($source === AlertSource::Comet) {
            $response = $this->withHeaders(['Authorization' => 'Bearer test-key'])->postJson('/api/webhooks/comet', [
                'Type' => \Comet\Def::SEVT_JOB_COMPLETED, 'Data' => $this->cometJob($fails),
            ]);

            return $response->status().' '.$response->json('status');
        }

        if ($source === AlertSource::Ninja) {
            $this->webhook = NinjaWebhook::create([
                'activity_type' => $fails ? 'TRIGGERED' : 'RESET', 'ninja_device_id' => 4711, 'status' => 'pending',
                'payload' => [
                    'activityType' => 'CONDITION', 'seriesUid' => 'series-1', 'deviceId' => 4711,
                    'severity' => 'MAJOR', 'message' => 'Example text', 'sourceName' => 'Disk health',
                ],
            ]);
            ProcessNinjaWebhook::dispatchSync($this->webhook->id);
        } else {
            $event = $fails ? 'alert_failure' : 'alert_resolved';
            $payload = json_decode(file_get_contents(base_path("tests/Fixtures/tactical/{$event}.json")), true);
            $this->webhook = TacticalWebhook::factory()->create([
                'event' => $event, 'agent_id' => 'agent-1', 'status' => 'pending', 'attempts' => 0,
                'payload' => array_replace($payload, ['agent_id' => 'agent-1', 'alert_id' => 84213, 'hostname' => self::HOST]),
            ]);
            ProcessTacticalWebhook::dispatchSync($this->webhook->id);
        }

        $this->webhook->refresh();

        return "{$this->webhook->status}, attempts {$this->webhook->attempts}";
    }

    private function cometJob(bool $fails): array
    {
        $job = new \Comet\BackupJobDetail;
        $job->GUID = (string) Str::uuid();
        $job->Username = 'example-backup-user';
        $job->DeviceID = 'dev-1';
        $job->SourceGUID = 'item-1';
        $job->DestinationGUID = 'vault-1';
        $job->Classification = \Comet\Def::JOB_CLASSIFICATION_BACKUP;
        $job->Status = $fails ? \Comet\Def::JOB_STATUS_FAILED_ERROR : \Comet\Def::JOB_STATUS_STOP_SUCCESS;
        $job->StartTime = self::T0 + 40;
        $job->EndTime = self::T0 + 100;

        return $job->toArray(false);
    }
}
