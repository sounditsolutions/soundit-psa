@extends('layouts.app')

@section('title', $vendor->name)

{{-- One vendor. All staff read it; the edit controls are drawn for admins only, and the routes refuse everyone else. --}}
@section('content')
@php
    $isAdmin = auth()->user()->isAdmin();
    $tz = \App\Support\AppTimezone::get(); // once: toAppTz() reads the setting on every call
@endphp
<div class="mb-3">
    <a href="{{ route('vendors.index') }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to Vendors</a>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="d-flex align-items-center gap-2">
        <h4 class="section-title mb-0">{{ $vendor->name }}</h4>
        @include('vendors._status', ['active' => $vendor->is_active])
    </div>
    @if($isAdmin)
        <div class="d-flex gap-2">
            <a href="{{ route('vendors.edit', $vendor) }}" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil me-1"></i>Edit</a>
            <form method="POST" action="{{ route($vendor->is_active ? 'vendors.deactivate' : 'vendors.reactivate', $vendor) }}">
                @csrf
                <button type="submit" class="btn btn-outline-secondary btn-sm">{{ $vendor->is_active ? 'Deactivate' : 'Reactivate' }}</button>
            </form>
        </div>
    @else
        <span class="text-muted small">Only admins can change vendors.</span>
    @endif
</div>

{{-- A refused Reactivate of the vendor. It can be keyed on is_active or support_email. --}}
@foreach($errors->all() as $message)
    <div class="alert alert-danger" role="alert">{{ $message }}</div>
@endforeach

<div class="card overflow-hidden mb-3">
    <div class="card-header"><i class="bi bi-info-circle me-2"></i>Details</div>
    <div class="card-body">
        <div class="row vendor-details">
            <div class="col-md-6">
                <dl class="row mb-0">
                    <dt class="col-sm-4">What we buy</dt><dd class="col-sm-8">{{ $vendor->what_we_buy ?? '-' }}</dd>
                    <dt class="col-sm-4">Support email</dt><dd class="col-sm-8">{{ $vendor->support_email ?? '-' }}</dd>
                    <dt class="col-sm-4">Support portal</dt>
                    <dd class="col-sm-8">
                        @if(\Illuminate\Support\Str::isUrl($vendor->support_portal_url, ['http', 'https']))
                            <a href="{{ $vendor->support_portal_url }}" target="_blank" rel="noopener noreferrer">{{ $vendor->support_portal_url }} <i class="bi bi-box-arrow-up-right"></i></a>
                        @else
                            {{ $vendor->support_portal_url ?? '-' }}
                        @endif
                    </dd>
                </dl>
            </div>
            <div class="col-md-6">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Account number</dt><dd class="col-sm-8">{{ $vendor->account_number ?? '-' }}</dd>
                    <dt class="col-sm-4">Relationship owner</dt><dd class="col-sm-8">{{ $vendor->relationshipOwner?->name ?? '-' }}</dd>
                    <dt class="col-sm-4">Notes</dt><dd class="col-sm-8 vendor-notes">{{ $vendor->notes ?? '-' }}</dd>
                </dl>
            </div>
        </div>
    </div>
</div>

<div class="card overflow-hidden mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person me-2"></i>Contacts</span>
        @if($isAdmin)
            <a href="{{ route('vendors.contacts.create', $vendor) }}" class="btn btn-light btn-sm vendor-add-contact"><i class="bi bi-plus-lg me-1"></i>Add contact</a>
        @endif
    </div>
    @if($contacts->isEmpty())
        <div class="card-body text-muted">No contacts yet.</div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="thead-plain">
                    <tr>
                        <th class="ps-3">Name</th><th>Role</th><th>Email</th><th>Phone</th><th>Status</th>
                        @if($isAdmin)<th class="pe-3"><span class="visually-hidden">Actions</span></th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($contacts as $contact)
                        <tr>
                            <td class="ps-3">{{ $contact->name }}</td>
                            <td>{{ $contact->role ?? '-' }}</td>
                            <td>{{ $contact->email }}</td>
                            <td class="text-nowrap">{{ $contact->phone ?? '-' }}</td>
                            <td>@include('vendors._status', ['active' => $contact->is_active])</td>
                            @if($isAdmin)
                                <td class="pe-3 text-end text-nowrap">
                                    <a href="{{ route('vendors.contacts.edit', [$vendor, $contact]) }}" class="btn btn-link btn-sm py-0 px-1" aria-label="Edit {{ $contact->name }}">Edit</a>
                                    <form method="POST" action="{{ route($contact->is_active ? 'vendors.contacts.deactivate' : 'vendors.contacts.reactivate', [$vendor, $contact]) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-link btn-sm py-0 px-1 text-decoration-none" aria-label="{{ $contact->is_active ? 'Deactivate' : 'Reactivate' }} {{ $contact->name }}">{{ $contact->is_active ? 'Deactivate' : 'Reactivate' }}</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                        @foreach($errors->getBag('contact-'.$contact->id)->all() as $message)
                            <tr><td colspan="6" class="px-3 text-danger small" role="alert">{{ $message }}</td></tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card overflow-hidden mb-3">
    <div class="card-header"><i class="bi bi-ticket-perforated me-2"></i>Linked tickets</div>
    @if($tickets->total() === 0)
        <div class="card-body text-muted">No linked tickets.</div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="thead-plain">
                    <tr><th class="ps-3">Ticket</th><th>Subject</th><th>Client</th><th>Status</th><th>Linked by</th><th class="pe-3">Linked</th></tr>
                </thead>
                <tbody>
                    @foreach($tickets as $ticket)
                        <tr>
                            <td class="ps-3 text-nowrap"><a href="{{ route('tickets.show', $ticket) }}">{{ $ticket->display_id }}</a></td>
                            <td>{{ $ticket->subject }}</td>
                            <td>{{ $ticket->client?->name ?? '-' }}</td>
                            <td><span class="badge {{ $ticket->status->badgeClass() }}">{{ $ticket->status->label() }}</span></td>
                            <td>{{ $linkers->get($ticket->pivot->linked_by_user_id) ?? $ticket->pivot->linked_by_label ?? '-' }}</td>
                            <td class="pe-3 text-nowrap">{{ $ticket->pivot->created_at?->setTimezone($tz)->format('M j, Y') ?? '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($tickets->hasPages())<div class="card-body py-2">{{ $tickets->links() }}</div>@endif
    @endif
</div>
@endsection

@push('styles')
<style>
.thead-plain th { background: #f8f9fc; color: var(--primary); font-family: 'Montserrat', sans-serif; font-weight: 600; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.5px; }
.vendor-details dt { font-weight: 600; color: #6b7280; }
.vendor-details dd { overflow-wrap: anywhere; }
.vendor-details a { color: var(--primary); font-weight: 500; text-decoration: none; }
.vendor-notes { white-space: pre-line; }
.vendor-add-contact { text-transform: none; letter-spacing: normal; color: var(--primary); background: #fff; font-family: 'Inter', sans-serif; font-weight: 400; }
.vendor-add-contact i { color: inherit; }
</style>
@endpush
