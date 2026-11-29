{{-- Admin-only tag controls: Rename, Colour, Retire/Reactivate, Delete. Expects: $tag, $counts (TagUsage row).
     Each control is rendered only when TagPolicy allows it, so a Tech sees none of them (not merely disabled).
     Delete: a tag still in use opens a modal with its per-type counts that offers only "Retire instead" and
     Cancel. At zero links the modal asks for the tag name to be typed. The server enforces both (409). --}}
@php
    $colorLabels = ['neutral' => 'Neutral', 'navy' => 'Navy', 'info' => 'Info', 'success' => 'Success', 'warning' => 'Warning', 'danger' => 'Danger'];
    $mid = 'tag-'.$tag->id;
@endphp
@can('rename', $tag)
    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#{{ $mid }}-rename" data-tag-action="rename">Rename</button>
@endcan
@if($tag->is_active)
    @can('retire', $tag)
        <form method="POST" action="{{ route('tags.retire', $tag) }}" class="d-inline">
            @csrf
            <button type="submit" class="btn btn-outline-secondary btn-sm" data-tag-action="retire">Retire</button>
        </form>
    @endcan
@else
    @can('reactivate', $tag)
        <form method="POST" action="{{ route('tags.reactivate', $tag) }}" class="d-inline">
            @csrf
            <button type="submit" class="btn btn-outline-secondary btn-sm" data-tag-action="reactivate">Reactivate</button>
        </form>
    @endcan
@endif
@can('delete', $tag)
    <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#{{ $mid }}-delete" data-tag-action="delete">Delete</button>
@endcan

@can('rename', $tag)
<div class="modal fade text-start" id="{{ $mid }}-rename" tabindex="-1" aria-labelledby="{{ $mid }}-rename-title" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="{{ $mid }}-rename-title">Rename or recolour tag</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST" action="{{ route('tags.rename', $tag) }}" class="mb-3">
                    @csrf
                    @method('PATCH')
                    <label class="form-label" for="{{ $mid }}-name">Name</label>
                    <div class="input-group">
                        <input type="text" name="name" id="{{ $mid }}-name" class="form-control" maxlength="{{ \App\Models\Tag::NAME_MAX }}" required value="{{ $tag->name }}">
                        <button type="submit" class="btn btn-primary">Rename</button>
                    </div>
                    <div class="form-text">Every record keeps this tag; only the name changes. Names ignore case, so a name another tag has is refused.</div>
                </form>
                @can('recolour', $tag)
                <form method="POST" action="{{ route('tags.recolour', $tag) }}">
                    @csrf
                    @method('PATCH')
                    <label class="form-label" for="{{ $mid }}-color">Colour</label>
                    <div class="input-group">
                        <select name="color" id="{{ $mid }}-color" class="form-select">
                            @foreach(\App\Models\Tag::COLORS as $color)
                                <option value="{{ $color }}" @selected($tag->color === $color)>{{ $colorLabels[$color] ?? ucfirst($color) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-outline-primary">Change colour</button>
                    </div>
                </form>
                @endcan
            </div>
        </div>
    </div>
</div>
@endcan

@can('delete', $tag)
<div class="modal fade text-start" id="{{ $mid }}-delete" tabindex="-1" aria-labelledby="{{ $mid }}-delete-title" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="{{ $mid }}-delete-title">{{ $counts['total'] > 0 ? 'Tag in use' : 'Delete tag' }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            @if($counts['total'] > 0)
                @include('tags._in-use-body', ['tag' => $tag, 'counts' => $counts])
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    @if($tag->is_active)
                        @can('retire', $tag)
                        <form method="POST" action="{{ route('tags.retire', $tag) }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-primary" data-tag-action="retire-instead">Retire instead</button>
                        </form>
                        @endcan
                    @endif
                </div>
            @else
                <form method="POST" action="{{ route('tags.destroy', $tag) }}">
                    @csrf
                    @method('DELETE')
                    <div class="modal-body">
                        <p>Delete @include('tags._pill', ['tag' => $tag]) for good? No record carries it. This cannot be undone.</p>
                        <label class="form-label" for="{{ $mid }}-confirm">Type the tag name to confirm</label>
                        <input type="text" name="confirm_name" id="{{ $mid }}-confirm" class="form-control" placeholder="{{ $tag->name }}" autocomplete="off" required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete tag</button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
@endcan
