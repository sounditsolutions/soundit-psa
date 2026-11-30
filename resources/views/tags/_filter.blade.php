{{-- The ?tag[]= filter, shared by the People, Clients and Assets list filter forms.
     Expects: $part ('control' | 'chips' | 'hidden'), $selectedTagIds (list<int>), $tagCountType ('person'|'client'|'asset').
       control: the "Tags (n)" checklist dropdown; place it INSIDE the list's filter form, so Apply submits
                the other filters with it.
       hidden:  tag[] hidden inputs, for any other form on the page that must keep the tag filter.
       chips:   "Tagged with all of:" chips (each removes its own tag[] value) and "Clear tags" (removes
                every tag[] value and keeps the other filters). Place it outside the form.
     Several tags combine with AND (App\Support\TagFilter). Retired tags are listed, labelled, because
     records still carry them. --}}
@php
    $selectedTagIds = array_values(array_map('intval', $selectedTagIds ?? []));
    $part = $part ?? 'control';
@endphp
@if($part === 'hidden')
    @foreach($selectedTagIds as $selectedTagId)
        <input type="hidden" name="tag[]" value="{{ $selectedTagId }}">
    @endforeach
@elseif($part === 'control')
    @php
        $filterTags = \App\Support\TagUsage::ordered(\App\Models\Tag::orderBy('name_key')->get());
        $filterCounts = \App\Support\TagUsage::counts($filterTags->pluck('id')->map(fn ($id) => (int) $id)->all());
        $filterNoun = ['person' => 'people', 'client' => 'clients', 'asset' => 'assets'][$tagCountType] ?? 'records';
    @endphp
    <div class="dropdown d-inline-block" data-tag-filter>
        <button class="btn {{ $selectedTagIds ? 'btn-primary' : 'btn-outline-secondary' }} dropdown-toggle" type="button"
                data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-haspopup="true">
            <i class="bi bi-hash"></i>Tags @if($selectedTagIds)({{ count($selectedTagIds) }})@endif
        </button>
        <div class="dropdown-menu tag-picker-menu p-0">
            <div class="tag-picker-section">{{ ucfirst($filterNoun) }} with all checked tags</div>
            @forelse($filterTags as $filterTag)
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="tag[]" value="{{ $filterTag->id }}" id="tagFilter-{{ $tagCountType }}-{{ $filterTag->id }}"
                           @checked(in_array((int) $filterTag->id, $selectedTagIds, true))>
                    <label class="form-check-label d-flex justify-content-between gap-2" for="tagFilter-{{ $tagCountType }}-{{ $filterTag->id }}">
                        @include('tags._pill', ['tag' => $filterTag])
                        <span class="small text-muted">{{ $filterCounts[(int) $filterTag->id][$tagCountType] ?? 0 }}</span>
                    </label>
                </div>
            @empty
                <div class="small text-muted px-3 py-2">No tags yet.</div>
            @endforelse
            <div class="d-flex justify-content-between align-items-center border-top p-2 mt-1">
                <span class="small text-muted">Counts are {{ $filterNoun }}.</span>
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            </div>
        </div>
    </div>
@elseif($part === 'chips' && $selectedTagIds)
    @php
        $chipTags = \App\Models\Tag::whereKey($selectedTagIds)->get()->keyBy('id');
        $baseQuery = request()->except('page', 'tag');
        $urlWith = fn (array $ids) => url()->current().(($q = http_build_query(array_merge($baseQuery, $ids ? ['tag' => array_values($ids)] : []))) !== '' ? '?'.$q : '');
    @endphp
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3" data-tag-chips>
        <span class="small fw-semibold text-primary">Tagged with all of:</span>
        @foreach($selectedTagIds as $chipId)
            @php $chipTag = $chipTags[$chipId] ?? null; @endphp
            @if($chipTag)
                <span class="{{ 'tag-pill '.($chipTag->is_active ? 'tag-pill-'.(in_array($chipTag->color, \App\Models\Tag::COLORS, true) ? $chipTag->color : \App\Models\Tag::DEFAULT_COLOR) : 'tag-pill-retired') }}">{{ $chipTag->name }}@unless($chipTag->is_active) <span class="tag-pill-flag">Retired</span>@endunless<a class="tag-pill-x" href="{{ $urlWith(array_diff($selectedTagIds, [$chipId])) }}" aria-label="Remove tag {{ $chipTag->name }}" title="Remove">&times;</a></span>
            @else
                <span class="tag-pill tag-pill-retired">Unknown tag<a class="tag-pill-x" href="{{ $urlWith(array_diff($selectedTagIds, [$chipId])) }}" aria-label="Remove unknown tag" title="Remove">&times;</a></span>
            @endif
        @endforeach
        <a class="small" href="{{ $urlWith([]) }}" data-tag-clear>Clear tags</a>
    </div>
@endif
