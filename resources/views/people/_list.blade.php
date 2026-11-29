{{-- Reusable people list partial.
     Expects: $people, $clients, $search, $clientId, $personType
     Optional: $listRoute (string, default 'people.index'), $prefilter (array, default [])
               $columns (array, default null = all columns), $showFilters (bool, default true),
               $showBulkActions (bool, default true)
               $status ('active'|'inactive'|'all', default 'active')
               $tagIds (list<int>, default []): the ?tag[]= filter (AND), see tags/_filter
     Column keys: checkbox, name, email, phone, mobile, client
--}}
@php
    $status = $status ?? 'active';
    $tagIds = $tagIds ?? [];
    $listRoute = $listRoute ?? 'people.index';
    $prefilter = $prefilter ?? [];
    $showFilters = $showFilters ?? true;
    $showBulkActions = $showBulkActions ?? true;
    $columns = $columns ?? null; // null = show all columns
    // On a Client's page the sidebar Details card renders its own "Email" row (the
    // Client's address) beside this list, so an unqualified "Email" column here is
    // what made a Person's email look like the Client's. Qualify the label in that
    // context only. Without that prefilter -- people.index today, and any future
    // caller that lists people across Clients -- no labelled Client email field
    // renders in the page body, so the plain label is unambiguous and stays. Both
    // branches, and that body claim, are pinned by
    // tests/Feature/Clients/ClientPersonEmailLabelTest.php. Keyed on the same
    // prefilter the Client column is keyed on below.
    $emailLabel = isset($prefilter['client_id']) ? 'Person email' : 'Email';
@endphp

@if($showFilters)
<form method="GET" action="{{ route($listRoute, $prefilter) }}" class="mb-3">
    <div class="row g-2">
        <div class="col">
            <div class="input-group">
                <input type="text" name="search" class="form-control" placeholder="Search by name, email, or phone..."
                       value="{{ $search }}" autofocus>
                <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i></button>
                @if($search || $clientId || $personType || $status !== 'active' || $tagIds)
                    <a href="{{ route($listRoute, $prefilter) }}" class="btn btn-outline-secondary" title="Clear"><i class="bi bi-x-lg"></i></a>
                @endif
            </div>
        </div>
        @unless(isset($prefilter['client_id']))
        <div class="col-auto" style="min-width: 200px;">
            <select name="client_id" class="form-select" onchange="this.form.submit()">
                <option value="">All clients</option>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" {{ $clientId == $c->id ? 'selected' : '' }}>{{ $c->name }}</option>
                @endforeach
            </select>
        </div>
        @endunless
        <div class="col-auto" style="min-width: 160px;">
            <select name="person_type" class="form-select" onchange="this.form.submit()">
                <option value="">All types</option>
                @foreach(\App\Enums\PersonType::cases() as $type)
                    <option value="{{ $type->value }}" {{ $personType === $type->value ? 'selected' : '' }}>{{ $type->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-auto">
            @include('tags._filter', ['part' => 'control', 'selectedTagIds' => $tagIds, 'tagCountType' => 'person'])
        </div>
        <div class="col-auto">
            <select name="status" class="form-select" aria-label="Status" onchange="this.form.submit()">
                <option value="active" {{ $status === 'active' ? 'selected' : '' }}>Active</option>
                <option value="inactive" {{ $status === 'inactive' ? 'selected' : '' }}>Inactive</option>
                <option value="all" {{ $status === 'all' ? 'selected' : '' }}>All</option>
            </select>
        </div>
    </div>
</form>
@include('tags._filter', ['part' => 'chips', 'selectedTagIds' => $tagIds])
@endif

@if($people->isEmpty())
    <div class="alert alert-info">
        @if($search || $clientId || $personType || $status !== 'active' || $tagIds)
            No contacts match your filters.
        @else
            No contacts found.
        @endif
    </div>
@else
    @if($showBulkActions)
    <form method="POST" action="{{ route('people.bulk-type') }}" id="bulkTypeForm">
        @csrf
    @endif
        <div class="card shadow-sm card-static">
            {{-- Desktop: full table (hidden below md so columns do not clip — psa-4nmp) --}}
            <div class="table-responsive d-none d-md-block">
                <table class="table table-hover mb-0">
                    <thead class="thead-brand">
                        <tr>
                            @if($showBulkActions && (!$columns || in_array('checkbox', $columns)))
                            <th style="width: 36px;">
                                <input class="form-check-input" type="checkbox" id="selectAll" title="Select all">
                            </th>
                            @endif
                            @if(!$columns || in_array('name', $columns))
                            <th>Name</th>
                            @endif
                            @if(!$columns || in_array('email', $columns))
                            <th>{{ $emailLabel }}</th>
                            @endif
                            @if(!$columns || in_array('phone', $columns))
                            <th>Phone</th>
                            @endif
                            @if(!$columns || in_array('mobile', $columns))
                            <th>Mobile</th>
                            @endif
                            @if((!$columns || in_array('client', $columns)) && !isset($prefilter['client_id']))
                            <th>Client</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($people as $person)
                            <tr>
                                @if($showBulkActions && (!$columns || in_array('checkbox', $columns)))
                                <td>
                                    @if($person->is_active)
                                    <input class="form-check-input bulk-check" type="checkbox" name="person_ids[]" value="{{ $person->id }}">
                                    @endif
                                </td>
                                @endif
                                @if(!$columns || in_array('name', $columns))
                                <td>
                                    <x-person-badge :person="$person" :size="24" />
                                    @if(!$person->is_active)
                                        <span class="badge bg-secondary ms-1">Inactive</span>
                                    @endif
                                    @if($person->is_primary)
                                        <span class="badge bg-warning text-dark ms-1">Primary</span>
                                    @endif
                                    @if($person->person_type !== \App\Enums\PersonType::User)
                                        <span class="badge bg-secondary ms-1" title="{{ $person->person_type->label() }}">
                                            <i class="{{ $person->person_type->icon() }} me-1"></i>{{ $person->person_type->label() }}
                                        </span>
                                    @endif
                                    @include('tags._pills', ['tags' => $person->tags])
                                </td>
                                @endif
                                @if(!$columns || in_array('email', $columns))
                                <td>
                                    @if($person->email)
                                        <a href="mailto:{{ $person->email }}">{{ $person->email }}</a>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                @endif
                                @if(!$columns || in_array('phone', $columns))
                                <td>
                                    @if($person->phone_display)
                                        <a href="#" data-phone="{{ $person->phone }}" class="text-decoration-none dial-link">
                                            {{ $person->phone_display }}
                                        </a>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                @endif
                                @if(!$columns || in_array('mobile', $columns))
                                <td>
                                    @if($person->mobile_display)
                                        <a href="#" data-phone="{{ $person->mobile }}" class="text-decoration-none dial-link">
                                            {{ $person->mobile_display }}
                                        </a>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </td>
                                @endif
                                @if((!$columns || in_array('client', $columns)) && !isset($prefilter['client_id']))
                                <td><x-client-badge :client="$person->client" fallback="-" /></td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{-- Mobile: stacked rows below md so Phone/Mobile do not clip off-screen (psa-4nmp).
                 Bulk-select is desktop-only, mirroring tickets/_list. --}}
            <div class="d-md-none">
                @foreach($people as $person)
                    <div class="data-row">
                        <div class="fw-semibold mb-1">
                            <x-person-badge :person="$person" :size="24" />
                            @if(!$person->is_active)
                                <span class="badge bg-secondary ms-1">Inactive</span>
                            @endif
                            @if($person->is_primary)
                                <span class="badge bg-warning text-dark ms-1">Primary</span>
                            @endif
                            @if($person->person_type !== \App\Enums\PersonType::User)
                                <span class="badge bg-secondary ms-1" title="{{ $person->person_type->label() }}">
                                    <i class="{{ $person->person_type->icon() }} me-1"></i>{{ $person->person_type->label() }}
                                </span>
                            @endif
                            @include('tags._pills', ['tags' => $person->tags])
                        </div>
                        <div class="d-flex justify-content-between gap-3 small py-1">
                            <span class="data-label">{{ $emailLabel }}</span>
                            @if($person->email)
                                <a href="mailto:{{ $person->email }}" class="text-break text-end">{{ $person->email }}</a>
                            @else
                                <span class="text-muted text-end">-</span>
                            @endif
                        </div>
                        <div class="d-flex justify-content-between gap-3 small py-1">
                            <span class="data-label">Phone</span>
                            @if($person->phone_display)
                                <a href="#" data-phone="{{ $person->phone }}" class="text-decoration-none dial-link text-end">{{ $person->phone_display }}</a>
                            @else
                                <span class="text-muted text-end">-</span>
                            @endif
                        </div>
                        <div class="d-flex justify-content-between gap-3 small py-1">
                            <span class="data-label">Mobile</span>
                            @if($person->mobile_display)
                                <a href="#" data-phone="{{ $person->mobile }}" class="text-decoration-none dial-link text-end">{{ $person->mobile_display }}</a>
                            @else
                                <span class="text-muted text-end">-</span>
                            @endif
                        </div>
                        @unless(isset($prefilter['client_id']))
                            <div class="d-flex justify-content-between gap-3 small py-1">
                                <span class="data-label">Client</span>
                                <span class="text-end"><x-client-badge :client="$person->client" fallback="-" /></span>
                            </div>
                        @endunless
                    </div>
                @endforeach
            </div>
        </div>

        @if($showBulkActions)
        {{-- Bulk action bar --}}
        <div class="card shadow-sm mt-2 d-none" id="bulkBar">
            <div class="card-body py-2 d-flex align-items-center gap-2">
                <span class="text-muted small"><span id="selectedCount">0</span> selected</span>
                <select name="person_type" class="form-select form-select-sm" style="width: auto;" id="bulkTypeSelect">
                    @foreach(\App\Enums\PersonType::cases() as $type)
                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-check-lg me-1"></i>Set Type
                </button>
            </div>
        </div>
    </form>
    @endif

    <div class="mt-3">
        {{ $people->links() }}
    </div>
@endif

<script>
@if($showBulkActions)
document.addEventListener('DOMContentLoaded', function() {
    const selectAll = document.getElementById('selectAll');
    const checks = document.querySelectorAll('.bulk-check');
    const bulkBar = document.getElementById('bulkBar');
    const countEl = document.getElementById('selectedCount');

    function updateBar() {
        const checked = document.querySelectorAll('.bulk-check:checked').length;
        countEl.textContent = checked;
        bulkBar.classList.toggle('d-none', checked === 0);
    }

    if (selectAll) {
        selectAll.addEventListener('change', function() {
            checks.forEach(c => c.checked = this.checked);
            updateBar();
        });
    }

    checks.forEach(c => c.addEventListener('change', updateBar));
});
@endif
</script>
