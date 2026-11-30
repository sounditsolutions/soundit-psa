@extends('layouts.app')

@section('title', 'Clients')

@section('content')
<div class="row mb-3">
    <div class="col d-flex justify-content-between align-items-center">
        <h4 class="section-title mb-0">Clients</h4>
        <a href="{{ route('clients.create') }}" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Client
        </a>
    </div>
</div>

@php $tagIds = $tagIds ?? []; @endphp
<form method="GET" action="{{ route('clients.index') }}" class="mb-3">
    @if($stage !== 'all')<input type="hidden" name="stage" value="{{ $stage }}">@endif
    <div class="row g-2">
        <div class="col">
            <div class="input-group">
                <input type="text" name="search" class="form-control" placeholder="Search by name, phone, or email..."
                       value="{{ $search }}" autofocus>
                <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i></button>
                @if($search || $tagIds)
                    <a href="{{ route('clients.index') }}" class="btn btn-outline-secondary" title="Clear"><i class="bi bi-x-lg"></i></a>
                @endif
            </div>
        </div>
        <div class="col-auto">
            @include('tags._filter', ['part' => 'control', 'selectedTagIds' => $tagIds, 'tagCountType' => 'client'])
        </div>
    </div>
</form>
@include('tags._filter', ['part' => 'chips', 'selectedTagIds' => $tagIds])

<div class="btn-group btn-group-sm mb-3" role="group" aria-label="Filter clients by stage">
    @foreach(['all' => 'All', 'active' => 'Active', 'prospect' => 'Prospects'] as $stageKey => $stageLabel)
        <a href="{{ route('clients.index', array_filter(['stage' => $stageKey, 'search' => $search, 'tag' => $tagIds])) }}"
           class="btn {{ $stage === $stageKey ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $stageLabel }}</a>
    @endforeach
</div>

@if($clients->isEmpty())
    <div class="alert alert-info">
        @if($tagIds)
            No clients match your filters.
        @elseif($search)
            No clients match "{{ $search }}".
        @else
            No clients found.
        @endif
    </div>
@else
    <div class="card shadow-sm card-static">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-brand">
                    <tr>
                        <th>Name</th>
                        <th class="d-none d-md-table-cell">Phone</th>
                        <th class="d-none d-md-table-cell">Email</th>
                        <th class="text-center d-none d-md-table-cell">People</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($clients as $client)
                        <tr>
                            <td>
                                <x-client-badge :client="$client" :size="24" />
                                @if($client->stage === \App\Enums\ClientStage::Prospect)
                                    <span class="badge bg-warning text-dark badge-prospect ms-1">Prospect</span>
                                @endif
                                @if($client->reseller)
                                    <i class="bi bi-arrow-up-right-circle text-info ms-1" title="Reseller: {{ $client->reseller->name }}"></i>
                                @endif
                                @include('tags._pills', ['tags' => $client->tags])

                                {{-- Mobile-only contact/action context: Phone/Email/People columns are
                                     hidden below md, so surface them stacked under the name here. --}}
                                <div class="d-md-none small text-muted mt-1">
                                    @if($client->phone_display)
                                        <div>
                                            <i class="bi bi-telephone me-1"></i>
                                            <a href="#" data-phone="{{ $client->phone }}" class="text-decoration-none dial-link">{{ $client->phone_display }}</a>
                                        </div>
                                    @endif
                                    @if($client->email)
                                        <div class="text-break">
                                            <i class="bi bi-envelope me-1"></i>{{ $client->email }}
                                        </div>
                                    @endif
                                    @if($client->people_count > 0)
                                        <div>
                                            <i class="bi bi-people me-1"></i>{{ $client->people_count }} {{ \Illuminate\Support\Str::plural('contact', $client->people_count) }}
                                        </div>
                                    @endif
                                </div>
                            </td>
                            <td class="d-none d-md-table-cell">
                                @if($client->phone_display)
                                    <a href="#" data-phone="{{ $client->phone }}" class="text-decoration-none dial-link">
                                        {{ $client->phone_display }}
                                    </a>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="d-none d-md-table-cell">{{ $client->email ?? '-' }}</td>
                            <td class="text-center d-none d-md-table-cell">
                                @if($client->people_count > 0)
                                    <span class="badge bg-light text-dark">{{ $client->people_count }}</span>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="text-end">
                                <a href="{{ route('clients.show', $client) }}"
                                   class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-arrow-right"></i>
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">
        {{ $clients->links() }}
    </div>
@endif
@endsection
