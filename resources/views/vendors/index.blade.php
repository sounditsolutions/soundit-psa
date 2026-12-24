@extends('layouts.app')

@section('title', 'Vendors')

@section('content')
@php $isAdmin = auth()->user()->isAdmin(); @endphp
<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="section-title mb-0">Vendors</h4>
    @if($isAdmin)
        <a href="{{ route('vendors.create') }}" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg me-1"></i>New vendor</a>
    @endif
</div>

@if($vendors->total() === 0 && $search === '' && $status === 'all')
    <div class="card">
        <div class="card-body text-center py-5">
            <p class="fw-bold mb-3" style="color: var(--primary); font-size: 1.1rem;">No vendors yet</p>
            <p class="text-muted mx-auto mb-3" style="max-width: 56ch;">A vendor is a company you buy from. Vendors and their contacts are kept apart from clients and people, so they never show in client contact lists, billing or reports.</p>
            @if($isAdmin)
                <a href="{{ route('vendors.create') }}" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg me-1"></i>New vendor</a>
            @endif
        </div>
    </div>
@else
    <form method="GET" action="{{ route('vendors.index') }}" class="d-flex flex-wrap gap-2 mb-3">
        <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm" style="width: 280px;"
               placeholder="Search name or what we buy..." aria-label="Search">
        <select name="status" class="form-select form-select-sm" style="width: 160px;" aria-label="Status">
            @foreach(['all' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'] as $value => $label)
                <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <button type="submit" class="btn btn-outline-secondary btn-sm">Filter</button>
    </form>

    @if($vendors->total() === 0)
        <div class="alert alert-info">No vendors match this filter.</div>
    @else
        <div class="card overflow-hidden">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="thead-brand">
                        <tr>
                            <th class="ps-3">Name</th>
                            <th>What we buy</th>
                            <th>Support email</th>
                            <th>Relationship owner</th>
                            <th class="text-end">Contacts</th>
                            <th class="text-end">Tickets</th>
                            <th class="pe-3">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($vendors as $vendor)
                            <tr>
                                <td class="ps-3"><a href="{{ route('vendors.show', $vendor) }}">{{ $vendor->name }}</a></td>
                                <td>{{ $vendor->what_we_buy ?? '-' }}</td>
                                <td>{{ $vendor->support_email ?? '-' }}</td>
                                <td>{{ $vendor->relationshipOwner?->name ?? '-' }}</td>
                                <td class="text-end">{{ $vendor->contacts_count }}</td>
                                <td class="text-end">{{ $vendor->tickets_count }}</td>
                                <td class="pe-3">@include('vendors._status', ['active' => $vendor->is_active])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-3">{{ $vendors->links() }}</div>
    @endif
@endif
@endsection
