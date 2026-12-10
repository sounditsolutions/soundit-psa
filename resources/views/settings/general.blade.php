@extends('layouts.app')

@section('title', 'General Settings')

@section('content')
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <h2 class="section-title">General Settings</h2>

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="card card-static shadow-sm">
            <div class="card-header">
                <i class="bi bi-globe me-2"></i>Display Timezone
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    All timestamps in the app will display in this timezone. The database always stores dates in UTC.
                </p>

                <form method="POST" action="{{ route('settings.general.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="app_timezone" class="form-label">Timezone</label>
                        <select class="form-select @error('app_timezone') is-invalid @enderror"
                                id="app_timezone"
                                name="app_timezone"
                                required>
                            @php
                                $groups = [
                                    'Americas' => [
                                        'America/New_York'       => 'Eastern Time — New York',
                                        'America/Chicago'        => 'Central Time — Chicago',
                                        'America/Denver'         => 'Mountain Time — Denver',
                                        'America/Phoenix'        => 'Mountain Time — Phoenix (no DST)',
                                        'America/Los_Angeles'    => 'Pacific Time — Los Angeles',
                                        'America/Anchorage'      => 'Alaska Time — Anchorage',
                                        'Pacific/Honolulu'       => 'Hawaii Time — Honolulu',
                                        'America/Puerto_Rico'    => 'Atlantic Time — Puerto Rico',
                                        'America/Toronto'        => 'Eastern Time — Toronto',
                                        'America/Vancouver'      => 'Pacific Time — Vancouver',
                                        'America/Winnipeg'       => 'Central Time — Winnipeg',
                                        'America/Halifax'        => 'Atlantic Time — Halifax',
                                        'America/St_Johns'       => 'Newfoundland — St. Johns',
                                        'America/Sao_Paulo'      => 'Brasília — São Paulo',
                                        'America/Argentina/Buenos_Aires' => 'Argentina — Buenos Aires',
                                        'America/Mexico_City'    => 'Central Time — Mexico City',
                                        'America/Bogota'         => 'Colombia — Bogotá',
                                    ],
                                    'Europe / Africa' => [
                                        'UTC'                    => 'UTC',
                                        'Europe/London'          => 'GMT/BST — London',
                                        'Europe/Dublin'          => 'GMT/IST — Dublin',
                                        'Europe/Paris'           => 'CET — Paris',
                                        'Europe/Berlin'          => 'CET — Berlin',
                                        'Europe/Rome'            => 'CET — Rome',
                                        'Europe/Madrid'          => 'CET — Madrid',
                                        'Europe/Amsterdam'       => 'CET — Amsterdam',
                                        'Europe/Brussels'        => 'CET — Brussels',
                                        'Europe/Zurich'          => 'CET — Zurich',
                                        'Europe/Stockholm'       => 'CET — Stockholm',
                                        'Europe/Warsaw'          => 'CET — Warsaw',
                                        'Europe/Helsinki'        => 'EET — Helsinki',
                                        'Europe/Athens'          => 'EET — Athens',
                                        'Europe/Istanbul'        => 'TRT — Istanbul',
                                        'Europe/Moscow'          => 'MSK — Moscow',
                                        'Africa/Cairo'           => 'EET — Cairo',
                                        'Africa/Johannesburg'    => 'SAST — Johannesburg',
                                        'Africa/Lagos'           => 'WAT — Lagos',
                                        'Africa/Nairobi'         => 'EAT — Nairobi',
                                    ],
                                    'Asia / Pacific' => [
                                        'Asia/Dubai'             => 'GST — Dubai',
                                        'Asia/Kolkata'           => 'IST — Kolkata',
                                        'Asia/Dhaka'             => 'BST — Dhaka',
                                        'Asia/Bangkok'           => 'ICT — Bangkok',
                                        'Asia/Singapore'         => 'SGT — Singapore',
                                        'Asia/Hong_Kong'         => 'HKT — Hong Kong',
                                        'Asia/Shanghai'          => 'CST — Shanghai',
                                        'Asia/Tokyo'             => 'JST — Tokyo',
                                        'Asia/Seoul'             => 'KST — Seoul',
                                        'Australia/Perth'        => 'AWST — Perth',
                                        'Australia/Adelaide'     => 'ACST — Adelaide',
                                        'Australia/Darwin'       => 'ACST — Darwin',
                                        'Australia/Brisbane'     => 'AEST — Brisbane (no DST)',
                                        'Australia/Sydney'       => 'AEST — Sydney',
                                        'Australia/Melbourne'    => 'AEST — Melbourne',
                                        'Pacific/Auckland'       => 'NZST — Auckland',
                                        'Pacific/Fiji'           => 'FJT — Fiji',
                                    ],
                                ];
                            @endphp

                            @foreach($groups as $group => $zones)
                                <optgroup label="{{ $group }}">
                                    @foreach($zones as $tz => $label)
                                        <option value="{{ $tz }}" {{ $appTimezone === $tz ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        @error('app_timezone')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">
                            Current server time: {{ now()->setTimezone($appTimezone)->format('Y-m-d H:i T') }}
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Settings
                    </button>
                </form>
            </div>
        </div>
        {{-- Branding (#7762; mockup design/mockups/settings/general-branding.html) --}}
        <div class="card card-static shadow-sm mt-4" id="branding">
            <div class="card-header">
                <i class="bi bi-building me-2"></i>Branding
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Your company name appears across the client portal and its emails, on signing pages, and in the subject line of signing emails. Your logo is used for portal branding.
                </p>

                <form method="POST" action="{{ route('settings.general.update') }}">
                    @csrf
                    <input type="hidden" name="section" value="branding">

                    <div class="mb-3">
                        <label for="portal_company_name" class="form-label">Company name</label>
                        <input type="text" id="portal_company_name" name="portal_company_name" maxlength="100"
                               class="form-control @error('portal_company_name') is-invalid @enderror" placeholder="Your Company"
                               value="{{ old('portal_company_name', $brandingCompanyName) }}">
                        @error('portal_company_name')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">If blank, signing emails and pages use the app name. The client portal, its emails and other notices use the app name only until a blank name is first saved, on this form or on the old Client Portal tab. After that they show no name.</div>
                    </div>

                    <div class="mb-3">
                        <label for="portal_logo_url" class="form-label">Logo URL</label>
                        <input type="url" id="portal_logo_url" name="portal_logo_url" maxlength="500"
                               class="form-control @error('portal_logo_url') is-invalid @enderror" placeholder="https://..."
                               value="{{ old('portal_logo_url', $brandingLogoUrl) }}">
                        @error('portal_logo_url')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">Full URL to your company logo. Displayed in the portal navbar.</div>
                    </div>

                    <button type="submit" class="btn btn-accent">
                        <i class="bi bi-check-lg me-1"></i>Save Branding
                    </button>
                </form>
            </div>
        </div>

        {{-- Contact intake (card JyBDeHPz; mockup design/mockups/contact-intake/settings-and-alerts.html); admins only --}}
        @if($contactIntakeEditable)
        <div class="card card-static shadow-sm mt-4" id="contact-intake">
            <div class="card-header">
                <i class="bi bi-envelope-paper me-2"></i>Contact intake
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('settings.general.update') }}">
                    @csrf
                    <input type="hidden" name="section" value="contact_intake">

                    <div class="mb-3">
                        <label for="contact_intake_owner_id" class="form-label">Web form alerts go to</label>
                        <select id="contact_intake_owner_id" name="contact_intake_owner_id" aria-describedby="contact_intake_owner_help"
                                class="form-select @error('contact_intake_owner_id') is-invalid @enderror">
                            <option value="">Default (the active staff user named Chet)</option>
                            @foreach($contactIntakeStaff as $staffUser)
                                <option value="{{ $staffUser->id }}" @selected((string) old('contact_intake_owner_id', $contactIntakeOwnerId) === (string) $staffUser->id)>{{ $staffUser->name }} ({{ $staffUser->role->value }})</option>
                            @endforeach
                        </select>
                        @error('contact_intake_owner_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div id="contact_intake_owner_help" class="form-text">New web form tickets are assigned to this person. They also get the alert email for any web form inquiry whose ticket has no assignee. Only active admin and tech staff can be chosen.</div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Contact Intake
                    </button>
                </form>
            </div>
        </div>
        @endif

        {{-- Invoice Numbering --}}
        <div class="card card-static shadow-sm mt-4">
            <div class="card-header">
                <i class="bi bi-receipt me-2"></i>Invoice Numbering
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Invoices are numbered <code>{{ $invoicePrefix }}-XXXXX</code>. To continue numbering from a prior system,
                    set the starting number below. The PSA will use whichever is higher: this number or the next in sequence.
                </p>

                <form method="POST" action="{{ route('settings.general.billing-numbering') }}">
                    @csrf
                    <div class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label for="next_number" class="form-label">Next Invoice Number</label>
                            <div class="input-group">
                                <span class="input-group-text">{{ $invoicePrefix }}-</span>
                                <input type="number" class="form-control" id="next_number" name="next_number"
                                       value="{{ $invoiceNextNumber }}" min="1" placeholder="e.g. 12277">
                            </div>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-lg me-1"></i>Save
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        {{-- Empty Invoice Suppression --}}
        <div class="card card-static shadow-sm mt-4">
            <div class="card-header">
                <i class="bi bi-skip-forward me-2"></i>Empty Invoice Suppression
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('settings.general.billing-skip-zero') }}">
                    @csrf
                    <div class="form-check form-switch">
                        <input type="hidden" name="billing_skip_zero_invoices" value="0">
                        <input type="checkbox" class="form-check-input" id="billing_skip_zero_invoices"
                               name="billing_skip_zero_invoices" value="1"
                               {{ $billingSkipZero ? 'checked' : '' }}
                               onchange="this.form.submit()">
                        <label class="form-check-label" for="billing_skip_zero_invoices">
                            Skip empty invoices during billing runs
                        </label>
                    </div>
                    <div class="form-text mt-2">
                        When enabled, billing runs will skip profiles with no line items or where all quantities resolve to zero.
                        Profiles with $0-priced lines at qty &gt; 0 still generate as a record of coverage.
                        Individual profiles can override this setting.
                    </div>
                </form>
            </div>
        </div>

        {{-- Billing Asset Type Mapping --}}
        <div class="card card-static shadow-sm mt-4">
            <div class="card-header">
                <i class="bi bi-pc-display me-2"></i>Billing — Asset Type Mapping
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Choose which asset types count as "workstations" and "servers" for billing quantity resolution.
                    These are populated from actual device types in your asset database.
                </p>

                @if(empty($allAssetTypes))
                    <div class="alert alert-info mb-0">No asset types found. Sync devices from NinjaRMM or Level first.</div>
                @else
                    <form method="POST" action="{{ route('settings.general.billing-types') }}">
                        @csrf

                        <div class="row g-4">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Workstation Types</label>
                                <p class="text-muted small">Used by "Per Workstation" quantity on recurring profiles.</p>
                                @foreach($allAssetTypes as $type)
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input"
                                               name="workstation_types[]" value="{{ $type }}"
                                               id="ws_{{ Str::slug($type) }}"
                                               {{ in_array($type, $workstationTypes) ? 'checked' : '' }}>
                                        <label class="form-check-label" for="ws_{{ Str::slug($type) }}">{{ $type }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Server Types</label>
                                <p class="text-muted small">Used by "Per Server" quantity on recurring profiles.</p>
                                @foreach($allAssetTypes as $type)
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input"
                                               name="server_types[]" value="{{ $type }}"
                                               id="srv_{{ Str::slug($type) }}"
                                               {{ in_array($type, $serverTypes) ? 'checked' : '' }}>
                                        <label class="form-check-label" for="srv_{{ Str::slug($type) }}">{{ $type }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary mt-3">
                            <i class="bi bi-check-lg me-1"></i>Save Asset Type Mapping
                        </button>
                    </form>
                @endif
            </div>
        </div>

        {{-- Client Wiki --}}
        <div class="card card-static shadow-sm mt-4">
            <div class="card-header">
                <i class="bi bi-journal-text me-2"></i>Client Wiki
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Auto-maintained client environment documentation. The master switch controls the whole module.
                    Mining spends AI tokens on each closed ticket, and a short hot-summary is recomposed after
                    tickets that change facts — both draw from one shared daily token budget (set below). Expect
                    roughly $2–8/day at the default budgets. Nightly maintenance recomposes only clients whose
                    facts changed since the last run (hash-skip), so steady-state nightly cost is near-zero.
                    <code>wiki:backfill</code> is a separate, operator-initiated, dry-run-first spend that
                    populates history from closed tickets and respects the same daily ceiling. The daily
                    ceiling is a hard cap on total wiki AI spend — no single operation can exceed it.
                </p>
                @unless(\App\Support\AiConfig::isConfigured())
                    <div class="alert alert-warning d-flex align-items-start gap-2 py-2 px-3 small mb-3" role="alert">
                        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
                        <div>
                            <strong>Mining needs a configured AI provider.</strong>
                            Closed-ticket mining and AI resolution drafting are entirely AI-driven, so they will
                            not run until an AI API key is set in
                            <a href="{{ route('settings.integrations') }}">Settings &rarr; Integrations</a>.
                            You can turn the options below on now, but no facts will be mined until a provider is configured.
                        </div>
                    </div>
                @endunless
                <form method="POST" action="{{ route('settings.general.wiki') }}">
                    @csrf
                    @php($wikiEnabled = \App\Support\WikiConfig::isEnabled())
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="wiki_enabled" name="wiki_enabled" value="1"
                               @checked($wikiEnabled)>
                        <label class="form-check-label" for="wiki_enabled">Enable the Client Wiki module</label>
                    </div>
                    {{-- Dependent AI-spend controls stay muted + disabled while the master switch is off, so the
                         card can never show mining "on" when WikiConfig has it gated off. JS keeps this live. --}}
                    <div id="wiki-dependent-fields" @class(['opacity-50' => ! $wikiEnabled])>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" id="wiki_auto_mine" name="wiki_auto_mine" value="1"
                                   @checked(\App\Support\WikiConfig::autoMineEnabled()) @disabled(! $wikiEnabled)>
                            <label class="form-check-label" for="wiki_auto_mine">
                                Mine closed tickets into wiki facts (spends AI tokens; requires the module enabled above)
                            </label>
                        </div>
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" id="wiki_maintenance_enabled" name="wiki_maintenance_enabled" value="1"
                                   @checked(\App\Support\WikiConfig::maintenanceEnabled()) @disabled(! $wikiEnabled)>
                            <label class="form-check-label" for="wiki_maintenance_enabled">
                                Run nightly maintenance (staleness sweep, contradiction detection, stale-overview regen)
                            </label>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label" for="wiki_model">Model override</label>
                                <input class="form-control" id="wiki_model" name="wiki_model"
                                       value="{{ \App\Models\Setting::getValue('wiki_model') }}" placeholder="(uses AI default)" @disabled(! $wikiEnabled)>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="wiki_max_tokens_per_run">Tokens per mining run</label>
                                <input type="number" class="form-control" id="wiki_max_tokens_per_run" name="wiki_max_tokens_per_run"
                                       value="{{ \App\Support\WikiConfig::maxTokensPerRun() }}" @disabled(! $wikiEnabled)>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="wiki_daily_token_limit">Daily token ceiling</label>
                                <input type="number" class="form-control" id="wiki_daily_token_limit" name="wiki_daily_token_limit"
                                       value="{{ \App\Support\WikiConfig::dailyTokenLimit() }}" @disabled(! $wikiEnabled)>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="wiki_staleness_days_volatile">Staleness window (days)</label>
                                <input type="number" class="form-control" id="wiki_staleness_days_volatile" name="wiki_staleness_days_volatile"
                                       value="{{ \App\Support\WikiConfig::stalenessDaysVolatile() }}" min="1" @disabled(! $wikiEnabled)>
                                <div class="form-text">Volatile facts un-reaffirmed longer than this are flagged stale (default 90).</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="wiki_backfill_batch_size">Backfill batch size</label>
                                <input type="number" class="form-control" id="wiki_backfill_batch_size" name="wiki_backfill_batch_size"
                                       value="{{ \App\Support\WikiConfig::backfillBatchSize() }}" min="1" max="500" @disabled(! $wikiEnabled)>
                                <div class="form-text">Max tickets dispatched per <code>wiki:backfill --execute</code> run (default 25).</div>
                            </div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary mt-3">Save Wiki Settings</button>
                </form>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const master = document.getElementById('wiki_enabled');
    const dependents = document.getElementById('wiki-dependent-fields');
    if (!master || !dependents) return;

    // While the master Client Wiki switch is off, its dependent AI-spend controls
    // must read as inactive — disabled + muted — so the card never implies mining
    // is running when WikiConfig has it gated off.
    function syncWikiDependents() {
        const off = !master.checked;
        dependents.classList.toggle('opacity-50', off);
        dependents.querySelectorAll('input, select, textarea').forEach((el) => {
            el.disabled = off;
        });
    }

    master.addEventListener('change', syncWikiDependents);
    syncWikiDependents();
})();
</script>
@endpush
@endsection
