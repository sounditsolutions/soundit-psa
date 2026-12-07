{{-- A record's tag pills in a list row. Expects: $tags (iterable of Tag). Optional: $limit (int, default 3).
     Active tags come first, then retired ones (TagUsage::ordered), so a retired tag never hides an active
     one behind +N. The +N element's title lists the hidden names. --}}
@php
    $orderedTags = \App\Support\TagUsage::ordered($tags);
    $limit = $limit ?? 3;
    $shownTags = $orderedTags->take($limit);
    $hiddenTags = $orderedTags->slice($limit);
@endphp
@if($orderedTags->isNotEmpty())
<div class="tag-row mt-1">
    @foreach($shownTags as $tag)
        @include('tags._pill', ['tag' => $tag])
    @endforeach
    @if($hiddenTags->isNotEmpty())
        <span class="tag-more" title="{{ $hiddenTags->map(fn ($t) => $t->is_active ? $t->name : $t->name.' (retired)')->implode(', ') }}" aria-label="{{ $hiddenTags->count() }} more: {{ $hiddenTags->map(fn ($t) => $t->is_active ? $t->name : $t->name.' (retired)')->implode(', ') }}">+{{ $hiddenTags->count() }}</span>
    @endif
</div>
@endif
