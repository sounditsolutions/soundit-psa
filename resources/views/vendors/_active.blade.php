{{-- The Active checkbox of an edit form. Expects: $record. Optional: $help. The hidden 0 is sent when it is unticked. --}}
<div class="mb-3">
    <div class="form-check">
        <input type="hidden" name="is_active" value="0">
        <input type="checkbox" name="is_active" value="1" id="is_active" class="form-check-input @error('is_active') is-invalid @enderror"
               @checked(in_array(old('is_active', $record->is_active), [true, 1, '1'], true))>
        <label class="form-check-label" for="is_active">Active</label>
        @error('is_active')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    @isset($help)<div class="form-text">{{ $help }}</div>@endisset
</div>
