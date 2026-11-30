@extends('layouts.app')

@section('title', 'Tag: '.$tag->name)

{{-- /tags/{tag}: the records carrying one tag, grouped as People, Clients and Assets, each card with its
     count and a link to that list pre-filtered with this tag. Admin controls are rendered only when
     TagPolicy allows them (a Tech sees none). --}}
@section('content')
@php $c = \App\Support\TagUsage::forTag($tag); @endphp
<div class="row mb-3">
    <div class="col">
        <a href="{{ route('tags.index') }}" class="text-decoration-none text-muted"><i class="bi bi-arrow-left me-1"></i>Back to Tags</a>
    </div>
</div>

<div class="row mb-4">
    <div class="col d-flex flex-column flex-md-row justify-content-between align-items-start gap-2">
        <div>
            <h4 class="section-title mb-1">Tag: @include('tags._pill', ['tag' => $tag])</h4>
            <div class="small text-muted">
                Used on {{ $c['total'] }} {{ $c['total'] === 1 ? 'record' : 'records' }}:
                {{ $c['person'] }} {{ $c['person'] === 1 ? 'person' : 'people' }},
                {{ $c['client'] }} {{ $c['client'] === 1 ? 'client' : 'clients' }},
                {{ $c['asset'] }} {{ $c['asset'] === 1 ? 'asset' : 'assets' }}.
                @if($tag->creator) Created by {{ $tag->creator->name }}. @endif
            </div>
        </div>
        <div class="text-nowrap">
            @include('tags._admin-actions', ['tag' => $tag, 'counts' => $c])
        </div>
    </div>
</div>

<div class="card shadow-sm card-static mb-4" data-tag-group="people">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person me-2"></i>People ({{ $people->total() }})</span>
        <a class="small text-white" href="{{ route('people.index', ['tag' => [$tag->id], 'status' => 'all']) }}">Open in People list <i class="bi bi-arrow-right"></i></a>
    </div>
    @if($people->isEmpty())
        <div class="card-body text-muted">No people carry this tag.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-brand"><tr><th>Name</th><th>Email</th><th>Client</th></tr></thead>
                <tbody>
                    @foreach($people as $person)
                        <tr>
                            <td><a href="{{ route('people.show', $person) }}">{{ $person->fullName }}</a>@unless($person->is_active) <span class="badge bg-secondary ms-1">Inactive</span>@endunless</td>
                            <td>{{ $person->email ?: '-' }}</td>
                            <td><x-client-badge :client="$person->client" fallback="-" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($people->hasPages())<div class="card-body py-2">{{ $people->links() }}</div>@endif
    @endif
</div>

<div class="card shadow-sm card-static mb-4" data-tag-group="clients">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-building me-2"></i>Clients ({{ $clients->total() }})</span>
        <a class="small text-white" href="{{ route('clients.index', ['tag' => [$tag->id]]) }}">Open in Clients list <i class="bi bi-arrow-right"></i></a>
    </div>
    @if($clients->isEmpty())
        <div class="card-body text-muted">No clients carry this tag.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-brand"><tr><th>Name</th><th>Stage</th><th class="text-end">People</th></tr></thead>
                <tbody>
                    @foreach($clients as $client)
                        <tr>
                            <td><a href="{{ route('clients.show', $client) }}">{{ $client->name }}</a>@unless($client->is_active) <span class="badge bg-secondary ms-1">Inactive</span>@endunless</td>
                            <td>{{ $client->stage?->label() ?? '-' }}</td>
                            <td class="text-end">{{ $client->people_count }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($clients->hasPages())<div class="card-body py-2">{{ $clients->links() }}</div>@endif
    @endif
</div>

<div class="card shadow-sm card-static mb-4" data-tag-group="assets">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-pc-display me-2"></i>Assets ({{ $assets->total() }})</span>
        <a class="small text-white" href="{{ route('assets.index', ['tag' => [$tag->id], 'show_inactive' => 1]) }}">Open in Assets list <i class="bi bi-arrow-right"></i></a>
    </div>
    @if($assets->isEmpty())
        <div class="card-body text-muted">No assets carry this tag.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-brand"><tr><th>Name</th><th>Type</th><th>Client</th></tr></thead>
                <tbody>
                    @foreach($assets as $asset)
                        <tr>
                            <td><a href="{{ route('assets.show', $asset) }}">{{ $asset->hostname ?: $asset->name }}</a>@unless($asset->is_active) <span class="badge bg-secondary ms-1">Inactive</span>@endunless</td>
                            <td>{{ $asset->asset_type ?: '-' }}</td>
                            <td><x-client-badge :client="$asset->client" fallback="-" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($assets->hasPages())<div class="card-body py-2">{{ $assets->links() }}</div>@endif
    @endif
</div>
@endsection
