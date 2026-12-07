{{-- One tag pill. Expects: $tag (App\Models\Tag). Optional: $link (bool, default false) links to /tags/{tag}.
     Colour comes from Tag::COLORS; an unknown value falls back to neutral. A retired tag is outlined and
     labelled RETIRED in text, so the state is never colour alone (D-15). --}}
@php
    $pillColor = in_array($tag->color, \App\Models\Tag::COLORS, true) ? $tag->color : \App\Models\Tag::DEFAULT_COLOR;
    $pillClass = 'tag-pill '.($tag->is_active ? 'tag-pill-'.$pillColor : 'tag-pill-retired');
    $pillTag = ($link ?? false) ? 'a' : 'span';
@endphp
<{{ $pillTag }} class="{{ $pillClass }}" data-tag-id="{{ $tag->id }}"@if($pillTag === 'a') href="{{ route('tags.show', $tag) }}"@endif @unless($tag->is_active) title="Retired tag"@endunless>{{ $tag->name }}@unless($tag->is_active) <span class="tag-pill-flag">Retired</span>@endunless</{{ $pillTag }}>
