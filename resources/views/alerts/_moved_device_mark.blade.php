{{-- Shown under an alert whose device is now at another client. Needs $alert with asset loaded. --}}
@if($alert->deviceIsAtOtherClient())
    <div class="small text-wrap mt-1">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>This device now belongs to another client.
        @if($alert->newAlertsCanBeRefused())
            New alerts from this device can be refused while it belongs to another client.
        @endif
    </div>
@endif
