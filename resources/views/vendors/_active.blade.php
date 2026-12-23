{{-- The Active checkbox of an edit form. Expects: $record. Optional: $help. The hidden 0 is sent when it is unticked.
     is_active_was is the saved value when the form was opened: when the box still matches it, the save leaves Active alone. --}}
@php $isOn = fn ($value) => in_array($value, [true, 1, '1'], true); @endphp
<div class="mb-3">
    <div class="form-check">
        <input type="hidden" name="is_active_was" value="{{ $isOn(old('is_active_was', $record->is_active)) ? '1' : '0' }}">
        <input type="hidden" name="is_active" value="0">
        <input type="checkbox" name="is_active" value="1" id="is_active" class="form-check-input @error('is_active') is-invalid @enderror"
               @checked($isOn(old('is_active', $record->is_active)))>
        <label class="form-check-label" for="is_active">Active</label>
        @error('is_active')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    @isset($help)<div class="form-text">{{ $help }}</div>@endisset
</div>
