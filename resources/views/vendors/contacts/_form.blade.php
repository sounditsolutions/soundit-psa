{{-- Vendor contact form fields. Expects: $vendor, $contact (new or saved). --}}
@csrf
<p class="text-muted small">For {{ $vendor->name }}{{ str_ends_with($vendor->name, '.') ? '' : '.' }} A vendor contact is not a person record: it has no portal login and does not show in client lists.</p>
<div class="row">
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'name', 'label' => 'Name', 'record' => $contact])</div>
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'role', 'label' => 'Role', 'record' => $contact])</div>
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'email', 'label' => 'Email', 'record' => $contact, 'inputmode' => 'email',
        'help' => 'Saved in lower case. One contact per address.'])</div>
    <div class="col-md-6 mb-3">@include('vendors._field', ['name' => 'phone', 'label' => 'Phone', 'record' => $contact])</div>
</div>
