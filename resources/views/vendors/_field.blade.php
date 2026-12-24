{{-- One text field of a vendor or contact form. Expects: $name, $label, $record. Optional: $help, $inputmode.
     A refusal takes the place of the help text. The typed value is kept, also when it was cleared.
     Every input is type="text": type="email" can rewrite an accented domain before it is sent, and
     VendorService would then judge an address that was not typed. Laravel still trims the value. --}}
@php $value = old($name, $record->$name); @endphp
<label for="{{ $name }}" class="form-label">{{ $label }}</label>
<input type="text" name="{{ $name }}" id="{{ $name }}" class="form-control @error($name) is-invalid @enderror"
       value="{{ is_scalar($value) ? $value : '' }}" autocomplete="off" @isset($inputmode) inputmode="{{ $inputmode }}" @endisset
       @if($errors->has($name) || isset($help)) aria-describedby="{{ $name }}-text" @endif>
@error($name)
    <div class="invalid-feedback" id="{{ $name }}-text">{{ $message }}</div>
@else
    @isset($help)<div class="form-text" id="{{ $name }}-text">{{ $help }}</div>@endisset
@enderror
