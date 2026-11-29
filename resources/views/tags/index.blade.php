@extends('layouts.app')

@section('title', 'Tags')

@php
    $canCreateTag = auth()->user()->can('create', \App\Models\Tag::class);
    $colorLabels = ['neutral' => 'Neutral', 'navy' => 'Navy', 'info' => 'Info', 'success' => 'Success', 'warning' => 'Warning', 'danger' => 'Danger'];
@endphp

@section('content')
<div class="row mb-3">
    <div class="col">
        <h4 class="section-title mb-1">Tags</h4>
        <div class="small text-muted">Tags are one shared list for people, clients and assets. Admins rename, retire and delete; Admins and Techs create and assign.</div>
    </div>
</div>

@if($canCreateTag)
<form method="POST" action="{{ route('tags.store') }}" class="row g-2 mb-3" data-tag-create-form>
    @csrf
    <div class="col">
        <input type="text" name="name" class="form-control" maxlength="{{ \App\Models\Tag::NAME_MAX }}" required
               placeholder="New tag name (up to {{ \App\Models\Tag::NAME_MAX }} characters)" aria-label="New tag name" value="{{ old('name') }}">
    </div>
    <div class="col-auto">
        <select name="color" class="form-select" aria-label="Colour">
            @foreach(\App\Models\Tag::COLORS as $color)
                <option value="{{ $color }}" @selected(old('color', \App\Models\Tag::DEFAULT_COLOR) === $color)>{{ $colorLabels[$color] ?? ucfirst($color) }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Create tag</button>
    </div>
</form>
@endif

<form method="GET" action="{{ route('tags.index') }}" class="row g-2 mb-3">
    <div class="col">
        <input type="text" name="q" class="form-control" placeholder="Find a tag" aria-label="Find a tag" value="{{ $search }}">
    </div>
    <div class="col-auto">
        <select name="status" class="form-select" aria-label="Status" onchange="this.form.submit()">
            <option value="all" @selected($status === 'all')>All</option>
            <option value="active" @selected($status === 'active')>Active</option>
            <option value="retired" @selected($status === 'retired')>Retired</option>
        </select>
    </div>
    <div class="col-auto"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-search"></i></button></div>
</form>

@if($tags->isEmpty())
    <div class="alert alert-info">{{ $search !== '' || $status !== 'all' ? 'No tags match your filters.' : 'No tags yet.' }}</div>
@else
<div class="card shadow-sm card-static">
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle">
            <thead class="thead-brand">
                <tr>
                    <th>Tag</th>
                    <th>Status</th>
                    <th class="text-end">People</th>
                    <th class="text-end">Clients</th>
                    <th class="text-end">Assets</th>
                    <th class="text-end">Total</th>
                    <th class="d-none d-md-table-cell">Created by</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($tags as $tag)
                    @php $c = $counts[(int) $tag->id]; @endphp
                    <tr data-tag-row="{{ $tag->id }}">
                        <td>@include('tags._pill', ['tag' => $tag, 'link' => true])</td>
                        <td>
                            @if($tag->is_active)
                                <span class="badge bg-success">Active</span>
                            @else
                                <span class="badge bg-secondary">Retired</span>
                            @endif
                        </td>
                        <td class="text-end">{{ $c['person'] }}</td>
                        <td class="text-end">{{ $c['client'] }}</td>
                        <td class="text-end">{{ $c['asset'] }}</td>
                        <td class="text-end"><a href="{{ route('tags.show', $tag) }}">{{ $c['total'] }}</a></td>
                        <td class="d-none d-md-table-cell small text-muted">{{ $tag->creator?->name ?? '-' }}</td>
                        <td class="text-end text-nowrap">
                            @include('tags._admin-actions', ['tag' => $tag, 'counts' => $c])
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
