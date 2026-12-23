@extends('layouts.app')

@section('title', 'New vendor')

@section('content')
<div class="mb-3">
    <a href="{{ route('vendors.index') }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to Vendors</a>
</div>
<div class="mb-3"><h4 class="section-title mb-0">New vendor</h4></div>
<div class="card" style="max-width: 860px;">
    <div class="card-body">
        <form method="POST" action="{{ route('vendors.store') }}">
            @include('vendors._form')
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm">Create vendor</button>
                <a href="{{ route('vendors.index') }}" class="btn btn-outline-secondary btn-sm">Cancel</a>
            </div>
        </form>
    </div>
</div>
@endsection
