{{-- Shown to a non-admin in place of a form only an administrator may save.
     `test` keeps the card's Test Connection button; `result` adds the box its answer goes in. --}}
<div class="mb-2" data-admin-only>
    <p class="text-muted small mb-2">An administrator sets this.</p>
    @isset($test)
        <button type="button" class="btn btn-outline-secondary btn-sm" id="test-{{ $test }}-btn" onclick="testConnection('{{ $test }}')">
            <i class="bi bi-plug me-1"></i>Test Connection
        </button>
        @if($result ?? false)
            <div id="test-result-{{ $test }}" class="mt-2" style="display: none;"></div>
        @endif
    @endisset
</div>
