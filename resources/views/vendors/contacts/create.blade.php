@extends('layouts.app')

@section('title', 'New vendor contact')

@section('content')
<div class="mb-3">
    <a href="{{ route('vendors.show', $vendor) }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to {{ $vendor->name }}</a>
</div>
<div class="mb-3"><h4 class="section-title mb-0">New vendor contact</h4></div>
<div class="card" style="max-width: 860px;">
    <div class="card-body">
        <form method="POST" action="{{ route('vendors.contacts.store', $vendor) }}">
            @include('vendors.contacts._form')
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Add contact</button>
                <a href="{{ route('vendors.show', $vendor) }}" class="btn btn-outline-secondary btn-sm">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
