@extends('layouts.app')

@section('title', 'Edit vendor')

@section('content')
<div class="mb-3">
    <a href="{{ route('vendors.show', $vendor) }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to {{ $vendor->name }}</a>
</div>
<div class="mb-3"><h4 class="section-title mb-0">Edit vendor</h4></div>
<div class="card" style="max-width: 860px;">
    <div class="card-body">
        <form method="POST" action="{{ route('vendors.update', $vendor) }}">
            @method('PATCH')
            @include('vendors._form')
            @include('vendors._active', ['record' => $vendor, 'help' => 'An inactive vendor stays on its tickets but cannot be linked to new ones.'])
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Save changes</button>
                <a href="{{ route('vendors.show', $vendor) }}" class="btn btn-outline-secondary btn-sm">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
