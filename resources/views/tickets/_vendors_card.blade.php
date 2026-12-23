{{-- Vendors linked to this ticket. Any staff user links and unlinks. Expects: $ticket, $timelineTz, $linkedVendors, $vendorLinkers (user id => name).
     A ticket merged into another keeps its unlink buttons and has no Link vendor button: VendorService allows the one and refuses the other. --}}
<div class="card card-static shadow-sm mb-3" id="ticketVendors">
    <div class="card-header"><i class="bi bi-truck me-2"></i>Vendors</div>
    <div class="card-body">
        @foreach($errors->getBag('vendors')->all() as $message)
            <div class="text-danger small mb-2" role="alert">{{ $message }}</div>
        @endforeach
        @if(session('vendorNotice'))
            <div class="text-muted small mb-2" role="status">{{ session('vendorNotice') }}</div>
        @endif
        @forelse($linkedVendors as $vendor)
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <div class="ticket-vendor">
                    <a href="{{ route('vendors.show', $vendor) }}">{{ $vendor->name }}</a>
                    @unless($vendor->is_active)<span class="badge bg-secondary">Inactive</span>@endunless
                    <div class="text-muted small">{{ $vendor->support_email ?? '-' }}</div>
                    <div class="text-muted small">Linked by {{ $vendorLinkers->get($vendor->pivot->linked_by_user_id) ?? $vendor->pivot->linked_by_label ?? '-' }}, {{ $vendor->pivot->created_at?->setTimezone($timelineTz)->format('M j') ?? '-' }}</div>
                </div>
                <form method="POST" action="{{ route('tickets.vendors.destroy', [$ticket, $vendor]) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-link btn-sm text-danger p-0 px-1" title="Unlink vendor" aria-label="Unlink {{ $vendor->name }}"><i class="bi bi-x-lg"></i></button>
                </form>
            </div>
        @empty
            <p class="text-muted small mb-2">No vendor linked.</p>
        @endforelse

        @if($ticket->parent_ticket_id === null)
            <button type="button" class="btn btn-outline-primary btn-sm" id="vendorPickerOpen" aria-expanded="false" aria-controls="vendorPicker"><i class="bi bi-link-45deg me-1"></i>Link vendor</button>
            <form method="POST" action="{{ route('tickets.vendors.store', $ticket) }}" id="vendorPicker" class="d-none" data-options-url="{{ route('tickets.vendors.options', $ticket) }}">
                @csrf
                <input type="hidden" name="vendor_id" value="">
                <label for="vendorPickerSearch" class="form-label small text-muted mb-1">Link a vendor</label>
                <input type="text" id="vendorPickerSearch" class="form-control form-control-sm" autocomplete="off"
                       role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="vendorPickerList">
                <div id="vendorPickerList" class="vendor-picker-list d-none" role="listbox" aria-label="Link a vendor"></div>
                <div id="vendorPickerNone" class="small text-muted mt-1 d-none" role="status">No active vendor matches.</div>
                <div id="vendorPickerLinked" class="small text-muted mt-1 d-none" role="status">Already linked to this ticket.</div>
                <div id="vendorPickerFailed" class="small text-danger mt-1 d-none" role="alert">Vendor search failed. Try again.</div>
                <div class="form-text">Active vendors only.</div>
                <div class="d-flex gap-2 mt-2">
                    <button type="submit" class="btn btn-primary btn-sm" disabled>Link</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="vendorPickerCancel">Cancel</button>
                </div>
            </form>
        @endif
    </div>
</div>

@push('styles')
<style>
.ticket-vendor { overflow-wrap: anywhere; min-width: 0; }
.ticket-vendor a { color: var(--primary); font-weight: 500; text-decoration: none; }
#vendorPicker .btn-primary:disabled { background: var(--primary); border-color: var(--primary); }
.vendor-picker-list { border: 1px solid #e5e7eb; border-radius: 8px; margin-top: 6px; max-height: 16rem; overflow-y: auto; }
.vendor-picker-option { padding: 8px 12px; font-size: 0.875rem; cursor: pointer; border-bottom: 1px solid #e5e7eb; }
.vendor-picker-option:last-child { border-bottom: 0; }
.vendor-picker-option strong { display: block; color: var(--primary); }
.vendor-picker-option:hover { background: #f8f9fc; }
.vendor-picker-option[aria-selected="true"] { background: #f8f9fc; box-shadow: inset 0 0 0 1px var(--primary-light); }
</style>
@endpush

@push('scripts')
<script src="{{ asset('js/ticket-vendor-picker.js') }}?v={{ filemtime(public_path('js/ticket-vendor-picker.js')) }}"></script>
@endpush
