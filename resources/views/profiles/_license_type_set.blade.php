{{--
    One licence-type SET on a server-rendered profile line (card peem3qD2, PR3):
    a select per member, each posting lines[i][field][], plus "Add type".
    Billing sums purchased licence quantity across the set. The form posts the
    whole set on every save, so update()'s delete-and-recreate carries it.

    Expects: $index (line index), $field (license_type_ids,
    usage_license_type_ids or base_license_type_ids), $selected (array of ids,
    [] for none), $placeholder, $licenseTypes, $withVendor (bool), and
    optionally $extraTypes (id => name) for members not in $licenseTypes (an
    inactive type kept in a set), so a save never drops them.
--}}
@php
    $members = $selected !== [] ? array_values($selected) : [null];
    $known = $licenseTypes->pluck('id')->map(fn ($id) => (int) $id)->all();
    $extraTypes = $extraTypes ?? [];
@endphp
<div class="license-type-set" data-set-field="{{ $field }}">
    @foreach($members as $k => $memberId)
        <div class="d-flex gap-1 mb-1 license-type-set-member">
            <select class="form-select form-select-sm" name="lines[{{ $index }}][{{ $field }}][]" aria-label="License type {{ $k + 1 }}">
                <option value="">{{ $placeholder }}</option>
                @foreach($licenseTypes as $lt)
                    <option value="{{ $lt->id }}" {{ (int) $memberId === (int) $lt->id ? 'selected' : '' }}>{{ $lt->name }}@if($withVendor) ({{ $lt->vendor }})@endif</option>
                @endforeach
                @if($memberId !== null && ! in_array((int) $memberId, $known, true))
                    <option value="{{ $memberId }}" selected>{{ $extraTypes[(int) $memberId] ?? '#'.$memberId }} (inactive)</option>
                @endif
            </select>
            @if($k > 0)
                <button type="button" class="btn btn-outline-danger btn-sm" onclick="removeLicenseTypeFromSet(this)" aria-label="Remove this license type">
                    <i class="bi bi-x-lg"></i>
                </button>
            @endif
        </div>
    @endforeach
    <button type="button" class="btn btn-link btn-sm p-0 add-license-type-btn" onclick="addLicenseTypeToSet(this)">
        <i class="bi bi-plus-lg me-1"></i>Add type
    </button>
</div>
