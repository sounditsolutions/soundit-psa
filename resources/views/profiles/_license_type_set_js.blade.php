{{--
    Behaviour for profiles/_license_type_set (card peem3qD2, PR3), shared by
    profiles/create and profiles/show so the two screens cannot drift.

    licenseTypeSetHtml(i, field, placeholder) is the markup for a line added
    client-side: one empty select, filled afterwards from the data island by
    fillSelectOptions (labels never reach an HTML or JS parser as source).
    "Add type" clones the set's first select, options and all, with nothing
    selected, so no label is ever spliced into markup here either.
--}}
<script>
function licenseTypeSetHtml(i, field, placeholder) {
    // The placeholder floor is spelled out as static markup (a developer
    // constant), never spliced, so a fillSelectOptions failure still leaves a
    // labelled empty select. Each spelling matches its fillSelectOptions call.
    const floor = placeholder === '(none — use 1)'
        ? `<option value="">(none — use 1)</option>`
        : `<option value="">Select...</option>`;
    return `<div class="license-type-set" data-set-field="${field}">
        <div class="d-flex gap-1 mb-1 license-type-set-member">
            <select class="form-select form-select-sm" name="lines[${i}][${field}][]" aria-label="License type 1">
                ${floor}
            </select>
        </div>
        <button type="button" class="btn btn-link btn-sm p-0 add-license-type-btn" onclick="addLicenseTypeToSet(this)">
            <i class="bi bi-plus-lg me-1"></i>Add type
        </button>
    </div>`;
}

function addLicenseTypeToSet(btn) {
    const set = btn.closest('.license-type-set');
    const first = set.querySelector('select');
    if (!first) return;

    const row = document.createElement('div');
    row.className = 'd-flex gap-1 mb-1 license-type-set-member';

    const select = first.cloneNode(true);
    for (const option of select.options) {
        option.removeAttribute('selected');
    }
    select.selectedIndex = 0;
    select.setAttribute('aria-label', 'License type ' + (set.querySelectorAll('select').length + 1));

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-outline-danger btn-sm';
    remove.setAttribute('aria-label', 'Remove this license type');
    remove.setAttribute('onclick', 'removeLicenseTypeFromSet(this)');
    const icon = document.createElement('i');
    icon.className = 'bi bi-x-lg';
    remove.appendChild(icon);

    row.append(select, remove);
    btn.before(row);
    select.focus();
}

function removeLicenseTypeFromSet(btn) {
    btn.closest('.license-type-set-member').remove();
}
</script>
