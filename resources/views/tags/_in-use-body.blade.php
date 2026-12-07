{{-- Body of the "tag in use" notice. Expects: $tag, $counts (TagUsage row with total > 0). --}}
<div class="modal-body" data-tag-in-use>
    <p>@include('tags._pill', ['tag' => $tag]) is on {{ $counts['total'] }} {{ $counts['total'] === 1 ? 'record' : 'records' }}, so it cannot be deleted.</p>
    <table class="table table-sm mb-3 w-auto">
        <tbody>
            <tr><th class="fw-semibold pe-4">People</th><td class="text-end">{{ $counts['person'] }}</td></tr>
            <tr><th class="fw-semibold pe-4">Clients</th><td class="text-end">{{ $counts['client'] }}</td></tr>
            <tr><th class="fw-semibold pe-4">Assets</th><td class="text-end">{{ $counts['asset'] }}</td></tr>
        </tbody>
    </table>
    <p class="small mb-0">
        @if($tag->is_active)
            Retiring keeps the tag on these records and stops new use.
        @else
            This tag is already retired: it stays on these records and cannot be added again.
        @endif
        Only a tag on no record can be deleted.
    </p>
</div>
