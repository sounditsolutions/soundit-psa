{{-- Vendor form fields. Expects: $vendor (new or saved), $users (staff to choose the owner from). --}}
@csrf
<div class="mb-3">@include('vendors._field', ['name' => 'name', 'label' => 'Name', 'record' => $vendor])</div>
<div class="mb-3">@include('vendors._field', ['name' => 'what_we_buy', 'label' => 'What we buy', 'record' => $vendor])</div>
<div class="row">
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'support_email', 'label' => 'Support email', 'record' => $vendor, 'inputmode' => 'email',
        'help' => new \Illuminate\Support\HtmlString('Optional. Saved in lower case. Cannot be an address held by an active person, a staff user, or another vendor or its contacts. Unaccented English letters, digits and ordinary keyboard symbols only, and no domain part starting with <span class="text-nowrap">xn--</span>.')])</div>
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'support_portal_url', 'label' => 'Support portal', 'record' => $vendor, 'inputmode' => 'url',
        'help' => 'Starts with http:// or https://'])</div>
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'account_number', 'label' => 'Account number', 'record' => $vendor,
        'help' => 'Account or partner number.'])</div>
    <div class="col-md-6 mb-3">
        @php $ownerId = old('relationship_owner_id', $vendor->relationship_owner_id); @endphp
        <label for="relationship_owner_id" class="form-label">Relationship owner</label>
        <select name="relationship_owner_id" id="relationship_owner_id" class="form-select @error('relationship_owner_id') is-invalid @enderror">
            <option value="">None</option>
            @foreach($users as $user)
                <option value="{{ $user->id }}" @selected(is_scalar($ownerId) && (string) $ownerId === (string) $user->id)>{{ $user->name }}</option>
            @endforeach
        </select>
        @error('relationship_owner_id')
            <div class="invalid-feedback">{{ $message }}</div>
        @else
            <div class="form-text">The staff member who holds this relationship.</div>
        @enderror
    </div>
</div>
<div class="mb-3">
    @php $notes = old('notes', $vendor->notes); @endphp
    <label for="notes" class="form-label">Notes</label>
    <textarea name="notes" id="notes" rows="4" class="form-control @error('notes') is-invalid @enderror">{{ is_scalar($notes) ? $notes : '' }}</textarea>
    @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
    <div class="form-text">No passwords or keys here.</div>
</div>
