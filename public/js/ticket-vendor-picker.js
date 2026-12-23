// The "Link vendor" picker on the ticket page. The highlighted match is the one Link sends.
// Vendor names are free text: they reach the page through textContent only.
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('vendorPicker');
    if (!form) {
        return;
    }
    const openBtn = document.getElementById('vendorPickerOpen');
    const search = document.getElementById('vendorPickerSearch');
    const list = document.getElementById('vendorPickerList');
    // What the picker says when it has no match to offer.
    const notes = {
        none: document.getElementById('vendorPickerNone'),
        linked: document.getElementById('vendorPickerLinked'),
        failed: document.getElementById('vendorPickerFailed'),
    };
    const vendorId = form.elements.vendor_id;
    const linkBtn = form.querySelector('button[type="submit"]');
    let timer = null;
    let latest = 0;

    function select(option) {
        Array.from(list.children).forEach((o) => o.setAttribute('aria-selected', o === option ? 'true' : 'false'));
        vendorId.value = option ? option.dataset.vendorId : '';
        linkBtn.disabled = !option;
        if (option) {
            search.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({ block: 'nearest' });
        } else {
            search.removeAttribute('aria-activedescendant');
        }
    }

    function show(vendors, note) {
        list.replaceChildren(...vendors.map(function (vendor) {
            const option = document.createElement('div');
            const name = document.createElement('strong');
            const buys = document.createElement('span');
            option.id = 'vendorPickerOption' + vendor.id;
            option.className = 'vendor-picker-option';
            option.dataset.vendorId = vendor.id;
            option.setAttribute('role', 'option');
            name.textContent = vendor.name;
            buys.className = 'text-muted';
            buys.textContent = vendor.what_we_buy || '-';
            option.append(name, buys);
            option.addEventListener('click', function () { select(option); });
            return option;
        }));
        list.classList.toggle('d-none', vendors.length === 0);
        search.setAttribute('aria-expanded', vendors.length === 0 ? 'false' : 'true');
        Object.keys(notes).forEach((name) => notes[name].classList.toggle('d-none', name !== note));
        select(list.firstElementChild);
    }

    // Typing drops the old matches at once, so Link can never send a vendor the text no longer names.
    // Only the answer to the latest text is shown.
    function lookUp() {
        const request = ++latest;
        const text = search.value.trim();
        clearTimeout(timer);
        show([], null);
        if (text === '') {
            return;
        }
        timer = setTimeout(function () {
            fetch(form.dataset.optionsUrl + '?q=' + encodeURIComponent(text), { headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status))))
                .then(function (data) {
                    if (request === latest) {
                        show(data.vendors, data.vendors.length ? null : (data.no_match ? 'none' : 'linked'));
                    }
                })
                .catch(function (e) {
                    console.error('Vendor lookup failed', e);
                    if (request === latest) {
                        show([], 'failed');
                    }
                });
        }, 200);
    }

    function toggle(open) {
        form.classList.toggle('d-none', !open);
        openBtn.classList.toggle('d-none', open);
        openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        search.value = '';
        lookUp();
        (open ? search : openBtn).focus();
    }

    openBtn.addEventListener('click', function () { toggle(true); });
    document.getElementById('vendorPickerCancel').addEventListener('click', function () { toggle(false); });
    search.addEventListener('input', lookUp);
    search.addEventListener('keydown', function (e) {
        const options = Array.from(list.children);
        const at = options.findIndex((o) => o.getAttribute('aria-selected') === 'true');
        if (e.key === 'Escape') {
            toggle(false);
        } else if (options.length && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
            e.preventDefault();
            select(options[(at + (e.key === 'ArrowDown' ? 1 : options.length - 1)) % options.length]);
        }
    });
    form.addEventListener('submit', function (e) {
        if (vendorId.value === '') {
            e.preventDefault();
        }
    });
});
