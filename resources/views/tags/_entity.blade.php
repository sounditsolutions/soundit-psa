{{-- Tags row on a person, client or asset page: the record's pills and the "Edit tags" picker.
     The picker (button and form) renders only for the roles that may set tags (Admin and Tech,
     EntityTagSyncRequest::SYNC_ROLES); every other role sees the pills only.
     Expects: $entity (Person|Client|Asset), $syncRoute (route name, e.g. 'people.tags.sync'), $noun ('person'|'client'|'asset').
     The picker is a checklist; Apply posts the whole set (TagService::sync, source 'web').
     It offers only active tags. A retired tag already on the record stays checked, so Apply keeps it
     unless it is unchecked; it cannot be added anew. "Create" (Admin and Tech, TagPolicy create)
     appears when no tag has the typed name, ignoring case, with a counter out of Tag::NAME_MAX.
     No build step: Bootstrap's dropdown plus a few lines of inline script; without script the form
     still posts. --}}
@php
    $entityTags = \App\Support\TagUsage::ordered($entity->tags);
    $linkedIds = $entityTags->pluck('id')->map(fn ($id) => (int) $id)->all();
    $activeVocabulary = \App\Models\Tag::where('is_active', true)->orderBy('name_key')->get();
    $retiredLinked = $entityTags->where('is_active', false)->values();
    $allNameKeys = \App\Models\Tag::pluck('name_key')->all();
    $canCreateTag = auth()->user()?->can('create', \App\Models\Tag::class) ?? false;
    $canSyncTags = auth()->user()?->hasRole(...\App\Http\Requests\EntityTagSyncRequest::SYNC_ROLES) ?? false;
    $pickerId = 'tagPicker-'.$noun.'-'.$entity->getKey();
@endphp
<div class="tag-row mt-2" data-entity-tags>
    <span class="small fw-semibold text-primary me-1">Tags</span>
    @forelse($entityTags as $tag)
        @include('tags._pill', ['tag' => $tag, 'link' => true])
    @empty
        <span class="small text-muted">None</span>
    @endforelse
    @if($canSyncTags)
    <div class="dropdown d-inline-block">
        <button class="btn btn-link btn-sm p-0 ms-1" type="button" id="{{ $pickerId }}-toggle"
                data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-haspopup="true">
            <i class="bi bi-plus-lg me-1"></i>Edit tags
        </button>
        <div class="dropdown-menu tag-picker-menu p-0" aria-labelledby="{{ $pickerId }}-toggle">
            <form method="POST" action="{{ route($syncRoute, $entity) }}" id="{{ $pickerId }}" data-tag-picker
                  data-name-keys='@json($allNameKeys)' data-name-max="{{ \App\Models\Tag::NAME_MAX }}">
                @csrf
                <div class="p-2 pb-1">
                    <input type="text" name="q" class="form-control form-control-sm" maxlength="{{ \App\Models\Tag::NAME_MAX }}"
                           placeholder="{{ $canCreateTag ? 'Search or create a tag' : 'Search tags' }}" aria-label="{{ $canCreateTag ? 'Search or create a tag' : 'Search tags' }}"
                           autocomplete="off" data-tag-search>
                </div>
                <div class="tag-picker-section">Active tags</div>
                @forelse($activeVocabulary as $tag)
                    <div class="form-check" data-tag-option data-name-key="{{ $tag->name_key }}">
                        <input class="form-check-input" type="checkbox" name="tags[]" value="{{ $tag->id }}" id="{{ $pickerId }}-{{ $tag->id }}"
                               @checked(in_array((int) $tag->id, $linkedIds, true))>
                        <label class="form-check-label" for="{{ $pickerId }}-{{ $tag->id }}">@include('tags._pill', ['tag' => $tag])</label>
                    </div>
                @empty
                    <div class="small text-muted px-3 py-1">No tags yet.</div>
                @endforelse
                @if($retiredLinked->isNotEmpty())
                    <div class="tag-picker-section">Retired, on this {{ $noun }}</div>
                    @foreach($retiredLinked as $tag)
                        <div class="form-check" data-tag-option data-name-key="{{ $tag->name_key }}">
                            <input class="form-check-input" type="checkbox" name="tags[]" value="{{ $tag->id }}" id="{{ $pickerId }}-{{ $tag->id }}" checked>
                            <label class="form-check-label" for="{{ $pickerId }}-{{ $tag->id }}">@include('tags._pill', ['tag' => $tag])</label>
                        </div>
                    @endforeach
                    <div class="small text-muted px-3 pb-1">A retired tag stays while checked, and cannot be added again once removed.</div>
                @endif
                @if($canCreateTag)
                    <div class="px-2 pt-1" data-tag-create-row>
                        <button type="submit" name="create" value="1" class="btn btn-link btn-sm p-1 text-start" data-tag-create>
                            <i class="bi bi-plus-lg me-1"></i>Create tag &ldquo;<span data-tag-create-name></span>&rdquo;
                        </button>
                        <span class="small text-muted float-end pt-1" data-tag-counter>0/{{ \App\Models\Tag::NAME_MAX }}</span>
                    </div>
                @endif
                <div class="d-flex justify-content-between align-items-center border-top p-2 mt-1">
                    <span class="small text-muted">Retired tags are not offered.</span>
                    <span class="text-nowrap">
                        <button type="reset" class="btn btn-outline-secondary btn-sm" data-tag-cancel="{{ $pickerId }}-toggle">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                    </span>
                </div>
            </form>
        </div>
    </div>
    @endif
</div>
@if($canSyncTags)
@once
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('form[data-tag-picker]').forEach(function (form) {
        var search = form.querySelector('[data-tag-search]');
        var keys = JSON.parse(form.dataset.nameKeys || '[]');
        var max = parseInt(form.dataset.nameMax, 10);
        var createRow = form.querySelector('[data-tag-create-row]');
        var keyOf = function (s) { return s.replace(/\s+/g, ' ').trim().toLowerCase(); };
        var refresh = function () {
            var typed = search.value.replace(/\s+/g, ' ').trim();
            var key = keyOf(typed);
            form.querySelectorAll('[data-tag-option]').forEach(function (opt) {
                opt.classList.toggle('d-none', key !== '' && opt.dataset.nameKey.indexOf(key) === -1);
            });
            if (createRow) {
                createRow.classList.toggle('d-none', key === '' || keys.indexOf(key) !== -1);
                createRow.querySelector('[data-tag-create-name]').textContent = typed;
                createRow.querySelector('[data-tag-counter]').textContent = typed.length + '/' + max;
            }
        };
        search.addEventListener('input', refresh);
        form.addEventListener('reset', function () { setTimeout(refresh, 0); });
        var cancel = form.querySelector('[data-tag-cancel]');
        if (cancel && window.bootstrap) {
            cancel.addEventListener('click', function () {
                bootstrap.Dropdown.getOrCreateInstance(document.getElementById(cancel.dataset.tagCancel)).hide();
            });
        }
        search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
        refresh();
    });
});
</script>
@endpush
@endonce
@endif
