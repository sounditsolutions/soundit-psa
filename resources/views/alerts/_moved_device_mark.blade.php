{{-- Shown under an alert whose device is now at another client, or at none. Needs $alert with asset loaded. --}}
@if($alert->deviceIsAtOtherClient())
    @php $deviceNowAt = $alert->asset->client_id === null ? 'no client' : 'another client'; @endphp
    <div class="small text-wrap mt-1">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>This device now belongs to {{ $deviceNowAt }}.
        @if($alert->newAlertsCanBeRefused())
            New alerts from this device can be refused while it belongs to {{ $deviceNowAt }}.
        @endif
    </div>
@endif
