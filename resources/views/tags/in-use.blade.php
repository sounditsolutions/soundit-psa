@extends('layouts.app')

@section('title', 'Tag in use')

{{-- The 409 page for a delete of a tag that is still linked (non-script fallback of the in-use modal). --}}
@section('content')
<div class="row mb-3">
    <div class="col">
        <a href="{{ route('tags.index') }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to Tags</a>
    </div>
</div>
<div class="card shadow-sm card-static" style="max-width: 560px;">
    <div class="card-header"><i class="bi bi-exclamation-triangle me-2"></i>Tag in use</div>
    @include('tags._in-use-body', ['tag' => $tag, 'counts' => $counts])
    <div class="card-footer bg-white d-flex justify-content-end gap-2">
        <a href="{{ route('tags.index') }}" class="btn btn-outline-secondary">Cancel</a>
        @if($tag->is_active)
            @can('retire', $tag)
            <form method="POST" action="{{ route('tags.retire', $tag) }}" class="d-inline">
                @csrf
                <button type="submit" class="btn btn-primary">Retire instead</button>
            </form>
            @endcan
        @endif
    </div>
</div>
@endsection
