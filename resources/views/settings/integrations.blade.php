@extends('layouts.app')

@section('title', 'Integrations')

@section('content')
<div class="row justify-content-center">
    <div class="col-md-10 col-lg-8">
        <h2 class="section-title">Integrations</h2>

        {{-- The layout renders only success and error, so a flashed 'warning'
             is dropped on any page without its own block. A sync that skipped
             a device flashes 'warning'; invoices, profiles and licenses already
             carry the same page-local block for the same reason. --}}
        @if(session('warning'))
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                {{ session('warning') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        {{-- Most cards on this page sit inside tabs, so a per-field error under
             a form in a non-default tab is invisible after the redirect back.
             This page-level summary is what makes a validation bounce visible
             at all (a PowerDMARC key bounce used to look like Save did nothing). --}}
        @if ($errors->any())
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <strong>Settings not saved.</strong>
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="alert alert-light border mb-4 d-flex align-items-center gap-3">
            <i class="bi bi-sliders fs-5 text-muted"></i>
            <div class="small">
                Looking for timezone or other app settings?
                <a href="{{ route('settings.general') }}">General Settings</a>
            </div>
        </div>

        {{-- Category tabs --}}
        <ul class="nav nav-pills mb-4 flex-wrap gap-1" id="integrationTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="billing-tab" data-bs-toggle="pill" data-bs-target="#billing" type="button" role="tab">
                    <i class="bi bi-credit-card me-1"></i>Billing
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="rmm-tab" data-bs-toggle="pill" data-bs-target="#rmm" type="button" role="tab">
                    <i class="bi bi-pc-display me-1"></i>RMM & Monitoring
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="licensing-tab" data-bs-toggle="pill" data-bs-target="#licensing" type="button" role="tab">
                    <i class="bi bi-key me-1"></i>Licensing
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="communications-tab" data-bs-toggle="pill" data-bs-target="#communications" type="button" role="tab">
                    <i class="bi bi-chat-dots me-1"></i>Communications
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="ai-tab" data-bs-toggle="pill" data-bs-target="#ai" type="button" role="tab">
                    <i class="bi bi-robot me-1"></i>AI & Automation
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="portal-tab" data-bs-toggle="pill" data-bs-target="#portal" type="button" role="tab">
                    <i class="bi bi-person-lines-fill me-1"></i>Client Portal
                </button>
            </li>
        </ul>

        <div class="tab-content" id="integrationTabContent">

        {{-- ============================================================ --}}
        {{-- BILLING TAB --}}
        {{-- ============================================================ --}}
        <div class="tab-pane fade show active" id="billing" role="tabpanel">

        {{-- QuickBooks Online Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-receipt me-2"></i>QuickBooks Online
                </div>
                @if($qboConnected)
                    <span class="badge bg-success">Connected</span>
                @elseif($qboClientId)
                    <span class="badge bg-warning text-dark">Not connected</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to QuickBooks Online for invoice sync and payment tracking.
                    Create an app at
                    <a href="https://developer.intuit.com" target="_blank">developer.intuit.com</a>,
                    set the redirect URI to
                    <code>{{ route('auth.qbo.callback') }}</code>.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.qbo.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="qbo_client_id" class="form-label">Client ID</label>
                            <input type="text"
                                   class="form-control @error('client_id') is-invalid @enderror"
                                   id="qbo_client_id"
                                   name="client_id"
                                   value="{{ old('client_id', $qboClientId ?? '') }}"
                                   required>
                            @error('client_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="qbo_client_secret" class="form-label">Client Secret</label>
                            <input type="password"
                                   class="form-control @error('client_secret') is-invalid @enderror"
                                   id="qbo_client_secret"
                                   name="client_secret"
                                   placeholder="{{ $qboHasSecret ? 'Leave blank to keep current' : 'Enter Client Secret' }}">
                            @error('client_secret')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="qbo_environment" class="form-label">Environment</label>
                        <select class="form-select" id="qbo_environment" name="environment">
                            <option value="sandbox" {{ $qboEnvironment === 'sandbox' ? 'selected' : '' }}>Sandbox</option>
                            <option value="production" {{ $qboEnvironment === 'production' ? 'selected' : '' }}>Production</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="qbo_webhook_verifier_token" class="form-label">Webhook Verifier Token</label>
                        <input type="password"
                               class="form-control"
                               id="qbo_webhook_verifier_token"
                               name="webhook_verifier_token"
                               placeholder="{{ $qboHasWebhookToken ? 'Leave blank to keep current' : 'From QBO Developer portal' }}">
                    </div>

                    @if($qboConnected)
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="qbo_default_income_account_id" class="form-label">
                                Default Income Account
                                <i class="bi bi-info-circle text-muted ms-1" data-bs-toggle="tooltip"
                                   title="Used as IncomeAccountRef when creating new Service items in QBO. Per-SKU override is available on each SKU."></i>
                            </label>
                            <select class="form-select" id="qbo_default_income_account_id" name="default_income_account_id">
                                <option value="">(Auto — first Income account)</option>
                                @foreach($qboIncomeAccounts as $acct)
                                    <option value="{{ $acct['Id'] }}" {{ ($qboDefaultIncomeId ?? '') === $acct['Id'] ? 'selected' : '' }}>
                                        {{ $acct['Name'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="qbo_default_expense_account_id" class="form-label">
                                Default Expense Account
                                <i class="bi bi-info-circle text-muted ms-1" data-bs-toggle="tooltip"
                                   title="Used as ExpenseAccountRef on items with a unit cost > 0. Prefers Cost of Goods Sold accounts."></i>
                            </label>
                            <select class="form-select" id="qbo_default_expense_account_id" name="default_expense_account_id">
                                <option value="">(Auto — first COGS or Expense account)</option>
                                @foreach($qboExpenseAccounts as $acct)
                                    <option value="{{ $acct['Id'] }}" {{ ($qboDefaultExpenseId ?? '') === $acct['Id'] ? 'selected' : '' }}>
                                        {{ $acct['Name'] }} ({{ $acct['AccountType'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    @endif

                    @if($qboConnected)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>
                            Realm ID: {{ $qboRealmId }}
                            @if($qboTokenExpiresAt)
                                <br>Token expires: {{ $qboTokenExpiresAt }}
                            @endif
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Credentials
                        </button>

                        @if($qboClientId && !$qboConnected)
                            <a href="{{ route('auth.qbo') }}" class="btn btn-outline-success">
                                <i class="bi bi-link-45deg me-1"></i>Connect to QuickBooks
                            </a>
                        @endif
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif

                @if($qboConnected)
                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex gap-2 mb-3 flex-wrap">
                        <a href="{{ route('settings.qbo-clients.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-diagram-3 me-1"></i>Client Matching
                        </a>
                        <button type="button" class="btn btn-outline-info btn-sm" data-bs-toggle="collapse" data-bs-target="#qbo-webhook-setup">
                            <i class="bi bi-broadcast me-1"></i>Webhook Setup
                        </button>
                        @if(auth()->user()?->isAdmin())
                        <form method="POST" action="{{ route('settings.qbo.disconnect') }}" class="d-inline"
                              onsubmit="return confirm('Disconnect from QuickBooks?')">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="bi bi-x-circle me-1"></i>Disconnect
                            </button>
                        </form>
                        @else
                        @include('settings._admin-only')
                        @endif
                    </div>

                    <div class="collapse mb-3" id="qbo-webhook-setup">
                        <div class="card card-body bg-light">
                            <h6 class="fw-bold mb-2"><i class="bi bi-broadcast me-1"></i>Webhook Setup</h6>
                            <p class="small text-muted mb-2">
                                Webhooks push payment and status changes from QBO in real time.
                                If not configured, invoices sync every 4 hours automatically.
                            </p>
                            <ol class="small mb-0">
                                <li>In the <a href="https://developer.intuit.com" target="_blank" rel="noopener noreferrer">Intuit Developer Portal</a>,
                                    go to your app &rarr; <strong>Webhooks</strong>.</li>
                                <li>Set the endpoint URL to:
                                    <code class="user-select-all">{{ url('/api/webhooks/qbo') }}</code>
                                </li>
                                <li>Copy the <strong>Verifier Token</strong> from the portal and paste it
                                    into the field above, then click <strong>Save Credentials</strong>.</li>
                                <li>Subscribe to <strong>Invoice</strong> events.</li>
                            </ol>
                        </div>
                    </div>
                    @if(auth()->user()?->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.qbo.update') }}">
                        @csrf
                        <div class="form-check form-switch">
                            <input type="hidden" name="auto_push_invoices" value="0">
                            <input type="checkbox" class="form-check-input" id="qbo_auto_push"
                                   name="auto_push_invoices" value="1"
                                   {{ $qboAutoPush ? 'checked' : '' }}
                                   onchange="this.form.submit()">
                            <label class="form-check-label" for="qbo_auto_push">
                                Auto-push draft invoices to QBO
                            </label>
                        </div>
                        <p class="text-muted small mb-0 mt-1">
                            When enabled, draft invoices are automatically pushed to QBO every 4 hours.
                            When disabled, invoices stay as drafts until manually pushed. Payment status is always synced regardless.
                        </p>
                    </form>
                    @else
                    <p class="text-muted small mb-0">Auto-push draft invoices to QBO: {{ $qboAutoPush ? 'on' : 'off' }}. An administrator sets this.</p>
                    @endif

                    @if(auth()->user()?->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.qbo.sales-term') }}" class="mt-3 pt-3 border-top" id="qbo-sales-term-form">
                        @csrf
                        <label for="qbo_nonrecurring_sales_term_id" class="form-label">Payment term for one-off invoices</label>
                        @if($qboSalesTermsError)
                            <div class="alert alert-warning small py-2 mb-2" role="alert">
                                <i class="bi bi-exclamation-triangle me-1"></i>{{ $qboSalesTermsError }}
                                @if($qboNonrecurringTermId !== '')
                                    Saved term id: <code>{{ $qboNonrecurringTermId }}</code>.
                                @endif
                            </div>
                        @else
                            <div class="d-flex gap-2 align-items-start">
                                <select class="form-select @error('nonrecurring_sales_term_id') is-invalid @enderror"
                                        id="qbo_nonrecurring_sales_term_id" name="nonrecurring_sales_term_id">
                                    <option value="">(None: use the customer's default terms)</option>
                                    @if($qboNonrecurringTermId !== '' && ! in_array($qboNonrecurringTermId, array_column($qboSalesTerms, 'Id'), true))
                                        <option value="{{ $qboNonrecurringTermId }}" selected disabled>
                                            Saved term id {{ $qboNonrecurringTermId }} (not an active QuickBooks term)
                                        </option>
                                    @endif
                                    @foreach($qboSalesTerms as $term)
                                        <option value="{{ $term['Id'] }}" {{ $qboNonrecurringTermId === $term['Id'] ? 'selected' : '' }}>
                                            {{ $term['Name'] }}
                                        </option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-outline-primary text-nowrap">
                                    <i class="bi bi-check-lg me-1"></i>Save term
                                </button>
                            </div>
                            @error('nonrecurring_sales_term_id')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        @endif
                        <p class="text-muted small mb-0 mt-1">
                            Sent as the QuickBooks payment term on invoices that are not generated by a recurring profile.
                            Switch this term off under Invoice Skip Settings &gt; Payment Terms in your payment processor so
                            one-off invoices are not auto-charged. The invoice keeps the PSA's due date. Recurring invoices keep
                            the customer's default terms.
                        </p>
                    </form>
                    @endif
                </div>
                @endif
            </div>
        </div>

        {{-- Stripe Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-stripe me-2"></i>Stripe (Invoicing)
                </div>
                @if($stripeConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($stripeConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to Stripe for invoice creation and payment tracking.
                    Get your API key from <a href="https://dashboard.stripe.com/apikeys" target="_blank">Stripe Dashboard &rarr; API keys</a>.
                    Use the <strong>Secret key</strong> (starts with <code>sk_</code>).
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.stripe.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-8 mb-3">
                            <label for="stripe_secret_key" class="form-label">Secret Key</label>
                            <input type="password" class="form-control" id="stripe_secret_key" name="secret_key"
                                   value=""
                                   placeholder="{{ ($stripeConfigured ?? false) ? '••••••••' : 'sk_test_... or sk_live_...' }}">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="stripe_mode" class="form-label">Mode</label>
                            <select class="form-select" id="stripe_mode" name="mode">
                                <option value="test" {{ ($stripeMode ?? 'test') === 'test' ? 'selected' : '' }}>Test</option>
                                <option value="live" {{ ($stripeMode ?? 'test') === 'live' ? 'selected' : '' }}>Live</option>
                            </select>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Stripe Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-stripe-btn"
                                onclick="testConnection('stripe')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-stripe" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'stripe', 'result' => true])
                @endif

                @if($stripeConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex gap-2 mb-3">
                        <a href="{{ route('settings.stripe-customers.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-diagram-3 me-1"></i>Customer Matching
                        </a>
                        <form method="POST" action="{{ route('invoices.import-stripe') }}" class="d-inline"
                              onsubmit="return confirm('Import historical invoices from Stripe? This may take a moment for large histories.')">
                            @csrf
                            <button type="submit" class="btn btn-outline-success btn-sm">
                                <i class="bi bi-cloud-download me-1"></i>Import Invoices
                            </button>
                        </form>
                    </div>
                    @if(auth()->user()?->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.stripe.update') }}">
                        @csrf
                        <div class="form-check form-switch">
                            <input type="hidden" name="auto_push_invoices" value="0">
                            <input type="checkbox" class="form-check-input" id="stripe_auto_push"
                                   name="auto_push_invoices" value="1"
                                   {{ $stripeAutoPush ?? false ? 'checked' : '' }}
                                   onchange="this.form.submit()">
                            <label class="form-check-label" for="stripe_auto_push">
                                Auto-push draft invoices to Stripe
                            </label>
                        </div>
                        <p class="text-muted small mb-0 mt-1">
                            When enabled, draft invoices are automatically pushed to Stripe every 4 hours.
                            Payment status is always synced regardless.
                        </p>
                    </form>
                    @else
                    <p class="text-muted small mb-0">Auto-push draft invoices to Stripe: {{ ($stripeAutoPush ?? false) ? 'on' : 'off' }}. An administrator sets this.</p>
                    @endif
                </div>
                @endif

                @if($stripeConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="stripe">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="stripe_enabled" {{ $stripeEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="stripe_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- BenjiPays Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-credit-card me-2"></i>BenjiPays
                </div>
                @if($benjipaysConfigured ?? false)
                    <span class="badge bg-success">Key stored</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Store the API key generated in your BenjiPays account. The key is encrypted at rest and is
                    never shown again after saving; enter a new one to replace it, or leave the field blank to keep it.
                </p>

                <form method="POST" action="{{ route('settings.integrations.benjipays.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-8 mb-3">
                            <label for="benjipays_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control @error('api_key') is-invalid @enderror"
                                   id="benjipays_api_key"
                                   name="api_key"
                                   value=""
                                   autocomplete="off"
                                   placeholder="{{ ($benjipaysConfigured ?? false) ? '••••••••' : 'Enter API key' }}">
                            @error('api_key')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm">Save BenjiPays Settings</button>
                </form>

                @if(auth()->user()->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.benjipays.test') }}" class="mt-3">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary btn-sm">Test connection</button>
                        <span class="text-muted small">Reads gateways only; does not verify invoice permissions or move money.</span>
                    </form>
                @endif
                @if(auth()->user()->isAdmin() && ($benjipaysConfigured ?? false))
                <div class="border-top pt-3 mt-3">
                    {{-- #2065: admin-only. Off = the portal keeps today's Stripe link,
                         byte for byte. On = a client-payable invoice with a QBO id
                         mints an applied link at click time (no money moves by minting). --}}
                    <form method="POST" action="{{ route('settings.integrations.benjipays.pay-online') }}">
                        @csrf
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="benjipays_pay_online" {{ ($benjipaysPayOnline ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="benjipays_pay_online">
                                Use BenjiPays for portal Pay Online
                                <small class="text-muted d-block">Client-payable invoices with a QuickBooks id open a BenjiPays applied link priced at the remaining balance; everything else keeps the Stripe link.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
                @if($benjipaysLastVerifiedAt ?? null)
                    <p class="small mt-2 mb-0">Last connection attempt: {{ $benjipaysLastVerifiedAt }}.
                        Outcome: {{ in_array($benjipaysLastOutcome, ['ok', '401', '403', 'error'], true) ? $benjipaysLastOutcome : 'error' }}.
                        @if($benjipaysLastOutcome === '401')
                            Check credentials and organization API access.
                        @elseif($benjipaysLastOutcome === '403')
                            Check scope, owner mapping permissions and trial/billing eligibility.
                        @endif
                    </p>
                @endif
            </div>
        </div>

        </div>{{-- /billing tab --}}

        {{-- ============================================================ --}}
        {{-- RMM & MONITORING TAB --}}
        {{-- ============================================================ --}}
        <div class="tab-pane fade" id="rmm" role="tabpanel">

        {{-- AutoElevate: read-only at the vendor (no elevation writes); assets are linked hourly by autoelevate:sync-assets --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>AutoElevate</span>
                <span class="badge {{ $autoelevateConfigured ? 'bg-success' : 'bg-secondary' }}">{{ $autoelevateConfigured ? 'Key stored' : 'Not configured' }}</span>
            </div>
            <div class="card-body">
                <p class="text-muted small">Bearer API key only. Encrypted at rest and never shown after saving. Leave blank to keep the stored key.</p>
                <details class="mb-3">
                    <summary>AutoElevate setup guide</summary>
                    <ol class="small mt-2">
                        <li>In msp.autoelevate.com, open <strong>Users → Add User</strong>, choose <strong>Service</strong> as the user type (for example, “SoundPSA integration”). Users requires the Administrator role.</li>
                        <li>Open that user → <strong>API Keys → Add API Key</strong>. Choose <strong>AE-BEARER</strong>, read-only permissions (companyView, locationView, computerView, elevatedSessionView, eventView, requestView, ruleView), an expiration, then <strong>Generate</strong>.</li>
                        <li>The secret is shown once. Paste it below, <strong>Save</strong>, then <strong>Test connection</strong>.</li>
                        <li>If Service or API Keys is missing, check your Administrator role or email support@autoelevate.com to request Partner API (Beta) access.</li>
                    </ol>
                </details>
                @if(auth()->user()->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.autoelevate.update') }}">
                        @csrf
                        <label for="autoelevate_api_key" class="form-label">API Key</label>
                        <input type="password" class="form-control @error('api_key') is-invalid @enderror"
                               id="autoelevate_api_key" name="api_key" value="" autocomplete="off"
                               placeholder="{{ $autoelevateConfigured ? '••••••••' : 'Enter API key' }}">
                        @error('api_key')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <button type="submit" class="btn btn-primary btn-sm mt-2">Save AutoElevate Settings</button>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.autoelevate.test') }}" class="mt-3">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary btn-sm">Test connection</button>
                        <span class="text-muted small">Reads one company (companyView). No polling, elevation changes, or verification of other scopes.</span>
                    </form>
                    <div class="mt-3 pt-3 border-top">
                        <a href="{{ route('settings.autoelevate-companies.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-diagram-3 me-1"></i>Map companies
                        </a>
                        <span class="text-muted small ms-1">Link AutoElevate companies to clients; read-only.</span>
                    </div>
                @endif
                @if($autoelevateLastVerifiedAt)
                    <p class="small mt-2 mb-0">Last connection attempt: {{ $autoelevateLastVerifiedAt }}.
                        Outcome: {{ in_array($autoelevateLastOutcome, ['ok', '400', '401', '403', '406', '429', 'configuration', 'transport', 'error'], true) ? $autoelevateLastOutcome : 'error' }}.
                        @switch($autoelevateLastOutcome)
                            @case('401') Check the Bearer key and its expiration. @break
                            @case('403') Check companyView, MSP scope and tenant access. @break
                            @case('400') Request rejected; check Partner API beta compatibility. @break
                            @case('406') API version or response format not accepted. @break
                            @case('429') Rate limited; wait before trying again. @break
                            @case('configuration') Save a valid Bearer API key first. @break
                            @case('transport') Connection unavailable; try again later. @break
                        @endswitch
                    </p>
                @endif

                @if($autoelevateConfigured && auth()->user()?->isAdmin())
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="autoelevate">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="autoelevate_enabled" {{ $autoelevateEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="autoelevate_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- NinjaRMM Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-pc-display me-2"></i>NinjaRMM
                </div>
                @if($ninjaConnected)
                    <span class="badge bg-success">Connected</span>
                @elseif($ninjaClientId)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to NinjaRMM to sync device data (hostname, OS, hardware, online status).
                    Create an API application in
                    <a href="https://app.ninjarmm.com/#/administration/apps" target="_blank">NinjaRMM Admin &rarr; Apps</a>
                    with <strong>Client Credentials</strong> grant type and <strong>Monitoring</strong> scope.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.ninja.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="ninja_client_id" class="form-label">Client ID</label>
                        <input type="text"
                               class="form-control @error('client_id') is-invalid @enderror"
                               id="ninja_client_id"
                               name="client_id"
                               value="{{ old('client_id', $ninjaClientId) }}"
                               placeholder="Enter NinjaRMM Client ID"
                               required>
                        @error('client_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="ninja_client_secret" class="form-label">Client Secret</label>
                        <input type="password"
                               class="form-control @error('client_secret') is-invalid @enderror"
                               id="ninja_client_secret"
                               name="client_secret"
                               placeholder="{{ $ninjaClientId ? 'Leave blank to keep current' : 'Enter Client Secret' }}">
                        @error('client_secret')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if($ninjaConnectedAt)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last connected: {{ $ninjaConnectedAt }}
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Credentials
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-ninja-btn" onclick="testConnection('ninja')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'ninja'])
                @endif

                <div id="test-result-ninja" class="mt-3" style="display: none;"></div>

                @if($ninjaWebhookFailed > 0)
                <div class="mt-3 pt-3 border-top d-flex align-items-center flex-wrap gap-3 small">
                    <span class="text-muted">
                        <i class="bi bi-activity me-1"></i>Webhook health
                    </span>
                    <span class="badge bg-danger" title="Webhooks marked failed, for example an alert refused because it was not matched to the client of the alert under the same key. See the logs.">
                        <i class="bi bi-exclamation-triangle me-1"></i>{{ $ninjaWebhookFailed }} failed
                    </span>
                </div>
                @endif

                @if($ninjaConnected)
                <div class="mt-3 pt-3 border-top d-flex gap-2 flex-wrap">
                    <a href="{{ route('settings.ninja-orgs.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Organization Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.ninja.sync-backup') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-cloud-arrow-down me-1"></i>Sync Backup Usage
                        </button>
                    </form>
                </div>
                @endif

                @if($ninjaClientId)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="ninja">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="ninja_enabled" {{ $ninjaEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="ninja_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws NinjaRMM tools from AI triage, the Assistant, and MCP — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Level RMM Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-pc-display-horizontal me-2"></i>Level RMM
                </div>
                @if($levelConnected)
                    <span class="badge bg-success">Connected</span>
                @elseif($levelHasApiKey)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to Level RMM to sync device data (hostname, OS, hardware, online status).
                    Generate an API key in
                    <a href="https://app.level.io/api-keys" target="_blank">Level &rarr; API Keys</a>.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.level.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="level_api_key" class="form-label">API Key</label>
                        <input type="password"
                               class="form-control @error('api_key') is-invalid @enderror"
                               id="level_api_key"
                               name="api_key"
                               placeholder="{{ $levelHasApiKey ? 'Leave blank to keep current' : 'Enter Level API Key' }}">
                        @error('api_key')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="level_webhook_secret" class="form-label">
                            Webhook Secret
                            <i class="bi bi-info-circle text-muted ms-1" data-bs-toggle="tooltip" data-bs-placement="top"
                               title="Used to verify webhook signatures from Level. Generate a secret here, then paste it into Level's webhook configuration."></i>
                        </label>
                        <div class="input-group">
                            <input type="text"
                                   class="form-control font-monospace @error('webhook_secret') is-invalid @enderror"
                                   id="level_webhook_secret"
                                   name="webhook_secret"
                                   value="{{ old('webhook_secret', $levelWebhookSecret ?? '') }}"
                                   placeholder="Click Generate to create a secret"
                                   readonly>
                            <button type="button" class="btn btn-outline-secondary" id="level-generate-secret-btn"
                                    onclick="generateLevelWebhookSecret()">
                                <i class="bi bi-key me-1"></i>Generate
                            </button>
                            @if($levelWebhookSecret)
                            <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('level_webhook_secret')">
                                <i class="bi bi-clipboard me-1"></i>Copy
                            </button>
                            @endif
                        </div>
                        <div class="form-text">Copy this secret and paste it into Level's webhook configuration.</div>
                        @error('webhook_secret')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="level_install_account_token" class="form-label">
                            Install Account Token
                            <i class="bi bi-info-circle text-muted ms-1" data-bs-toggle="tooltip" data-bs-placement="top"
                               title="Used to build per-group install keys for the client portal self-service installer. Tenant-wide token — configure once."></i>
                        </label>
                        <input type="password"
                               class="form-control @error('install_account_token') is-invalid @enderror"
                               id="level_install_account_token"
                               name="install_account_token"
                               placeholder="{{ $levelHasInstallAccountToken ? 'Leave blank to keep current' : 'Paste the part before the colon in a Level install key' }}">
                        @if($levelHasInstallAccountToken)
                            <div class="form-text text-success">
                                <i class="bi bi-check-circle-fill me-1"></i>Token configured. The field stays blank on reload for security — leave it blank to keep the current value.
                            </div>
                        @endif
                        <div class="form-text">
                            Open any group's "Add Device" dialog in the Level dashboard. The install key looks like
                            <code>abc123:40123</code>. Paste the part <strong>before the colon</strong> here. Same token for every group.
                        </div>
                        @error('install_account_token')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if($levelConnectedAt)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last connected: {{ $levelConnectedAt }}
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Credentials
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-level-btn" onclick="testConnection('level')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'level'])
                @endif

                <div id="test-result-level" class="mt-3" style="display: none;"></div>

                @if($levelConnected)
                <div class="mt-3 pt-3 border-top d-flex gap-2 flex-wrap">
                    <a href="{{ route('settings.level-groups.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Group Mapping
                    </a>
                    <button type="button" class="btn btn-outline-info btn-sm" data-bs-toggle="collapse" data-bs-target="#level-webhook-setup">
                        <i class="bi bi-broadcast me-1"></i>Webhook Setup
                    </button>
                </div>

                <div class="collapse mt-3" id="level-webhook-setup">
                    <div class="card card-body bg-light">
                        <h6 class="fw-bold mb-2"><i class="bi bi-broadcast me-1"></i>Webhook Setup</h6>
                        <p class="small text-muted mb-2">
                            Webhooks push device changes to this PSA in real time, so you don't have to wait for the next scheduled sync.
                        </p>
                        <ol class="small mb-0">
                            <li>Generate a webhook secret above (if you haven't already) and <strong>Save Credentials</strong>.</li>
                            <li>In Level, go to <strong>Settings &rarr; Webhooks &rarr; Add webhook</strong>.</li>
                            <li>Set the URL to:
                                <code class="user-select-all">{{ url('/api/webhooks/level') }}</code>
                            </li>
                            <li>Paste the webhook secret from above into the <strong>Secret</strong> field.</li>
                            <li>Enable events: <strong>Device created</strong>, <strong>Device updated</strong>, <strong>Device deleted</strong> (or select all).</li>
                            <li>Click <strong>Add webhook</strong>.</li>
                        </ol>
                    </div>
                </div>
                @endif

                @if($levelHasApiKey)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="level">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="level_enabled" {{ $levelEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="level_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws Level tools from AI triage, the Assistant, and MCP — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- LITSRMM (Leif IT Solutions RMM) Card --}}
        {{--
            The badge reads three states, and "Configured (disabled)" is a
            distinct one on purpose: a configured-but-switched-off vendor is not
            the same as an unconfigured one, and collapsing them is how an
            operator concludes their credentials were lost. It does NOT show
            "Connected" from a stored timestamp, because a past successful test
            is not a present connection - that is what the test button is for.
        --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-pc-display-horizontal me-2"></i>LITSRMM (Leif IT Solutions RMM)
                </div>
                @if($litsrmmConfigured && $litsrmmEnabled)
                    <span class="badge bg-success">Active</span>
                @elseif($litsrmmConfigured)
                    <span class="badge bg-warning text-dark">Configured (disabled)</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Map clients to their LITSRMM counterparts. LITSRMM is self-hosted, so
                    both the base URL of your instance and an API key are required &mdash;
                    there is no default host.
                </p>

                <form method="POST" action="{{ route('settings.integrations.litsrmm.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="litsrmm_base_url" class="form-label">Base URL</label>
                        {{-- Shown in clear, unlike the key: an operator has to be able to
                             confirm which host is configured. --}}
                        <input type="url"
                               class="form-control @error('base_url') is-invalid @enderror"
                               name="base_url"
                               id="litsrmm_base_url"
                               value="{{ old('base_url', $litsrmmBaseUrl) }}"
                               placeholder="https://rmm.example.com">
                        @error('base_url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">The root of your LITSRMM instance, without a trailing path.</div>
                    </div>

                    <div class="mb-3">
                        <label for="litsrmm_api_key" class="form-label">API Key</label>
                        {{-- Never rendered back: no value attribute, so the stored key
                             cannot be read off the page or out of its HTML source. --}}
                        <input type="password"
                               class="form-control @error('api_key') is-invalid @enderror"
                               name="api_key"
                               id="litsrmm_api_key"
                               placeholder="{{ $litsrmmHasApiKey ? 'Leave blank to keep current' : 'Enter LITSRMM API key' }}">
                        @error('api_key')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Sent as a bearer token. Stored encrypted and never shown again.</div>
                    </div>

                    <button type="submit" class="btn btn-primary">Save LITSRMM Settings</button>
                </form>

                @if($litsrmmConnectedAt)
                    <div class="mt-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last successful test: {{ $litsrmmConnectedAt }}
                        </small>
                    </div>
                @endif

                <div class="mt-3">
                    <button type="button" class="btn btn-outline-secondary" id="test-litsrmm-btn" onclick="testConnection('litsrmm')">
                        <i class="bi bi-plug me-1"></i>Test Connection
                    </button>
                </div>
                <div id="test-result-litsrmm" class="mt-3" style="display: none;"></div>

                @if($litsrmmAvailable || $litsrmmScheduleEnabled)
                <div class="border-top pt-3 mt-3">
                    @if($litsrmmAvailable)
                    <form method="POST" action="{{ route('settings.integrations.litsrmm.sync-devices') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync all devices
                        </button>
                        <div class="form-text">Creates and updates assets, and LITSRMM seats, for every mapped client.</div>
                    </form>
                    @endif

                    <form method="POST" action="{{ route('settings.integrations.litsrmm.schedule') }}" class="mt-3">
                        @csrf
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1" id="litsrmm_sync_schedule"
                                   {{ $litsrmmScheduleEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="litsrmm_sync_schedule">Sync every 4 hours</label>
                        </div>
                        @if($litsrmmScheduleEnabled && ! $litsrmmAvailable)
                            <p class="text-muted small">Sync every 4 hours is still on. Scheduled sync will run once the integration is configured and enabled.</p>
                        @endif
                        <div class="form-text">Off by default. Switch on after a supervised manual run has been reviewed.</div>
                    </form>
                </div>
                @endif

                @if($litsrmmConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="litsrmm">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="litsrmm_enabled" {{ $litsrmmEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="litsrmm_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off stops all LITSRMM requests, including client lookups on the client page. Credentials are kept so it can be turned back on.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- ScreenConnect (ConnectWise Control) Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-display me-2"></i>ScreenConnect (ConnectWise Control)
                </div>
                @if($screenconnectEnabled && $screenconnectConfigured)
                    <span class="badge bg-success">Active</span>
                @elseif($screenconnectConfigured)
                    <span class="badge bg-warning text-dark">Configured (disabled)</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Receive session events from ScreenConnect (ConnectWise Control) via webhook automations.
                    Used for remote session tracking and asset enrichment.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.screenconnect.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="screenconnect_base_url" class="form-label">Instance URL</label>
                        <input type="text"
                               class="form-control @error('base_url') is-invalid @enderror"
                               id="screenconnect_base_url"
                               name="base_url"
                               value="{{ old('base_url', $screenconnectBaseUrl) }}"
                               placeholder="https://your-instance.screenconnect.com">
                        @error('base_url')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="screenconnect_webhook_secret" class="form-label">Webhook Secret</label>
                        <div class="input-group">
                            <input type="text"
                                   class="form-control font-monospace"
                                   id="screenconnect_webhook_secret"
                                   value="{{ $screenconnectWebhookSecret }}"
                                   placeholder="Click Save to generate"
                                   readonly>
                            @if($screenconnectWebhookSecret)
                            <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('screenconnect_webhook_secret')">
                                <i class="bi bi-clipboard me-1"></i>Copy
                            </button>
                            @endif
                        </div>
                        <div class="form-text">Auto-generated on first save. Used to authenticate incoming webhooks.</div>
                    </div>

                    @if(! $screenconnectWebhookSecret)
                        <input type="hidden" name="generate_secret" value="1">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save &amp; Generate Secret
                        </button>
                    @else
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-lg me-1"></i>Save
                            </button>
                            <button type="submit" class="btn btn-outline-warning" name="generate_secret" value="1"
                                    onclick="return confirm('Regenerate webhook secret? You will need to update the URL in ScreenConnect.')">
                                <i class="bi bi-key me-1"></i>Regenerate Secret
                            </button>
                        </div>
                    @endif
                </form>
                @else
                @include('settings._admin-only')
                @endif

                @if($screenconnectConfigured)
                <div class="mt-3 pt-3 border-top">
                    <button type="button" class="btn btn-outline-info btn-sm" data-bs-toggle="collapse" data-bs-target="#screenconnect-webhook-setup">
                        <i class="bi bi-broadcast me-1"></i>Webhook Setup
                    </button>
                </div>

                <div class="collapse mt-3" id="screenconnect-webhook-setup">
                    <div class="card card-body bg-light">
                        <h6 class="fw-bold mb-2"><i class="bi bi-broadcast me-1"></i>Webhook Setup</h6>
                        <p class="small text-muted mb-2">
                            Configure a ScreenConnect session event trigger to send data to this PSA.
                        </p>

                        <div class="mb-3">
                            <label class="form-label small fw-bold">Webhook URL</label>
                            @if(auth()->user()?->isAdmin())
                            <div class="input-group input-group-sm">
                                <input type="text"
                                       class="form-control font-monospace"
                                       id="screenconnect_webhook_url"
                                       value="{{ url('/api/webhooks/screenconnect/' . $screenconnectWebhookSecret) }}"
                                       readonly>
                                <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('screenconnect_webhook_url')">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>
                            @else
                            @include('settings._admin-value')
                            @endif
                        </div>

                        <ol class="small mb-3">
                            <li>In ScreenConnect, go to <strong>Admin &rarr; Automations</strong>.</li>
                            <li>Click <strong>+ Create Automation</strong> and choose <strong>Session Event</strong>.</li>
                            <li>Set <strong>Event Filter</strong> to:
<pre class="mt-1 mb-1 p-2 bg-white border rounded small">Event.EventType = 'Connected' OR Event.EventType = 'Disconnected' OR Event.EventType = 'ProcessedGuestInfoUpdate'</pre>
                            </li>
                            <li>Add an action with:
                                <ul class="mt-1">
                                    <li><strong>HTTP Method:</strong> <code>POST</code></li>
                                    <li><strong>URL:</strong> paste the <strong>Webhook URL</strong> above</li>
                                    <li><strong>Content Type:</strong> <code>application/json</code></li>
                                    <li><strong>Body:</strong> <code>{*:json}</code></li>
                                </ul>
                            </li>
                            <li>Save the automation.</li>
                        </ol>
                    </div>
                </div>

                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="screenconnect">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="screenconnect_enabled" {{ $screenconnectEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="screenconnect_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Tactical RMM Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-pc-display me-2"></i>Tactical RMM
                </div>
                @if($tacticalConnected)
                    <span class="badge bg-success">Connected</span>
                @elseif($tacticalConfigured)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to Tactical RMM to sync device data (hostname, OS, hardware, online status).
                    Enter your Tactical RMM API URL and API key from
                    <strong>Settings &rarr; Global Settings &rarr; API Keys</strong> in Tactical RMM.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.tactical.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="tactical_api_url" class="form-label">API URL</label>
                        <input type="text"
                               class="form-control @error('api_url') is-invalid @enderror"
                               id="tactical_api_url"
                               name="api_url"
                               value="{{ old('api_url', $tacticalApiUrl) }}"
                               placeholder="https://api-rmm.example.com"
                               required>
                        @error('api_url')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    {{-- psa-6h5r: the web dashboard base, distinct from the API
                         URL above. Optional; when blank, the asset-page
                         "Open in Tactical" link stays hidden. --}}
                    <div class="mb-3">
                        <label for="tactical_web_url" class="form-label">Tactical web dashboard URL <span class="text-muted">(optional)</span></label>
                        <input type="text"
                               class="form-control @error('web_url') is-invalid @enderror"
                               id="tactical_web_url"
                               name="web_url"
                               value="{{ old('web_url', $tacticalWebUrl) }}"
                               placeholder="https://rmm.example.com">
                        @error('web_url')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">
                            The Tactical RMM <strong>dashboard</strong> base (where you log in) — distinct from the API URL above.
                            Used only for the asset-page <em>Open in Tactical</em> link, which is hidden until this is set.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="tactical_api_key" class="form-label">API Key</label>
                        <input type="password"
                               class="form-control @error('api_key') is-invalid @enderror"
                               id="tactical_api_key"
                               name="api_key"
                               placeholder="{{ $tacticalConfigured ? 'Leave blank to keep current' : 'Enter API Key' }}">
                        @error('api_key')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Credentials
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-tactical-btn" onclick="testConnection('tactical')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'tactical'])
                @endif

                <div id="test-result-tactical" class="mt-3" style="display: none;"></div>

                {{-- Webhook health (P1 trust signal) — sourced from tactical_webhooks --}}
                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex align-items-center flex-wrap gap-3 small">
                        <span class="text-muted">
                            <i class="bi bi-activity me-1"></i>Webhook health
                        </span>
                        <span title="Most recent alert webhook received from Tactical">
                            Last alert received:
                            <strong>{{ $tacticalWebhookLastAt ?? 'never' }}</strong>
                        </span>
                        <span title="Alert webhooks successfully processed in the last 24 hours">
                            <i class="bi bi-check-circle text-success me-1"></i>{{ $tacticalWebhookProcessed24h }} processed (24h)
                        </span>
                        @if($tacticalWebhookFailed > 0)
                            <span class="badge bg-danger" title="Webhooks that used up their retries, or alert messages refused because they were not matched to the client of the alert under the same key. A refused 'resolved' message is not counted here. See the logs.">
                                <i class="bi bi-exclamation-triangle me-1"></i>{{ $tacticalWebhookFailed }} failed
                            </span>
                        @endif
                    </div>
                </div>

                @if($tacticalConnected)
                <div class="mt-3 pt-3 border-top d-flex gap-2 flex-wrap">
                    <a href="{{ route('settings.tactical-sites.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Site Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.tactical.sync-devices') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-cloud-arrow-down me-1"></i>Sync Devices
                        </button>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.tactical.sync-scripts') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-terminal me-1"></i>Sync Scripts
                        </button>
                    </form>
                    <button type="button" class="btn btn-outline-info btn-sm" data-bs-toggle="collapse" data-bs-target="#tactical-webhook-setup">
                        <i class="bi bi-broadcast me-1"></i>Webhook Setup
                    </button>
                    <button type="button" class="btn btn-outline-success btn-sm" onclick="tacticalProvisionAlerts(this)">
                        <i class="bi bi-lightning-charge me-1"></i>Provision alert&rarr;ticket
                    </button>
                </div>
                <div id="tactical-provision-result" class="mt-2" style="display: none;"></div>

                <div class="mt-3">
                    @if(auth()->user()?->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.tactical.update') }}" class="d-flex align-items-center gap-2">
                        @csrf
                        <input type="hidden" name="api_url" value="{{ \App\Support\TacticalConfig::get('api_url') }}">
                        <label class="form-label mb-0 small fw-bold">Alert ticket threshold:</label>
                        <select name="alert_min_severity" class="form-select form-select-sm" style="width: 160px;" onchange="this.form.submit()">
                            <option value="error" {{ \App\Support\TacticalConfig::alertMinSeverity() === 'error' ? 'selected' : '' }}>Error only</option>
                            <option value="warning" {{ \App\Support\TacticalConfig::alertMinSeverity() === 'warning' ? 'selected' : '' }}>Warning + Error</option>
                            <option value="info" {{ \App\Support\TacticalConfig::alertMinSeverity() === 'info' ? 'selected' : '' }}>All (incl. Info)</option>
                        </select>
                    </form>
                    @else
                    <p class="text-muted small mb-0">Alert ticket threshold: {{ ['error' => 'Error only', 'warning' => 'Warning + Error', 'info' => 'All (incl. Info)'][\App\Support\TacticalConfig::alertMinSeverity()] ?? '' }}. An administrator sets this.</p>
                    @endif
                </div>

                <div class="collapse mt-3" id="tactical-webhook-setup">
                    <div class="card card-body bg-light">
                        <h6 class="fw-bold mb-2"><i class="bi bi-broadcast me-1"></i>Alert Webhook Setup</h6>
                        <p class="small text-muted mb-2">
                            Configure Tactical RMM to push alert notifications to this PSA.
                            When a check fails or an agent goes overdue, a ticket is created automatically.
                            When the alert resolves, the ticket is resolved.
                        </p>

                        {{-- Step 1: Generate webhook key --}}
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Step 1: Webhook Key</label>
                            @if(session('tactical_webhook_key'))
                                <div class="alert alert-success small mb-2">
                                    <strong>Key generated!</strong> Copy the values below into Tactical. This key will not be shown again.
                                </div>
                            @endif
                            @if(\App\Support\TacticalConfig::get('webhook_key'))
                                <p class="small text-success mb-1"><i class="bi bi-check-circle me-1"></i>Webhook key is configured.</p>
                                @if(auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('settings.integrations.tactical.update') }}" class="d-inline">
                                    @csrf
                                    <input type="hidden" name="api_url" value="{{ \App\Support\TacticalConfig::get('api_url') }}">
                                    <input type="hidden" name="generate_webhook_key" value="1">
                                    <button type="submit" class="btn btn-outline-warning btn-sm"
                                            onclick="return confirm('Generate a new key? The old key will stop working.')">
                                        <i class="bi bi-arrow-clockwise me-1"></i>Regenerate Key
                                    </button>
                                </form>
                                @else
                                @include('settings._admin-only')
                                @endif
                            @else
                                @if(auth()->user()?->isAdmin())
                                <form method="POST" action="{{ route('settings.integrations.tactical.update') }}">
                                    @csrf
                                    <input type="hidden" name="api_url" value="{{ \App\Support\TacticalConfig::get('api_url') }}">
                                    <input type="hidden" name="generate_webhook_key" value="1">
                                    <button type="submit" class="btn btn-primary btn-sm">
                                        <i class="bi bi-key me-1"></i>Generate Webhook Key
                                    </button>
                                </form>
                                @else
                                @include('settings._admin-only')
                                @endif
                            @endif
                        </div>

                        {{-- Step 2: Webhook URL --}}
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Step 2: Create Webhook in Tactical</label>
                            <p class="small mb-2">In Tactical RMM, go to <strong>Settings &rarr; Global Settings &rarr; Web Hooks</strong> and click <strong>Add</strong>.</p>

                            <label class="form-label small">Webhook URL</label>
                            <div class="input-group input-group-sm mb-2">
                                <input type="text" class="form-control font-monospace" id="tactical_webhook_url"
                                       value="{{ url('/api/webhooks/tactical') }}" readonly>
                                <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('tactical_webhook_url')">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>

                            <label class="form-label small">Headers</label>
                            @php
                                $webhookKeyDisplay = session('tactical_webhook_key') ?? '(generate key above first)';
                                $headersJson = json_encode([
                                    'Content-Type' => 'application/json',
                                    'Authorization' => 'Bearer ' . $webhookKeyDisplay,
                                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            @endphp
                            <div class="input-group input-group-sm mb-2">
                                <textarea class="form-control font-monospace small" id="tactical_webhook_headers" rows="4" readonly>{{ $headersJson }}</textarea>
                                <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('tactical_webhook_headers')">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>
                        </div>

                        {{-- Step 3: Create two webhooks --}}
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Step 3: Webhook Body</label>
                            <p class="small mb-2">Create <strong>two</strong> webhooks — one for alert failure and one for alert resolved. Use the same URL and headers for both, but different body payloads:</p>

                            <label class="form-label small">Alert Failure Body <span class="text-muted">(name this webhook "PSA Alert Failure")</span></label>
                            @php
                                $failureBody = json_encode([
                                    'event' => 'alert_failure',
                                    'alert_id' => '{{alert.id}}',
                                    'agent_id' => '{{agent.agent_id}}',
                                    'hostname' => '{{agent.hostname}}',
                                    'monitoring_type' => '{{agent.monitoring_type}}',
                                    'client_name' => '{{client.name}}',
                                    'site_name' => '{{site.name}}',
                                    'alert_message' => '{{alert.message}}',
                                    'alert_type' => '{{alert.alert_type}}',
                                    'severity' => '{{alert.severity}}',
                                    'check_name' => '{{alert.assigned_check}}',
                                    'check_output' => '{{alert.get_result.stdout}}',
                                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            @endphp
                            <div class="input-group input-group-sm mb-3">
                                <textarea class="form-control font-monospace small" id="tactical_failure_body" rows="12" readonly>{{ $failureBody }}</textarea>
                                <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('tactical_failure_body')">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>

                            <label class="form-label small">Alert Resolved Body <span class="text-muted">(name this webhook "PSA Alert Resolved")</span></label>
                            @php
                                $resolvedBody = json_encode([
                                    'event' => 'alert_resolved',
                                    'alert_id' => '{{alert.id}}',
                                    'agent_id' => '{{agent.agent_id}}',
                                    'hostname' => '{{agent.hostname}}',
                                    'monitoring_type' => '{{agent.monitoring_type}}',
                                    'client_name' => '{{client.name}}',
                                    'site_name' => '{{site.name}}',
                                    'alert_message' => '{{alert.message}}',
                                    'alert_type' => '{{alert.alert_type}}',
                                    'severity' => '{{alert.severity}}',
                                    'check_name' => '{{alert.assigned_check}}',
                                    'check_output' => '{{alert.get_result.stdout}}',
                                    'action_stdout' => '{{alert.action_stdout}}',
                                    'action_stderr' => '{{alert.action_stderr}}',
                                    'action_retcode' => '{{alert.action_retcode}}',
                                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            @endphp
                            <div class="input-group input-group-sm mb-2">
                                <textarea class="form-control font-monospace small" id="tactical_resolved_body" rows="12" readonly>{{ $resolvedBody }}</textarea>
                                <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('tactical_resolved_body')">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>
                        </div>

                        {{-- Step 4: Alert Template --}}
                        <div class="mb-0">
                            <label class="form-label small fw-bold">Step 4: Create Alert Template</label>
                            <ol class="small mb-0">
                                <li>In Tactical, go to <strong>Settings &rarr; Alerts Manager</strong> and click <strong>Add</strong>.</li>
                                <li>Name the template (e.g., "PSA Integration").</li>
                                <li>Under <strong>Alert Failure Actions</strong>, select the <strong>"PSA Alert Failure"</strong> webhook.</li>
                                <li>Under <strong>Alert Resolved Actions</strong>, select the <strong>"PSA Alert Resolved"</strong> webhook.</li>
                                <li>Save the template.</li>
                                <li>Apply the template globally via <strong>Settings &rarr; Global Settings &rarr; General &rarr; Alert Template</strong>, or per-client/site/policy as needed.</li>
                            </ol>
                        </div>
                    </div>
                </div>
                @endif

                @if($tacticalConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="tactical">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="tactical_enabled" {{ $tacticalEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="tactical_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Comet Backup --}}
        <div class="card mb-4" id="comet-section">
            <div class="card-header d-flex align-items-center justify-content-between">
                <div>
                    <i class="bi bi-cloud-arrow-up me-2"></i>
                    <strong>Comet Backup</strong>
                </div>
                @if(\App\Support\CometConfig::isConfigured())
                    <span class="badge bg-success">Connected</span>
                @else
                    <span class="badge bg-secondary">Not Configured</span>
                @endif
            </div>
            <div class="card-body">
                @if(\App\Support\CometConfig::isConfigured())
                    <div class="alert alert-success small mb-3">
                        <i class="bi bi-check-circle me-1"></i>
                        Connected to <strong>{{ \App\Support\CometConfig::get('comet_server_url') }}</strong>
                        <button type="button" class="btn btn-outline-secondary btn-sm ms-2" id="test-comet-btn" onclick="testConnection('comet')">
                            Test Connection
                        </button>
                        <div id="test-result-comet" class="mt-2" style="display: none;"></div>
                    </div>
                @endif

                @if(auth()->user()?->isAdmin())
                {{-- Auto-configure from Account Portal --}}
                <div class="mb-3">
                    <label class="form-label">Comet Account API Token</label>
                    <div class="input-group">
                        <input type="password" class="form-control" id="comet_account_token"
                               value="{{ \App\Support\CometConfig::get('comet_account_token') ? '••••••••' : '' }}"
                               placeholder="Paste token from account.cometbackup.com/manage_api_tokens">
                        <button type="button" class="btn btn-primary" onclick="cometAutoConfigure()">
                            <i class="bi bi-gear me-1"></i>{{ \App\Support\CometConfig::isConfigured() ? 'Reconnect' : 'Connect' }}
                        </button>
                    </div>
                    <small class="text-muted">
                        Generate a token at <a href="https://account.cometbackup.com/manage_api_tokens" target="_blank" rel="noopener">account.cometbackup.com/manage_api_tokens</a>.
                        The PSA will automatically discover your server URL and admin credentials.
                    </small>
                    <div id="comet-auto-configure-result" class="mt-2" style="display: none;"></div>
                </div>
                @else
                @include('settings._admin-only')
                @endif

                @if(\App\Support\CometConfig::isConfigured())
                    {{-- Sync --}}
                    <hr>
                    <form action="{{ route('settings.integrations.comet.sync-backup') }}" method="POST" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Backup Usage
                        </button>
                    </form>

                    {{-- Alert toggle --}}
                    <hr>
                    @if(auth()->user()?->isAdmin())
                    <form action="{{ route('settings.integrations.comet.update') }}" method="POST" class="d-inline-flex align-items-center gap-2">
                        @csrf
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="comet_alert_enabled" value="1"
                                   {{ \App\Support\CometConfig::alertsEnabled() ? 'checked' : '' }}
                                   onchange="this.form.submit()">
                            <label class="form-check-label">Create alerts for failed backup jobs</label>
                        </div>
                    </form>
                    @else
                    <p class="text-muted small mb-0">Create alerts for failed backup jobs: {{ \App\Support\CometConfig::alertsEnabled() ? 'on' : 'off' }}. An administrator sets this.</p>
                    @endif

                    {{-- Webhook Setup --}}
                    <hr>
                    <h6><i class="bi bi-broadcast me-1"></i>Webhook Setup</h6>
                    <p class="small text-muted mb-3">
                        Configure Comet to push backup job results to this PSA.
                        The webhook is <strong>required for real-time backup-failure alerts</strong> —
                        without it, failed backups raise no alert here. When a backup job fails, an
                        alert appears on the Alerts page; when the next backup for the same device
                        and protected item succeeds, the alert is resolved automatically.
                    </p>

                    @php $cometWebhookKey = \App\Support\CometConfig::get('comet_webhook_key'); @endphp

                    {{-- Step 1: Webhook Key --}}
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Step 1: Webhook Key</label>
                        @if($cometWebhookKey)
                            <p class="small text-success mb-1"><i class="bi bi-check-circle me-1"></i>Webhook key is configured.</p>
                            @if(auth()->user()?->isAdmin())
                            <form action="{{ route('settings.integrations.comet.update') }}" method="POST" class="d-inline">
                                @csrf
                                <input type="hidden" name="generate_webhook_key" value="1">
                                <button type="submit" class="btn btn-outline-warning btn-sm"
                                        onclick="return confirm('Generate a new key? The old key will stop working.')">
                                    <i class="bi bi-arrow-clockwise me-1"></i>Regenerate Key
                                </button>
                            </form>
                            @else
                            @include('settings._admin-only')
                            @endif
                        @else
                            @if(auth()->user()?->isAdmin())
                            <form action="{{ route('settings.integrations.comet.update') }}" method="POST">
                                @csrf
                                <input type="hidden" name="generate_webhook_key" value="1">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bi bi-key me-1"></i>Generate Webhook Key
                                </button>
                            </form>
                            @else
                            @include('settings._admin-only')
                            @endif
                        @endif
                    </div>

                    @if($cometWebhookKey)
                    {{-- Step 2: Configure in Comet --}}
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Step 2: Create Event Streamer in Comet</label>
                        <p class="small mb-2">In your Comet server admin panel, go to <strong>Settings &rarr; Email &amp; Webhooks &rarr; Custom Webhook</strong>.</p>

                        <label class="form-label small">Webhook URL</label>
                        <div class="input-group input-group-sm mb-2">
                            <input type="text" class="form-control font-monospace" id="comet_webhook_url"
                                   value="{{ url('/api/webhooks/comet') }}" readonly>
                            <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('comet_webhook_url')">
                                <i class="bi bi-clipboard me-1"></i>Copy
                            </button>
                        </div>

                        <label class="form-label small">Authorization Header Value</label>
                        @if(auth()->user()?->isAdmin())
                        <div class="input-group input-group-sm mb-2">
                            <input type="text" class="form-control font-monospace" id="comet_webhook_auth"
                                   value="Bearer {{ $cometWebhookKey }}" readonly>
                            <button type="button" class="btn btn-outline-secondary" onclick="copyToClipboard('comet_webhook_auth')">
                                <i class="bi bi-clipboard me-1"></i>Copy
                            </button>
                        </div>
                        @else
                        @include('settings._admin-value')
                        @endif
                    </div>

                    {{-- Step 3: Event types --}}
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Step 3: Event Configuration</label>
                        <p class="small mb-2">In the webhook streamer settings, configure these options:</p>
                        <ul class="small mb-0">
                            <li>Add a custom header: <code>Authorization</code> with the Bearer value above</li>
                            <li>Enable event type: <strong>Job completed</strong></li>
                            <li>Leave other event types disabled (only job completion is needed)</li>
                        </ul>
                    </div>

                    <div class="alert alert-light border small mb-3">
                        <strong>How it works:</strong> Comet sends a webhook when any job finishes.
                        A backup job ending anywhere in the vendor's failed range (7000&ndash;7999 &mdash;
                        error, timeout, quota exceeded, missed schedule, cancelled, skipped because already
                        running, abandoned, or completed with warnings) creates an <strong>alert</strong> on
                        the Alerts page (severity Error), deduplicated per device + protected item + storage
                        vault. Repeat failures refresh the same alert. A successful backup (5000&ndash;5999)
                        for the same device and protected item auto-resolves it. Restore and retention jobs
                        never raise or resolve backup alerts.
                    </div>

                    {{-- Webhook delivery status: post-deploy, real-traffic proof that recognition works --}}
                    @php
                        $cometLastReceived = \App\Models\Setting::getValue('comet_webhook_last_received_at');
                        $cometLastRecognized = \App\Models\Setting::getValue('comet_webhook_last_recognized_at');
                        $cometLastUnmatched = \App\Models\Setting::getValue('comet_webhook_last_unmatched_at');
                        $cometLastUnmatchedReason = \App\Models\Setting::getValue('comet_webhook_last_unmatched_reason');
                        $cometLastAlert = \App\Models\Setting::getValue('comet_webhook_last_alert_at');
                        $cometStamp = fn (?string $v) => $v
                            ? rescue(fn () => \Illuminate\Support\Carbon::parse($v)->toAppTz()->format('Y-m-d H:i:s T'), $v, false)
                            : 'never';
                    @endphp
                    <div class="mb-0">
                        <label class="form-label small fw-bold mb-1">Webhook Delivery Status</label>
                        <ul class="small mb-1">
                            <li>Last event received: <strong>{{ $cometStamp($cometLastReceived) }}</strong></li>
                            <li>Last job event recognized and routed: <strong>{{ $cometStamp($cometLastRecognized) }}</strong></li>
                            <li>
                                Last unmatched job event: <strong>{{ $cometStamp($cometLastUnmatched) }}</strong>
                                @if($cometLastUnmatched && $cometLastUnmatchedReason)
                                    <span class="text-danger">(reason: {{ $cometLastUnmatchedReason }})</span>
                                @endif
                            </li>
                            <li>Last failure alert raised: <strong>{{ $cometStamp($cometLastAlert) }}</strong></li>
                        </ul>
                        @unless(\App\Support\CometConfig::alertsEnabled())
                            <p class="small text-warning-emphasis mb-1">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Alert creation is switched <strong>off</strong> above — failed backups are
                                not turned into alerts while this stays off.
                            </p>
                        @endunless
                        <p class="small text-muted mb-0">
                            Use these to verify the pipeline against real traffic after setup. "Received"
                            advancing while "recognized" stays put means the event streamer is not sending
                            <em>Job completed</em> events. "Recognized" advances only when a job event was
                            fully understood and routed (alert raised, resolved, non-backup deliberately
                            ignored, a success with nothing to resolve, or a stale out-of-order duplicate
                            deliberately discarded) — on its own it is <em>not</em> an all-clear. If "last
                            unmatched" advances, job events are arriving that this PSA cannot route —
                            backup failures may be going unalerted; check the <code>[Comet Alert]</code>
                            WARNING lines in the log. These stamps prove webhook <strong>delivery and
                            routing</strong> only — they can never prove backups are healthy: a recognized
                            event can be a stale failure that deliberately raises nothing, and with alert
                            creation switched off, successes keep advancing "recognized" while failures
                            raise no alert at all. For whether a device's backups are actually OK, open its
                            Recent Backup Jobs card on the asset page (live job history) or use the backup
                            posture tools. If nothing advances, check the webhook URL and key.
                        </p>
                    </div>
                    @endif

                    {{-- Client mapping is now done per-client on the client detail page via integration cards --}}
                @endif
            </div>
        </div>

        {{-- UniFi Site Manager Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-router me-2"></i>UniFi Site Manager
                </div>
                @if($unifiConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($unifiConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Read-only network telemetry from the UniFi Site Manager cloud API &mdash; WAN/ISP health, device
                    status and site metrics, surfaced as MCP tools for the AI technician. One API key covers every
                    console the UniFi account administers; no per-site network reachability is needed.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>Sign in at <strong>unifi.ui.com</strong> with the account that administers your clients' consoles, and create an API key (<strong>Settings &rarr; Admins &amp; Users &rarr;</strong> your admin <strong>&rarr; Control Plane API Key</strong>).</li>
                        <li>Enter the API Key below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Site Mapping</strong> to map UniFi sites to your clients (or use <strong>Auto-Match by Name</strong>). Mapping a site also records its console, which device reads require.</li>
                        <li>Switch the integration <strong>on</strong> &mdash; it ships off, and telemetry tools are only offered to the AI for mapped clients.</li>
                    </ol>
                </div>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.unifi.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="unifi_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control"
                                   id="unifi_api_key"
                                   name="api_key"
                                   value=""
                                   placeholder="{{ ($unifiConfigured ?? false) ? '••••••••' : 'Enter API key' }}">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="unifi_base_url" class="form-label">Base URL <span class="text-muted">(optional override)</span></label>
                            <input type="url"
                                   class="form-control"
                                   id="unifi_base_url"
                                   name="base_url"
                                   value="{{ $unifiBaseUrl }}"
                                   placeholder="https://api.ui.com">
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save UniFi Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-unifi-btn"
                                onclick="testConnection('unifi')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-unifi" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'unifi', 'result' => true])
                @endif

                @if($unifiConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.unifi-sites.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Site Mapping
                    </a>
                </div>
                @endif

                @if($unifiConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="unifi">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="unifi_enabled" {{ $unifiEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="unifi_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws UniFi tools from MCP &mdash; turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        </div>{{-- /rmm tab --}}

        {{-- ============================================================ --}}
        {{-- LICENSING TAB --}}
        {{-- ============================================================ --}}
        <div class="tab-pane fade" id="licensing" role="tabpanel">

        {{-- Mesh Email Security Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-envelope-check me-2"></i>Mesh Email Security
                </div>
                @if($meshConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($meshHasApiKey ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @elseif($meshKeyUnusable ?? false)
                    {{-- #6213: a stored key the PSA does not send ('0') is set, not missing. --}}
                    <span class="badge bg-warning text-dark">Key unusable</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to Mesh Email Security to sync license counts for billing.
                    Get your API key from the Mesh admin portal under Settings &rarr; API.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.mesh.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="mesh_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control"
                                   id="mesh_api_key"
                                   name="api_key"
                                   value=""
                                   placeholder="{{ ($meshHasApiKey ?? false) ? '••••••••' : (($meshKeyUnusable ?? false) ? 'Stored key is unusable; enter a new one' : 'Enter API key') }}">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="mesh_base_url" class="form-label">Base URL</label>
                            <input type="url"
                                   class="form-control"
                                   id="mesh_base_url"
                                   name="base_url"
                                   value="{{ $meshBaseUrl ?? 'https://hub-us.emailsecurity.app' }}"
                                   placeholder="https://hub-us.emailsecurity.app">
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Mesh Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-mesh-btn"
                                onclick="testConnection('mesh')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-mesh" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'mesh', 'result' => true])
                @endif

                @if($meshConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.mesh-customers.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Customer Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.mesh.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                </div>
                @endif

                {{-- #6342: an unusable stored key keeps the switch, so the page shows
                     the on/off state the refusal texts name. --}}
                @if($meshHasApiKey || ($meshKeyUnusable ?? false))
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="mesh">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="mesh_enabled" {{ $meshEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="mesh_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws Mesh tools from AI triage, the Assistant, and MCP — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- CIPP / Microsoft 365 Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-microsoft me-2"></i>CIPP / Microsoft 365
                </div>
                @if($cippConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($cippConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to CIPP (CyberDrain Improved Partner Portal) to sync M365 license counts.
                    Requires an Azure AD app registration with client credentials.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.cipp.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="cipp_api_url" class="form-label">CIPP API URL</label>
                            <input type="url" class="form-control" id="cipp_api_url" name="api_url"
                                   value="{{ $cippApiUrl ?? '' }}"
                                   placeholder="https://your-cipp.azurewebsites.net">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="cipp_tenant_id" class="form-label">Azure AD Tenant ID</label>
                            <input type="text" class="form-control" id="cipp_tenant_id" name="tenant_id"
                                   value="{{ $cippTenantId ?? '' }}"
                                   placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label for="cipp_client_id" class="form-label">Client ID</label>
                            <input type="text" class="form-control" id="cipp_client_id" name="client_id"
                                   value="{{ $cippClientId ?? '' }}"
                                   placeholder="OAuth client ID">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="cipp_client_secret" class="form-label">Client Secret</label>
                            <input type="password" class="form-control" id="cipp_client_secret" name="client_secret"
                                   value=""
                                   placeholder="{{ ($cippHasSecret ?? false) ? '••••••••' : 'Enter client secret' }}">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="cipp_application_id" class="form-label">Application ID <small class="text-muted">(optional)</small></label>
                            <input type="text" class="form-control" id="cipp_application_id" name="application_id"
                                   value="{{ $cippApplicationId ?? '' }}"
                                   placeholder="Defaults to Client ID">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            @php
                                $cippMcpConnectorPresent = ($cippMcpConnector['state'] ?? 'not_connected') !== 'not_connected';
                            @endphp
                            <label for="cipp_mcp_client_id" class="form-label">MCP Client ID <small class="text-muted">(required for Connect CIPP MCP)</small></label>
                            <input type="text" class="form-control" id="cipp_mcp_client_id" name="mcp_client_id"
                                   value="{{ $cippMcpClientId ?? '' }}"
                                   placeholder="Readonly MCP Access client ID">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="cipp_mcp_client_secret" class="form-label">MCP Client Secret <small class="text-muted">{{ $cippMcpConnectorPresent ? '(only for a Web redirect)' : '(legacy, CIPP < v11)' }}</small></label>
                            <input type="password" class="form-control" id="cipp_mcp_client_secret" name="mcp_client_secret"
                                   value=""
                                   placeholder="{{ ($cippMcpHasSecret ?? false) ? '••••••••' : 'Enter MCP client secret' }}">
                            @if(($cippMcpHasSecret ?? false) && auth()->user()?->isAdmin())
                                <div class="form-check mt-2" id="cipp-mcp-remove-secret">
                                    <input class="form-check-input" type="checkbox" name="remove_mcp_client_secret" value="1" id="cipp_remove_mcp_client_secret">
                                    <label class="form-check-label small" for="cipp_remove_mcp_client_secret">Remove stored MCP client secret</label>
                                    <small class="text-muted d-block">Tick this before connecting through a Mobile/desktop (public) redirect, which must send no secret. Keep the secret for a Web redirect. Takes effect when you save.</small>
                                </div>
                            @endif
                        </div>
                        <div class="col-12 mb-3" id="cipp-mcp-credentials-help">
                            @if($cippMcpConnectorPresent)
                                <small class="text-muted">The CIPP API client with MCP Access that the CIPP MCP connection below signs in through. The Client ID is required; it is used with the stored sign-in to refresh access to CIPP MCP.
                                    @if($cippMcpHasSecret ?? false)
                                        A secret is stored and is sent with the sign-in and every refresh. Web redirect: keep it. Public (Mobile/desktop) redirect: tick <strong>Remove stored MCP client secret</strong> and save first, because a public redirect must send no secret.
                                    @else
                                        No secret is stored, so none is sent: register that app's PSA redirect as a Mobile/desktop (public) redirect, or save the app's secret here and register a Web (confidential) redirect.
                                    @endif
                                </small>
                            @else
                                <small class="text-muted">The MCP Client ID is required for <strong>Connect CIPP MCP</strong>; only the secret is optional. Legacy (CIPP &lt; v11): a secret alone was the app-only MCP sign-in, which CIPP v11 no longer accepts; use <strong>Connect CIPP MCP</strong> below. The curated cipp_* read tools do not need these. Without them, or when the MCP sign-in fails, those tools are answered over the CIPP REST API with the Client ID and secret above.</small>
                            @endif
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="cipp_mcp_backend_host" class="form-label">MCP backend host <small class="text-muted">(CIPP v11+)</small></label>
                            <input type="text" class="form-control" id="cipp_mcp_backend_host" name="mcp_backend_host"
                                   value="{{ $cippMcpBackendHost ?? '' }}"
                                   placeholder="Application ID URI of the CIPP-MCP app">
                            <small class="text-muted">The Application ID URI of the shared CIPP-MCP resource app. The connection asks for <code>&lt;this&gt;/user_impersonation offline_access</code>, plus <code>openid profile</code> at sign-in to learn the signed-in account.</small>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save CIPP Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-cipp-btn"
                                onclick="testConnection('cipp')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-cipp" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'cipp', 'result' => true])
                @endif

                {{-- CIPP MCP delegated connection (CIPP v11+): auth-code + PKCE sign-in, silent refresh. --}}
                @php
                    $cippMcpState = $cippMcpConnector['state'] ?? 'not_connected';
                @endphp
                <div class="mt-3 pt-3 border-top" id="cipp-mcp-connection" data-state="{{ $cippMcpState }}">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                        <strong>CIPP MCP connection</strong>
                        @if($cippMcpState === 'connected')
                            <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Connected</span>
                        @elseif($cippMcpState === 'refresh_failed')
                            <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Refresh failed</span>
                        @else
                            <span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>Not connected</span>
                        @endif
                    </div>
                    @if($cippMcpState === 'not_connected')
                        <p class="small text-muted mb-2">CIPP v11 accepts only a delegated sign-in for MCP. Until one is connected, the curated cipp_* reads are answered over the REST API and CIPP catalog tools are unavailable.</p>
                    @else
                        <p class="small mb-2">
                            Signed in as <strong>{{ $cippMcpConnector['upn'] ?? 'unknown account' }}</strong>
                            since {{ $cippMcpConnector['connected_at'] ?? 'unknown' }}.
                            Access token expires {{ $cippMcpConnector['access_expires_at'] ?? 'unknown' }}; it is refreshed automatically.
                        </p>
                        @if($cippMcpState === 'refresh_failed')
                            <div class="alert alert-danger small py-2 mb-2" role="alert">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Refresh failed at {{ $cippMcpConnector['failed_at'] ?? 'unknown' }}
                                (error code: <code>{{ $cippMcpConnector['error_code'] ?? 'unknown' }}</code>).
                                The stored sign-in no longer works. This is not a CIPP outage. Reconnect to restore MCP.
                            </div>
                        @endif
                    @endif
                    @if(auth()->user()?->isAdmin())
                        <a href="{{ route('auth.cipp-mcp') }}" class="btn btn-outline-primary btn-sm" id="cipp-mcp-connect-btn">
                            <i class="bi bi-box-arrow-in-right me-1"></i>{{ $cippMcpState === 'not_connected' ? 'Connect CIPP MCP' : 'Reconnect CIPP MCP' }}
                        </a>
                        <small class="text-muted d-block mt-1">Sign in as the dedicated CIPP service account, not a personal admin. Requires the MCP Client ID and MCP backend host above, and the PSA callback <code>{{ route('auth.cipp-mcp.callback') }}</code> registered on that app
                            @if($cippMcpHasSecret ?? false)
                                as a <strong>Web</strong> redirect, because an MCP Client Secret is stored and is sent with the sign-in. For a public (Mobile/desktop) redirect, tick <strong>Remove stored MCP client secret</strong> above and save first.
                            @else
                                as a <strong>Mobile/desktop</strong> (public) redirect, or as a Web redirect with the MCP Client Secret saved.
                            @endif
                        </small>
                        {{-- Check setup (card jOWYaBuZ): every Connect prerequisite, one fix line per problem. Admin-only like Connect. --}}
                        <div class="mt-3" id="cipp-setup-check">
                            <form method="POST" action="{{ route('settings.integrations.cipp.check-setup') }}" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary btn-sm" id="cipp-check-setup-btn">
                                    <i class="bi bi-list-check me-1"></i>Check setup
                                </button>
                            </form>
                            <small class="text-muted d-block mt-1">One-time setup, in order: (1) save the Tenant ID, MCP Client ID and MCP backend host (the bare Application ID URI from Entra &rarr; App registrations &rarr; CIPP-MCP &rarr; Expose an API, no <code>/api/...</code>); (2) in Entra &rarr; App registrations &rarr; your MCP client app &rarr; Authentication, add the callback above under {{ ($cippMcpHasSecret ?? false) ? 'Web (an MCP Client Secret is stored, so the PSA signs in as a confidential client; public client flows are not needed)' : 'Mobile and desktop applications and set Allow public client flows to Yes' }}; (3) if your Conditional Access blocks sign-ins from the PSA server (AADSTS53003), use a dedicated CIPP service account excluded from that policy; (4) click Check setup, then Connect CIPP MCP.</small>
                            @if(is_array(session('cipp_setup_check')))
                                <ul class="list-unstyled small mt-2 mb-0" id="cipp-setup-check-results">
                                    @foreach(session('cipp_setup_check') as $line)
                                        @php
                                            [$icon, $color, $word] = match ($line['status'] ?? '') {
                                                'pass' => ['bi-check-circle', 'text-success', 'Pass'],
                                                'fail' => ['bi-x-circle', 'text-danger', 'Fail'],
                                                default => ['bi-question-circle', 'text-warning', "Can't check"],
                                            };
                                        @endphp
                                        <li class="mb-1" data-check="{{ $line['key'] ?? '' }}" data-status="{{ $line['status'] ?? '' }}">
                                            <i class="bi {{ $icon }} {{ $color }} me-1" aria-hidden="true"></i><strong>{{ $word }}</strong>: {{ $line['label'] ?? '' }}. {{ $line['message'] ?? '' }}
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif
                </div>

                @if($cippConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <a href="{{ route('settings.cipp-tenants.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-diagram-3 me-1"></i>Tenant Mapping
                        </a>
                        <form method="POST" action="{{ route('settings.integrations.cipp.sync') }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-outline-success btn-sm">
                                <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                            </button>
                        </form>
                        <button type="button" class="btn btn-outline-success btn-sm" id="cipp-contact-preview-btn"
                                onclick="previewCippSync('contacts')">
                            <i class="bi bi-people me-1"></i>Sync Contacts...
                        </button>
                        <button type="button" class="btn btn-outline-info btn-sm" id="cipp-device-preview-btn"
                                onclick="previewCippSync('devices')">
                            <i class="bi bi-laptop me-1"></i>Sync Devices...
                        </button>
                        <form method="POST" action="{{ route('settings.integrations.cipp.sync-mcp-catalog') }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-tools me-1"></i>Sync MCP Catalog
                            </button>
                        </form>
                    </div>

                    <div class="d-flex flex-column gap-2 mb-2">
                        <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                            @csrf
                            <input type="hidden" name="integration" value="cipp_contact_sync">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                       id="cipp_contact_sync_enabled" {{ ($cippContactSyncEnabled ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                                <label class="form-check-label" for="cipp_contact_sync_enabled">
                                    Auto-sync contacts daily
                                    <small class="text-muted d-block">Syncs M365 users + mailbox size + MFA status at 05:55</small>
                                </label>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                            @csrf
                            <input type="hidden" name="integration" value="cipp_device_sync">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                       id="cipp_device_sync_enabled" {{ ($cippDeviceSyncEnabled ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                                <label class="form-check-label" for="cipp_device_sync_enabled">
                                    Auto-sync devices daily
                                    <small class="text-muted d-block">Syncs Intune devices + Defender state at 05:59</small>
                                </label>
                            </div>
                        </form>
                    </div>

                    <div id="cipp-sync-preview" class="mt-3" style="display:none;">
                        <div id="cipp-sync-preview-loading" class="alert alert-info">
                            <span class="spinner-border spinner-border-sm me-1"></span> Running preview — this may take a moment...
                        </div>
                        <div id="cipp-sync-preview-result" style="display:none;">
                            <div class="alert alert-info mb-2">
                                <strong>Preview:</strong>
                                <span id="cipp-sync-preview-summary"></span>
                            </div>
                            <div id="cipp-sync-preview-details" style="max-height: 300px; overflow-y: auto;"></div>
                            <div id="cipp-sync-preview-errors" class="alert alert-warning mt-2" style="display:none;"></div>
                            <div class="mt-2">
                                <form method="POST" id="cipp-sync-confirm-form" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-success btn-sm">
                                        <i class="bi bi-check-circle me-1"></i>Confirm &amp; Sync
                                    </button>
                                </form>
                                <button type="button" class="btn btn-outline-secondary btn-sm ms-1" onclick="document.getElementById('cipp-sync-preview').style.display='none'">
                                    Cancel
                                </button>
                            </div>
                        </div>
                        <div id="cipp-sync-preview-error" class="alert alert-danger" style="display:none;"></div>
                    </div>
                </div>
                @endif

                @if($cippConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="cipp">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="cipp_enabled" {{ $cippEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="cipp_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws CIPP tools from AI triage, the Assistant, and MCP — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="cipp_mcp">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="cipp_mcp_enabled" {{ ($cippMcpEnabled ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="cipp_mcp_enabled">
                                MCP relay enabled
                                @unless($cippMcpConfigured ?? false)
                                    <small class="text-muted d-block">Requires the MCP Client ID plus its secret or a Connect CIPP MCP sign-in.</small>
                                @endunless
                            </label>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="cipp_mcp_catalog_sync">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="cipp_mcp_catalog_sync_enabled" {{ ($cippMcpCatalogSyncEnabled ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="cipp_mcp_catalog_sync_enabled">
                                Auto-sync MCP catalog weekly
                                @unless($cippMcpConfigured ?? false)
                                    <small class="text-muted d-block">Requires the MCP Client ID plus its secret or a Connect CIPP MCP sign-in.</small>
                                @endunless
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Carbon Connect MCP Card (card PEYvh4NL; mockups design/mockups/settings/carbon-mcp-*.html) --}}
        @php
            $carbonState = $carbonMcp['state'] ?? 'not_connected';
        @endphp
        <div class="card card-static shadow-sm mb-4" id="carbon-mcp-card" data-state="{{ $carbonState }}">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-pc-display me-2"></i>Carbon Connect (MCP)
                </div>
                @if($carbonState === 'connected')
                    <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Connected</span>
                @elseif($carbonState === 'refresh_failed')
                    <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Refresh failed</span>
                @else
                    <span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>Not connected</span>
                @endif
            </div>
            <div class="card-body">
                <p class="small text-muted mb-3">
                    Passes every tool Carbon Connect publishes (product sourcing, configuration, quotes and draft orders) through to staff MCP tokens as <code>carbon_*</code> tools.
                    Each token gets only the Carbon tools granted to it on Settings &gt; MCP tokens. The sign-in requests all five Carbon scopes.
                </p>

                @if(auth()->user()->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.carbon.hardware') }}" class="border rounded p-3 mb-3">
                    @csrf
                    <input type="hidden" name="enabled" value="0">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="enabled" value="1" id="carbon-hardware-enabled"
                            @checked(\App\Support\CarbonHardwareConfig::isEnabled()) @disabled(!\App\Support\CarbonMcpConfig::isLive())>
                        <label class="form-check-label" for="carbon-hardware-enabled">{{ __('carbon_hardware.tenant_switch') }}</label>
                    </div>
                    @unless(\App\Support\CarbonMcpConfig::isLive())
                        <p class="text-muted small">{{ __('carbon_hardware.not_live') }}</p>
                    @endunless
                    <label class="form-label" for="carbon-hardware-country">{{ __('carbon_hardware.country') }}</label>
                    <input class="form-control mb-2" id="carbon-hardware-country" name="country" maxlength="100" required value="{{ \App\Support\CarbonHardwareConfig::country() }}">
                    <button class="btn btn-primary btn-sm">{{ __('carbon_hardware.save') }}</button>
                </form>
                @endif
                @if($carbonState === 'not_connected')
                    <p class="small mb-2" id="carbon-mcp-not-connected">Not connected. No Carbon tools are offered to any token until an admin signs in.</p>
                @else
                    <dl class="row small mb-2" id="carbon-mcp-connection">
                        <dt class="col-sm-3">Connected by</dt>
                        <dd class="col-sm-9">{{ $carbonMcp['connected_by'] ?? 'unknown' }} on {{ $carbonMcp['connected_at'] ?? 'unknown' }}</dd>
                        <dt class="col-sm-3">Scopes</dt>
                        <dd class="col-sm-9" id="carbon-mcp-scopes">
                            @forelse($carbonMcp['scopes'] ?? [] as $scope)
                                <code class="me-1">{{ $scope }}</code>
                            @empty
                                <span class="text-muted">none recorded</span>
                            @endforelse
                        </dd>
                        <dt class="col-sm-3">Access token</dt>
                        <dd class="col-sm-9" id="carbon-mcp-access-token">
                            @if($carbonState === 'refresh_failed')
                                Expires {{ $carbonMcp['access_expires_at'] ?? 'unknown' }}; the last refresh failed (see below).
                            @else
                                Expires {{ $carbonMcp['access_expires_at'] ?? 'unknown' }}; refreshed automatically.
                            @endif
                        </dd>
                        <dt class="col-sm-3">Tool catalogue</dt>
                        <dd class="col-sm-9" id="carbon-mcp-catalogue">
                            {{ $carbonMcpToolCounts['active'] ?? 0 }} active tools ({{ $carbonMcpToolCounts['read_only'] ?? 0 }} read-only, {{ ($carbonMcpToolCounts['active'] ?? 0) - ($carbonMcpToolCounts['read_only'] ?? 0) }} write).
                            Last sync: {{ $carbonMcp['last_sync_at'] ?? 'never' }}.
                        </dd>
                    </dl>
                    @if($carbonState === 'refresh_failed')
                        <div class="alert alert-danger small py-2 mb-2" role="alert">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Refresh failed at {{ $carbonMcp['failed_at'] ?? 'unknown' }}
                            (error code: <code>{{ $carbonMcp['error_code'] ?? 'unknown' }}</code>).
                            The last refresh failed. PSA retries it on the next Carbon call; if it keeps failing, an admin reconnects Carbon.
                        </div>
                    @endif
                @endif

                @if(auth()->user()?->isAdmin())
                    <div class="d-flex flex-wrap gap-2 mb-2">
                        <a href="{{ route('auth.carbon-mcp') }}" class="btn btn-outline-primary btn-sm" id="carbon-mcp-connect-btn">
                            <i class="bi bi-box-arrow-in-right me-1"></i>{{ $carbonState === 'not_connected' ? 'Connect Carbon' : 'Reconnect Carbon' }}
                        </a>
                        @if($carbonState !== 'not_connected')
                            <form method="POST" action="{{ route('settings.integrations.carbon.sync-mcp-catalog') }}" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary btn-sm" id="carbon-mcp-sync-btn">
                                    <i class="bi bi-arrow-repeat me-1"></i>Sync tools now
                                </button>
                            </form>
                            <form method="POST" action="{{ route('auth.carbon-mcp.disconnect') }}" class="d-inline"
                                  onsubmit="return confirm('Sign out of Carbon? PSA clears the local Carbon connection and, where it can, first asks Carbon to revoke the token; the message afterwards says whether Carbon confirmed it. Every carbon_* tool stops working until someone reconnects.');">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger btn-sm" id="carbon-mcp-signout-btn">
                                    <i class="bi bi-box-arrow-right me-1"></i>Sign out
                                </button>
                            </form>
                        @endif
                    </div>
                    <small class="text-muted d-block mb-2">Sign in with the Carbon Connect account PSA should act as. PSA registers itself with Carbon on the first Connect.</small>
                @endif

                <form method="POST" action="{{ route('settings.integrations.toggle') }}" class="border-top pt-3 mt-3">
                    @csrf
                    <input type="hidden" name="integration" value="carbon_mcp">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="enabled" value="1"
                               id="carbon_mcp_enabled" {{ ($carbonMcpEnabled ?? false) ? 'checked' : '' }} onchange="this.form.submit()">
                        <label class="form-check-label" for="carbon_mcp_enabled">
                            Offer Carbon tools on MCP
                            <small class="text-muted d-block">While this is off, or Carbon is not connected, no token can list or call a carbon_* tool and the daily catalogue sync (06:07) is skipped.</small>
                        </label>
                    </div>
                </form>
            </div>
        </div>

        {{-- Huntress EDR/ITDR Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-shield-check me-2"></i>Huntress EDR / ITDR
                </div>
                @if($huntressConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($huntressConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs EDR, ITDR, and SAT license counts from Huntress for billing. Runs daily at 05:00 or on demand.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>In Huntress, create a <strong>user API key</strong> for the Huntress user the PSA should act as. (Huntress has deprecated the account-level API key.)</li>
                        <li>The key carries that user's permissions in Huntress. A read-only user's key gives reads only. Resolving SOC escalations needs a user whose role may resolve them.</li>
                        <li>Enter the API key and API secret below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Organization Mapping</strong> to map Huntress organizations to your clients. Use <strong>Auto-Match by Name</strong> for bulk matching.</li>
                        <li>Only mapped organizations will have their licenses synced. Unmapped organizations are ignored.</li>
                    </ol>
                    <hr class="my-2">
                    <strong>Shared Huntress accounts:</strong> If multiple MSPs share a Huntress account, each MSP maps only their own clients' organizations. Unmapped orgs are skipped during sync.
                </div>

                <form method="POST" action="{{ route('settings.integrations.huntress.update') }}">
                    @csrf

                    @if(auth()->user()?->isAdmin())
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="huntress_api_key" class="form-label">API key</label>
                                <input type="password"
                                       class="form-control"
                                       id="huntress_api_key"
                                       name="api_key"
                                       value=""
                                       placeholder="{{ ($huntressKeyStored ?? false) ? '••••••••' : 'Enter user API key' }}">
                                <div class="form-text">{{ ($huntressKeyStored ?? false) ? 'Saved. Encrypted at rest. Leave blank to keep the saved value.' : 'Encrypted at rest.' }}</div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="huntress_api_secret" class="form-label">API secret</label>
                                <input type="password"
                                       class="form-control"
                                       id="huntress_api_secret"
                                       name="api_secret"
                                       value=""
                                       placeholder="{{ ($huntressSecretStored ?? false) ? '••••••••' : 'Enter user API secret' }}">
                                <div class="form-text">{{ ($huntressSecretStored ?? false) ? 'Saved. Encrypted at rest. Leave blank to keep the saved value.' : 'Encrypted at rest.' }}</div>
                            </div>
                        </div>
                    @else
                        <p class="small text-muted mb-3" id="huntress-key-admin-only">An administrator enters this key.</p>
                    @endif

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="huntress_tactical_org_key_field_id" class="form-label">Tactical client custom field ID (org key)</label>
                            @if(auth()->user()?->isAdmin())
                                <input type="number" min="1" step="1"
                                       class="form-control @error('tactical_org_key_field_id') is-invalid @enderror"
                                       id="huntress_tactical_org_key_field_id"
                                       name="tactical_org_key_field_id"
                                       value="{{ old('tactical_org_key_field_id', $huntressOrgKeyFieldId ?? '') }}">
                            @else
                                {{-- Read-only and unnamed for non-administrators: the field id chooses
                                     which Tactical field huntress_org_key writes, so only an
                                     administrator may change it (updateHuntress refuses with 403). --}}
                                <input type="number" class="form-control" readonly
                                       id="huntress_tactical_org_key_field_id"
                                       aria-describedby="huntress-org-key-admin-only"
                                       value="{{ $huntressOrgKeyFieldId ?? '' }}">
                                <div class="form-text" id="huntress-org-key-admin-only">An administrator sets this.</div>
                            @endif
                            @error('tactical_org_key_field_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            @if (isset($huntressOrgKeyFieldIdUnusable))
                                <div class="form-text text-danger" id="huntress-org-key-field-unusable">
                                    Stored value <code>{{ $huntressOrgKeyFieldIdUnusable }}</code> is not a usable field ID.
                                    @if(auth()->user()?->isAdmin())
                                        Leaving this field blank when saving clears it; enter a valid ID to replace it.
                                    @else
                                        An administrator can clear or replace it.
                                    @endif
                                </div>
                            @endif
                            <div class="form-text">
                                The CLIENT-model custom field in your Tactical RMM that holds each client's
                                Huntress organization key, for the Huntress deploy scripts to read once they are
                                switched to it. You create this field yourself, so its ID is whatever your
                                instance assigned &mdash; find it in
                                Tactical under Settings &rarr; Global Settings &rarr; Custom Fields. Leave blank
                                and writes to it are refused rather than guessed.
                            </div>
                        </div>
                    </div>

                    <p class="small mb-3" id="huntress-resolve-status" role="status">
                        @if(! ($huntressConfigured ?? false))
                            <i class="bi bi-dash-circle text-secondary me-1" aria-hidden="true"></i><strong>Escalation resolution:</strong> unavailable until an API key and API secret are saved. Once saved, who may use it is set per MCP token on Settings &gt; MCP tokens.
                        @elseif(! $huntressEnabled)
                            <i class="bi bi-dash-circle text-secondary me-1" aria-hidden="true"></i><strong>Escalation resolution:</strong> unavailable while the Huntress integration is switched off. Any note below about an earlier key describes what resolve uses once it is switched on.
                        @elseif($huntressResolveUsesEarlierPair ?? false)
                            <i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i><strong>Escalation resolution:</strong> uses the earlier user API key pair (see below), not this key, until an administrator clears it. Available only to MCP tokens granted it on Settings &gt; MCP tokens, and every resolve waits for a person's approval in the cockpit.
                        @else
                            <i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i><strong>Escalation resolution:</strong> uses this key. Available only to MCP tokens granted it on Settings &gt; MCP tokens, and every resolve waits for a person's approval in the cockpit. Huntress refuses it unless this key's user may resolve escalations.
                        @endif
                    </p>

                    @if($huntressEarlierUserPairStored ?? false)
                        <div class="border rounded p-2 px-3 mb-3 small" id="huntress-earlier-user-pair" role="status">
                            @if($huntressEarlierUserPairLoneHalf ?? false)
                                <p class="mb-1"><i class="bi bi-exclamation-triangle-fill text-warning me-1" aria-hidden="true"></i><strong>Part of an earlier user API key pair is still stored.</strong> It is not used. An administrator can clear it here.</p>
                            @elseif(! ($huntressConfigured ?? false))
                                <p class="mb-1"><i class="bi bi-exclamation-triangle-fill text-warning me-1" aria-hidden="true"></i><strong>An earlier user API key pair is still stored.</strong> Resolve is unavailable until an API key and API secret are saved above. Once they are, resolve uses the earlier pair, not the key above, until an administrator clears it here.</p>
                            @else
                                <p class="mb-1"><i class="bi bi-exclamation-triangle-fill text-warning me-1" aria-hidden="true"></i><strong>Earlier user API key still in use for resolve.</strong> This install saved a separate user API key pair for escalation resolution before the card moved to one key pair. Resolve keeps using that earlier pair until an administrator clears it here. Saving a new API key and API secret above changes reads only. Nothing has been deleted.</p>
                            @endif
                            @if(auth()->user()?->isAdmin())
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="clear_user_api_key_pair" value="1" id="huntress_clear_user_api_key_pair">
                                    <label class="form-check-label" for="huntress_clear_user_api_key_pair">Clear the earlier user API key pair</label>
                                    <small class="text-muted d-block">Removes both halves when you save. After that, resolve depends only on the API key and API secret above.</small>
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Huntress Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-huntress-btn"
                                onclick="testConnection('huntress')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-huntress" class="alert mt-2" style="display:none;"></div>
                </form>

                @if(auth()->user()->isAdmin())
                <hr>
                <h6>Signed webhook linking</h6>
                <p class="text-muted small">Separate from API sync and ConnectWise incident intake. Saving credentials does not enable linking unless you select the switch below. Configure the Huntress endpoint only after your administrator approves activation.</p>
                <form method="POST" action="{{ route('settings.integrations.huntress-webhooks.update') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="huntress_webhook_signing_secret" class="form-label">Webhook signing secret</label>
                        <input type="password" class="form-control" id="huntress_webhook_signing_secret"
                               name="signing_secret" value="" maxlength="4096" autocomplete="new-password"
                               placeholder="{{ $huntressWebhookSecretStored ? '••••••••' : 'Enter Svix signing secret' }}">
                        <div class="form-text">{{ $huntressWebhookSecretStored ? 'Secret stored. ' : '' }}Encrypted at rest. Leave blank to preserve the stored secret.</div>
                    </div>
                    <div class="mb-3">
                        <label for="huntress_webhook_account_id" class="form-label">Expected Huntress account ID</label>
                        <input type="text" inputmode="numeric" class="form-control" id="huntress_webhook_account_id"
                               name="account_id" value="{{ $huntressWebhookAccountId }}" maxlength="19"
                               aria-describedby="huntress-account-help huntress-account-result">
                        <div class="form-text" id="huntress-account-help">
                            Use the numeric <code>account.id</code> from <code>GET https://api.huntress.io/v1/account</code>, authenticated with your Huntress API key and secret (HTTP Basic auth). This is the top-level account, not an organization ID, and is not shown on the Huntress webhook page.
                            @if($huntressConfigured ?? false)
                                Detect uses your saved API credentials and fills this field without saving settings or enabling linking. Saving a new account ID or enabling linking verifies it against the API; mismatches are rejected. An unchanged account can still be disabled without API access.
                            @else
                                Save Huntress API credentials above to use Detect, or ask your Huntress account administrator to retrieve <code>account.id</code> using that API endpoint and enter it here.
                            @endif
                        </div>
                        @if($huntressConfigured ?? false)
                            <button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="detect-huntress-account" onclick="detectHuntressAccount(this)">Detect account ID</button>
                        @endif
                        <div id="huntress-account-result" class="form-text" role="status" aria-live="polite"></div>
                    </div>
                    <input type="hidden" name="webhooks_enabled" value="0">
                    <div class="form-check form-switch mb-3">
                        <input type="checkbox" class="form-check-input" id="huntress_webhooks_enabled"
                               name="webhooks_enabled" value="1" @checked($huntressWebhooksEnabled)>
                        <label class="form-check-label" for="huntress_webhooks_enabled">Webhook linking enabled</label>
                        <div class="form-text">Requires a signing secret and expected account ID. Off by default.</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Save Webhook Settings</button>
                </form>
                @endif

                @if($huntressConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.huntress-orgs.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Organization Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.huntress.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                </div>
                @endif

                @if($huntressConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="huntress">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="huntress_enabled" {{ $huntressEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="huntress_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Servosity Backup Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-cloud-check me-2"></i>Servosity Backup
                </div>
                @if($servosityConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($servosityConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs M365 and server backup license counts from Servosity for billing. Runs daily at 05:45 or on demand.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>In the Servosity portal, copy your <strong>API Token</strong>.</li>
                        <li>Enter the token below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Company Mapping</strong> to map Servosity companies to your clients. Use <strong>Auto-Match by Name</strong> for bulk matching.</li>
                        <li>Only mapped companies will have their licenses synced. Unmapped companies are ignored.</li>
                    </ol>
                </div>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.servosity.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="servosity_api_token" class="form-label">API Token</label>
                            <input type="password"
                                   class="form-control"
                                   id="servosity_api_token"
                                   name="api_token"
                                   value=""
                                   placeholder="{{ ($servosityConfigured ?? false) ? '••••••••' : 'Enter API token' }}">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="servosity_base_url" class="form-label">Base URL <small class="text-muted">(optional)</small></label>
                            <input type="url"
                                   class="form-control"
                                   id="servosity_base_url"
                                   name="base_url"
                                   value=""
                                   placeholder="https://api.servosity.com">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="servosity_totp_secret" class="form-label">TOTP Secret <small class="text-muted">(for automated credential creation)</small></label>
                            <input type="password"
                                   class="form-control"
                                   id="servosity_totp_secret"
                                   name="totp_secret"
                                   value=""
                                   placeholder="{{ \App\Support\ServosityConfig::get('totp_secret') ? '••••••••' : 'Base32 secret from authenticator setup' }}">
                            <small class="text-muted">The base32 secret from your authenticator app MFA setup. The TOTP enrollment ID is detected automatically.</small>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Servosity Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-servosity-btn"
                                onclick="testConnection('servosity')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-servosity" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'servosity', 'result' => true])
                @endif

                @if($servosityConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.servosity-companies.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Company Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.servosity.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                    @if($servosityConnectedAt)
                    <small class="text-muted ms-2">Last connected: {{ $servosityConnectedAt }}</small>
                    @endif
                </div>
                @endif

                @if($servosityConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="servosity">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="servosity_enabled" {{ $servosityEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="servosity_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Control D DNS Security Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-shield-lock me-2"></i>Control D DNS Security
                </div>
                @if($controldConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($controldConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs endpoint and router device counts from Control D for billing. Runs daily at 05:10 or on demand.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>In the Control D admin portal, copy your <strong>API Key</strong> (Bearer token).</li>
                        <li>Enter the key below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Organization Mapping</strong> to map Control D sub-organizations to your clients. Use <strong>Auto-Match by Name</strong> for bulk matching (exact, case-insensitive).</li>
                        <li>Only mapped sub-organizations will have their device counts synced. Unmapped sub-orgs are ignored.</li>
                    </ol>
                </div>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.controld.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="controld_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control"
                                   id="controld_api_key"
                                   name="api_key"
                                   value=""
                                   placeholder="{{ ($controldConfigured ?? false) ? '••••••••' : 'Enter API key' }}">
                        </div>
                    </div>

                    <div class="border-top pt-3 mt-2">
                        <h6 class="mb-1">Client Onboarding Defaults</h6>
                        <p class="text-muted small mb-3">
                            Used when a client is onboarded to Control D: the sub-organization is created
                            with the enforced profile below, and its provisioning code is cut with these
                            defaults. All six values are required to onboard; blank analytics or intercept
                            mode refuses rather than adopting vendor defaults.
                            {{-- "Defaults complete", not "Ready": this badge reports only that the six
                                 required values on THIS card are filled in. It says nothing about the
                                 integration being enabled, an API key being stored, Control D having
                                 agreed any of these values exist, or the onboarding verb being granted.
                                 A badge reading "Ready" would be read as all four. --}}
                            @if($controldOnboardingConfigured ?? false)
                                <span class="badge bg-success ms-1">Defaults complete</span>
                            @else
                                <span class="badge bg-secondary ms-1">Incomplete</span>
                            @endif
                            {{-- The caller's own switch (B4), beside the badge on purpose: the badge says
                                 the six values are filled in, this says whether anything may act on them.
                                 Default OFF. The verb and the client-page button are inert while it is off
                                 or while the badge reads Incomplete. --}}
                            @if($controldOnboardingEnabled ?? false)
                                <span class="badge bg-success ms-1"><i class="bi bi-toggle-on me-1"></i>Onboarding enabled</span>
                            @else
                                <span class="badge bg-secondary ms-1"><i class="bi bi-toggle-off me-1"></i>Onboarding off</span>
                            @endif
                        </p>

                        @php
                            // Re-render of the operator's own attempt, for a value that may
                            // not be a string.
                            //
                            // Validation failure flashes input after TrimStrings and
                            // ConvertEmptyStringsToNull normalize it. An array-shaped
                            // `name[]=x` is a shape anything that speaks HTTP can send. All six
                            // rules refuse an array, which is correct — but old() then handed
                            // that array to value="{{ }}", and Blade's e()/htmlspecialchars()
                            // throws on an array. So the GET meant to SHOW the operator why
                            // their submit was rejected returned a 500 instead, and the refusal
                            // became unrecoverable through the UI: the page telling you what to
                            // fix was the page that crashed.
                            //
                            // Only a scalar can be echoed into an attribute. A nonscalar attempt
                            // renders BLANK rather than as the word "Array" — printing "Array"
                            // into an input reads as something the operator typed — and the
                            // @error block beside each field is what reports the refusal.
                            //
                            // Scoped to the six Control D onboarding inputs on purpose: the same
                            // unsafe old() shape is used all over this file and predates this
                            // card. That did not excuse extending it here, and repairing it
                            // everywhere is not this change.
                            // Whether THIS FIELD was flashed by a rejected submit, asked
                            // per field rather than once for the card. The global
                            // ConvertEmptyStringsToNull turns a deliberately emptied
                            // field into null BEFORE the failed validate() flashes it,
                            // so old($key) === null cannot tell a clear from a key that
                            // was never submitted — but the flashed bag itself can, and
                            // array_key_exists() is the question that answers it.
                            // Falling back to the stored value on a FLASHED null would
                            // silently REVERSE the operator's clear — the one contract
                            // this card exists to keep — and their corrected save would
                            // re-persist the value they removed, worst of all for the
                            // field id that arms the deploy trigger. Falling back to ''
                            // on a key that was NEVER flashed is the mirror harm: this
                            // handler is a plain route, an api_key-only POST is a shape
                            // updateControlD() supports on purpose, and a bounce on one
                            // field must not render the five stored-but-unsubmitted ones
                            // blank for the corrective full-form save to then erase.
                            // Another card's bounce flashes its own input and none of
                            // ours, so stored values still render here.
                            $controldFlashed = session()->getOldInput();
                            $controldFlashed = is_array($controldFlashed) ? $controldFlashed : [];

                            $controldOld = static function (string $key, string $stored) use ($controldFlashed): string {
                                $attempted = old($key);

                                if ($attempted === null) {
                                    // A flashed null IS the operator's blank; a key that
                                    // was never flashed was never submitted at all.
                                    return array_key_exists($key, $controldFlashed) ? '' : $stored;
                                }

                                return is_scalar($attempted) ? (string) $attempted : '';
                            };
                        @endphp

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="controld_tactical_client_field_id" class="form-label">Tactical client custom field ID</label>
                                <input type="number" min="1" step="1"
                                       class="form-control @error('tactical_client_field_id') is-invalid @enderror"
                                       id="controld_tactical_client_field_id"
                                       name="tactical_client_field_id"
                                       value="{{ $controldOld('tactical_client_field_id', $controldTacticalFieldId ?? '') }}">
                                @error('tactical_client_field_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                @if (isset($controldNumericUnusable['tactical_client_field_id']))
                                    <div class="form-text text-danger">
                                        Stored value <code>{{ $controldNumericUnusable['tactical_client_field_id'] }}</code>
                                        is not a value onboarding can use. Leaving this field blank when
                                        saving clears the stored value; enter a valid replacement to replace it.
                                    </div>
                                @endif
                                <div class="form-text">
                                    The CLIENT-model custom field in your Tactical RMM that the deploy step
                                    writes the client's Control D provisioning code into. For the deploy
                                    script to receive it, this must be the field named ControlDOrgCode. You create
                                    this field yourself, so its ID is whatever your instance assigned —
                                    find it in Tactical under Settings &rarr; Global Settings &rarr;
                                    Custom Fields. Leave blank and the write is refused rather than
                                    guessed.
                                </div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="controld_tactical_deploy_script_id" class="form-label">Tactical deploy script ID</label>
                                <input type="number" min="1" step="1"
                                       class="form-control @error('tactical_deploy_script_id') is-invalid @enderror"
                                       id="controld_tactical_deploy_script_id"
                                       name="tactical_deploy_script_id"
                                       value="{{ $controldOld('tactical_deploy_script_id', $controldDeployScriptId ?? '') }}">
                                @error('tactical_deploy_script_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                @if (isset($controldNumericUnusable['tactical_deploy_script_id']))
                                    <div class="form-text text-danger">
                                        Stored value <code>{{ $controldNumericUnusable['tactical_deploy_script_id'] }}</code>
                                        is not a value onboarding can use. Leaving this field blank when
                                        saving clears the stored value; enter a valid replacement to replace it.
                                    </div>
                                @endif
                                <div class="form-text">
                                    The Tactical RMM script the onboarding plan's deploy step runs on each
                                    agent it deploys to. The PSA sends the script's own stored argument list,
                                    which must contain <code>@{{client.ControlDOrgCode}}</code>; Tactical fills that
                                    placeholder from the client custom field named ControlDOrgCode (inferred from
                                    Tactical's source), so the deploy works only when the field above is that field. Leave blank and
                                    the deploy step is refused (no Tactical write, no script run).
                                </div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="controld_default_profile_id" class="form-label">Enforced profile ID</label>
                                <input type="text"
                                       class="form-control @error('default_profile_id') is-invalid @enderror"
                                       id="controld_default_profile_id"
                                       name="default_profile_id"
                                       value="{{ $controldOld('default_profile_id', $controldDefaultProfileId ?? '') }}">
                                @error('default_profile_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-text">
                                    Control D profile applied as the new sub-organization's Global Profile.
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label for="controld_code_expiry_days" class="form-label">Code expiry (days)</label>
                                <input type="number" min="1" step="1"
                                       class="form-control @error('code_expiry_days') is-invalid @enderror"
                                       id="controld_code_expiry_days"
                                       name="code_expiry_days"
                                       value="{{ $controldOld('code_expiry_days', $controldCodeExpiryDays ?? '') }}">
                                @error('code_expiry_days')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                @if (isset($controldNumericUnusable['code_expiry_days']))
                                    <div class="form-text text-danger">
                                        Stored value <code>{{ $controldNumericUnusable['code_expiry_days'] }}</code>
                                        is not a value onboarding can use. Leaving this field blank when
                                        saving clears the stored value; enter a valid replacement to replace it.
                                    </div>
                                @endif
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="controld_code_device_limit_headroom" class="form-label">Device limit headroom</label>
                                <input type="number" min="0" step="1"
                                       class="form-control @error('code_device_limit_headroom') is-invalid @enderror"
                                       id="controld_code_device_limit_headroom"
                                       name="code_device_limit_headroom"
                                       value="{{ $controldOld('code_device_limit_headroom', $controldCodeHeadroom ?? '') }}">
                                @error('code_device_limit_headroom')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                @if (isset($controldNumericUnusable['code_device_limit_headroom']))
                                    <div class="form-text text-danger">
                                        Stored value <code>{{ $controldNumericUnusable['code_device_limit_headroom'] }}</code>
                                        is not a value onboarding can use. Leaving this field blank when
                                        saving clears the stored value; enter a valid replacement to replace it.
                                    </div>
                                @endif
                                <div class="form-text">
                                    Added to the client's asset count. 0 admits no extra machines.
                                </div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="controld_code_analytics_level" class="form-label">Analytics level</label>
                                <input type="text"
                                       class="form-control @error('code_analytics_level') is-invalid @enderror"
                                       id="controld_code_analytics_level"
                                       name="code_analytics_level"
                                       value="{{ $controldOld('code_analytics_level', $controldCodeAnalyticsLevel ?? '') }}">
                                @error('code_analytics_level')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-text">Required to onboard. Blank refuses; no vendor default is applied.</div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="controld_code_intercept_mode" class="form-label">Intercept mode</label>
                                <input type="text"
                                       class="form-control @error('code_intercept_mode') is-invalid @enderror"
                                       id="controld_code_intercept_mode"
                                       name="code_intercept_mode"
                                       value="{{ $controldOld('code_intercept_mode', $controldCodeInterceptMode ?? '') }}">
                                @error('code_intercept_mode')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-text">Required to onboard. Blank refuses; no vendor default is applied.</div>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Control D Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-controld-btn"
                                onclick="testConnection('controld')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'controld'])
                @endif

                {{-- Onboarding activation switch: its own form, posting to the shared toggle
                     route as `controld_onboarding`. Separate from the integration master switch
                     below, which governs sync and the read tools; this one governs only whether
                     the staged onboarding verb and the client-page button may act. The controller
                     refuses to turn it on while the defaults above are incomplete. --}}
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="controld_onboarding">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="controld_onboarding_enabled" {{ ($controldOnboardingEnabled ?? false) ? 'checked' : '' }}
                                   {{ ($controldOnboardingConfigured ?? false) || ($controldOnboardingEnabled ?? false) ? '' : 'disabled' }}
                                   onchange="this.form.submit()">
                            <label class="form-check-label" for="controld_onboarding_enabled">
                                Client onboarding enabled
                                <small class="text-muted d-block">Default off. While off, the <code>controld_onboard_client</code> verb and the client-page Onboard button are inert. Requires all six Client Onboarding Defaults. Each onboarding is still a staged proposal approved by a second Admin in the cockpit.</small>
                            </label>
                        </div>
                    </form>
                </div>
                <div id="test-result-controld" class="alert mt-2" style="display:none;"></div>

                @if($controldConnected ?? false)
                <div class="border-top pt-3 mt-3 d-flex gap-2 flex-wrap">
                    <a href="{{ route('settings.controld-orgs.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Organization Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.controld.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.controld.sync-devices') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-pc-display me-1"></i>Sync Devices Now
                        </button>
                    </form>
                </div>

                {{-- Analytics Status --}}
                @if(\App\Support\ControlDConfig::isAnalyticsConfigured())
                <div class="border-top pt-3 mt-3">
                    <span class="text-muted small">
                        <i class="bi bi-activity me-1"></i>DNS Analytics: <strong>{{ \App\Support\ControlDConfig::get('stats_endpoint') }}</strong>
                        <span class="text-success ms-1">(auto-detected)</span>
                    </span>
                </div>
                @endif
                @endif

                @if($controldConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="controld">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="controld_enabled" {{ $controldEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="controld_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws Control D tools from AI triage — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Zorus DNS Security Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-shield-check me-2"></i>Zorus DNS Security
                </div>
                @if($zorusConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($zorusConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs endpoint, filtering, and CyberSight counts from Zorus for billing. Enriches assets with DNS agent data. Runs daily at 05:18 or on demand.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>In the Zorus admin portal, generate an <strong>API Key</strong>.</li>
                        <li>Enter the key below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Customer Mapping</strong> to map Zorus customers to your clients. Use <strong>Auto-Match by Name</strong> for bulk matching (exact, case-insensitive).</li>
                        <li>Only mapped customers will have their endpoint counts and device data synced. Unmapped customers are ignored.</li>
                    </ol>
                </div>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.zorus.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="zorus_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control"
                                   id="zorus_api_key"
                                   name="api_key"
                                   value=""
                                   placeholder="{{ ($zorusConfigured ?? false) ? '••••••••' : 'Enter API key' }}">
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Zorus Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-zorus-btn"
                                onclick="testConnection('zorus')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'zorus'])
                @endif
                <div id="test-result-zorus" class="alert mt-2" style="display:none;"></div>

                @if($zorusConnected ?? false)
                <div class="border-top pt-3 mt-3 d-flex gap-2 flex-wrap">
                    <a href="{{ route('settings.zorus-customers.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Customer Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.zorus.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                    <form method="POST" action="{{ route('settings.integrations.zorus.sync-devices') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-pc-display me-1"></i>Sync Devices Now
                        </button>
                    </form>
                </div>
                @endif

                @if($zorusConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="zorus">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="zorus_enabled" {{ $zorusEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="zorus_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws Zorus tools from AI triage — turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- AppRiver M365 Licensing Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-microsoft me-2"></i>AppRiver (OpenText) M365 Licensing
                </div>
                @if($appriverConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($appriverLoginDropped ?? false)
                    <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Login dropped</span>
                @elseif($appriverConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs M365 subscription seat counts from AppRiver (reseller view). Shows assigned vs total for utilization tracking. Supports seat count changes for onboarding/offboarding. Runs daily at 05:50 or on demand.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>In the <strong>OpenText Cloud Management Portal</strong> (cp.appriver.com), go to <strong>Integrations &gt; API</strong> and create API credentials.</li>
                        <li>Enter the <strong>Client ID</strong> and <strong>Client Secret</strong> below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Customer Mapping</strong> to map AppRiver customers to your clients. Use <strong>Auto-Match by Name</strong> for bulk matching.</li>
                        <li>Only mapped customers will have their subscriptions synced. Unmapped customers are ignored.</li>
                    </ol>
                </div>
                @if($appriverConfigured && $appriverConnected)
                <div class="alert alert-info border small mb-3">
                    <i class="bi bi-info-circle me-1"></i>
                    <strong>CIPP overlap:</strong> AppRiver provides the reseller-side view of M365 licensing (what you purchased and assigned). If you also use CIPP, both coexist — they track different perspectives with separate license records.
                </div>
                @endif

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.appriver.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="appriver_client_id" class="form-label">Client ID</label>
                            <input type="password"
                                   class="form-control"
                                   id="appriver_client_id"
                                   name="client_id"
                                   value=""
                                   placeholder="{{ ($appriverConfigured ?? false) ? '••••••••' : 'Enter Client ID' }}">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="appriver_client_secret" class="form-label">Client Secret</label>
                            <input type="password"
                                   class="form-control"
                                   id="appriver_client_secret"
                                   name="client_secret"
                                   value=""
                                   placeholder="{{ ($appriverConfigured ?? false) ? '••••••••' : 'Enter Client Secret' }}">
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save AppRiver Settings</button>
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif

                @if($appriverConfigured)
                <div class="mt-3 pt-3 border-top">
                    @if($appriverConnected)
                        <a href="{{ route('settings.appriver-customers.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-diagram-3 me-1"></i>Customer Mapping
                        </a>
                        <form method="POST" action="{{ route('settings.integrations.appriver.sync') }}" class="d-inline">
                            @csrf
                            <button type="submit" class="btn btn-outline-success btn-sm">
                                <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                            </button>
                        </form>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="test-appriver-btn"
                                onclick="testConnection('appriver')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                        @if($appriverConnectedAt)
                        <small class="text-muted ms-2">Last connected: {{ $appriverConnectedAt }}</small>
                        @endif
                    @else
                        @if($appriverLoginDropped ?? false)
                        <div class="alert alert-danger small py-2 mb-2" role="alert" id="appriver-login-dropped">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            The AppRiver login has dropped, so the daily license sync cannot run and seat counts will go stale.
                            @if(auth()->user()?->isAdmin())
                            Reconnect below. An alert is open in the Alerts Hub until you do.
                            @else
                            An administrator can reconnect it here. An alert is open in the Alerts Hub until then.
                            @endif
                        </div>
                        @endif
                        @if(auth()->user()?->isAdmin())
                        <a href="{{ route('auth.appriver') }}" class="btn btn-primary btn-sm">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Connect to AppRiver
                        </a>
                        @else
                        <span class="text-muted small">An administrator sets this.</span>
                        @endif
                        @if($appriverConnectedAt)
                        <small class="text-muted ms-2">Last connected: {{ $appriverConnectedAt }}</small>
                        @endif
                        @if(auth()->user()?->isAdmin())
                        <small class="text-muted ms-2">You will be redirected to log in with your AppRiver admin credentials.</small>
                        @endif
                    @endif
                    @if(!empty($appriverManualSync))
                    <div class="small mt-2" id="appriver-manual-sync" data-state="{{ $appriverManualSync['state'] }}">
                        @if($appriverManualSync['state'] === 'success')
                            <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Last manual sync succeeded</span>
                            <span class="text-muted ms-1">{{ $appriverManualSync['finished_at'] ?? 'unknown time' }}: {{ $appriverManualSync['summary'] }}</span>
                        @elseif($appriverManualSync['state'] === 'failed')
                            <span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Last manual sync failed</span>
                            <span class="ms-1">{{ $appriverManualSync['finished_at'] ?? 'unknown time' }}: {{ $appriverManualSync['summary'] }}</span>
                        @elseif($appriverManualSync['overdue'])
                            <span class="badge bg-warning text-dark"><i class="bi bi-question-circle me-1"></i>Manual sync reported no result</span>
                            <span class="ms-1">Started {{ $appriverManualSync['started_at'] ?? 'unknown time' }} and never reported back. Check the log for [AppRiverSync].</span>
                        @else
                            <span class="badge bg-info text-dark"><i class="bi bi-arrow-repeat me-1"></i>Manual sync running</span>
                            <span class="text-muted ms-1">Started {{ $appriverManualSync['started_at'] ?? 'unknown time' }}. Reload for the result.</span>
                        @endif
                    </div>
                    @endif
                    <div id="test-result-appriver" class="alert mt-2" style="display:none;"></div>
                </div>
                @endif

                @if($appriverConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="appriver">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="appriver_enabled" {{ $appriverEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="appriver_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Printix Cloud Print Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-printer me-2"></i>Printix (Tungsten Automation)
                </div>
                @if($printixConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($printixConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Syncs Printix cloud print license counts (user licenses and printing users). Runs daily at 05:52 or on demand.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.printix.update') }}">
                    @csrf
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Client ID</label>
                            <input type="text" class="form-control" name="client_id"
                                   value="{{ \App\Support\PrintixConfig::get('client_id') }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Client Secret</label>
                            <input type="password" class="form-control" name="client_secret"
                                   placeholder="{{ ($printixHasSecret ?? false) ? '••••••••' : '' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Partner ID</label>
                            <input type="text" class="form-control" name="partner_id"
                                   value="{{ $printixPartnerId ?? '' }}" required placeholder="UUID">
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save Printix Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-printix-btn"
                                onclick="testConnection('printix')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-printix" class="alert mt-2" style="display:none;"></div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'printix', 'result' => true])
                @endif

                @if($printixConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.printix-tenants.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Tenant Mapping
                    </a>
                    <form method="POST" action="{{ route('settings.integrations.printix.sync') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync Licenses Now
                        </button>
                    </form>
                </div>
                @endif

                @if($printixConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="printix">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="printix_enabled" {{ $printixEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="printix_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- PowerDMARC Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-envelope-lock me-2"></i>PowerDMARC
                </div>
                @if($powerdmarcConnected ?? false)
                    <span class="badge bg-success">Connected</span>
                @elseif($powerdmarcConfigured ?? false)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Read-only email-authentication visibility from the PowerDMARC platform &mdash; per-domain
                    SPF/DKIM/DMARC status and scores, aggregate (RUA) report summaries and the DNS change timeline,
                    surfaced as MCP tools for the AI technician. One API key covers every domain the PowerDMARC
                    account manages; hosted-record writes are out of scope.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>Sign in at <strong>app.powerdmarc.com</strong> with the account that manages your clients' domains, and create an API token (<strong>profile menu &rarr; API Tokens</strong>).</li>
                        <li>Enter the API Key below and click <strong>Save</strong>, then <strong>Test Connection</strong>.</li>
                        <li>Click <strong>Domain Mapping</strong> to map PowerDMARC domains to your clients (or use <strong>Auto-Match by Name</strong>).</li>
                        <li>Switch the integration <strong>on</strong> &mdash; it ships off, and per-domain tools are only offered to the AI for mapped clients.</li>
                    </ol>
                </div>

                <form method="POST" action="{{ route('settings.integrations.powerdmarc.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="powerdmarc_api_key" class="form-label">API Key</label>
                            {{-- No field-level @error here: every vendor card on this page
                                 posts its own form into the shared default error bag, which is
                                 keyed by field name only. Marking this input invalid on a bare
                                 'api_key' would paint PowerDMARC red with another card's message
                                 (several cards validate the same generic name). The page-level
                                 summary above is the bounce channel for this form. --}}
                            <input type="password"
                                   class="form-control"
                                   id="powerdmarc_api_key"
                                   name="api_key"
                                   value=""
                                   placeholder="{{ ($powerdmarcConfigured ?? false) ? '••••••••' : 'Enter API key' }}">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="powerdmarc_base_url" class="form-label">Base URL <span class="text-muted">(optional override)</span></label>
                            <input type="url"
                                   class="form-control"
                                   id="powerdmarc_base_url"
                                   name="base_url"
                                   value="{{ $powerdmarcBaseUrl }}"
                                   placeholder="https://app.powerdmarc.com">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="powerdmarc_mssp_base_url" class="form-label">MSSP Portal URL <span class="text-muted">(MSSP accounts only)</span></label>
                            <input type="url"
                                   class="form-control"
                                   id="powerdmarc_mssp_base_url"
                                   name="mssp_base_url"
                                   value="{{ $powerdmarcMsspBaseUrl }}"
                                   placeholder="https://yourtenant.powerdmarc.com">
                            <div class="form-text">When set, Domain Mapping lists domains from the MSSP portal (<code>/api/v1/mssp/…</code>) instead of the end-user API — required for MSSP console keys, which cannot list domains on the end-user surface. Leave blank for a direct PowerDMARC account.</div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="powerdmarc_mssp_walk_seconds" class="form-label">MSSP Enumeration Budget <span class="text-muted">(seconds, optional)</span></label>
                            <input type="number"
                                   class="form-control"
                                   id="powerdmarc_mssp_walk_seconds"
                                   name="mssp_walk_seconds"
                                   min="10"
                                   max="600"
                                   value="{{ $powerdmarcMsspWalkSeconds }}"
                                   placeholder="{{ \App\Support\PowerDmarcConfig::DEFAULT_MSSP_WALK_SECONDS }}">
                            <div class="form-text">How long Domain Mapping may spend paging the MSSP listing before it gives up with an error rather than a partial table. The default clears the ~6000-domain ceiling on a normal portal — raise it for a very large account on a slow one, lower it if a proxy in front of this app times out sooner. Blank = default.</div>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Save PowerDMARC Settings</button>
                        <button type="button" class="btn btn-outline-secondary" id="test-powerdmarc-btn"
                                onclick="testConnection('powerdmarc')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                    <div id="test-result-powerdmarc" class="alert mt-2" style="display:none;"></div>
                </form>

                @if($powerdmarcConnected ?? false)
                <div class="mt-3 pt-3 border-top">
                    <a href="{{ route('settings.powerdmarc-domains.index') }}" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-diagram-3 me-1"></i>Domain Mapping
                    </a>
                </div>
                @endif

                @if($powerdmarcConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="powerdmarc">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="powerdmarc_enabled" {{ $powerdmarcEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="powerdmarc_enabled">
                                Integration enabled
                                <small class="text-muted d-block">Turning this off also withdraws PowerDMARC tools from MCP &mdash; turn it back on to restore them.</small>
                            </label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        </div>{{-- /licensing tab --}}

        {{-- ============================================================ --}}
        {{-- COMMUNICATIONS TAB --}}
        {{-- ============================================================ --}}
        <div class="tab-pane fade" id="communications" role="tabpanel">

        {{-- Plivo Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-telephone me-2"></i>Plivo (Phone System)
                </div>
                @if($plivoConnectedAt)
                    <span class="badge bg-success">Connected</span>
                @elseif($plivoAuthId)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Connect to Plivo for inbound/outbound calling and IVR.
                    Get your credentials from
                    <a href="https://console.plivo.com/dashboard/" target="_blank">Plivo Console</a>.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.plivo.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="plivo_auth_id" class="form-label">Auth ID</label>
                            <input type="text"
                                   class="form-control @error('auth_id') is-invalid @enderror"
                                   id="plivo_auth_id"
                                   name="auth_id"
                                   value="{{ old('auth_id', $plivoAuthId) }}"
                                   required>
                            @error('auth_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="plivo_auth_token" class="form-label">Auth Token</label>
                            <input type="password"
                                   class="form-control @error('auth_token') is-invalid @enderror"
                                   id="plivo_auth_token"
                                   name="auth_token"
                                   placeholder="{{ $plivoHasToken ? 'Leave blank to keep current' : 'Enter Auth Token' }}">
                            @error('auth_token')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="plivo_did_number" class="form-label">DID Number</label>
                            <input type="text"
                                   class="form-control @error('did_number') is-invalid @enderror"
                                   id="plivo_did_number"
                                   name="did_number"
                                   value="{{ old('did_number', $plivoDidNumber) }}"
                                   placeholder="14255551234"
                                   required>
                            @error('did_number')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="plivo_app_id" class="form-label">App ID</label>
                            <input type="text"
                                   class="form-control @error('app_id') is-invalid @enderror"
                                   id="plivo_app_id"
                                   name="app_id"
                                   value="{{ old('app_id', $plivoAppId) }}"
                                   required>
                            @error('app_id')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="plivo_webhook_secret" class="form-label">Webhook Secret</label>
                        <input type="password"
                               class="form-control @error('webhook_secret') is-invalid @enderror"
                               id="plivo_webhook_secret"
                               name="webhook_secret"
                               placeholder="{{ $plivoHasWebhookSecret ? 'Leave blank to keep current' : 'Enter Webhook Secret' }}">
                        <div class="form-text">Used to authenticate Plivo webhook callbacks.</div>
                        @error('webhook_secret')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if($plivoConnectedAt)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last connected: {{ $plivoConnectedAt }}
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Credentials
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-plivo-btn" onclick="testConnection('plivo')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'plivo'])
                @endif

                <div id="test-result-plivo" class="mt-3" style="display: none;"></div>

                @if($plivoHasWebhookSecret)
                <div class="border-top pt-3 mt-3">
                    <h6 class="fw-semibold mb-2"><i class="bi bi-link-45deg me-1"></i>Webhook URLs</h6>
                    @if(auth()->user()?->isAdmin())
                    <p class="text-muted small mb-2">Use these URLs when configuring PHLO callback nodes in Plivo Console.</p>
                    @php
                        $webhookBase = url('/api/plivo/' . \App\Support\PlivoConfig::get('webhook_secret'));
                    @endphp
                    <div class="mb-2">
                        <label class="form-label small mb-1">Main Webhook URL</label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control bg-light" readonly value="{{ $webhookBase }}/webhook" id="plivo-webhook-url">
                            <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('plivo-webhook-url').value); this.innerHTML='<i class=\'bi bi-check\'></i>'; setTimeout(() => this.innerHTML='<i class=\'bi bi-clipboard\'></i>', 1500)">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small mb-1">Browser Answer URL</label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control bg-light" readonly value="{{ $webhookBase }}/browser-answer" id="plivo-browser-url">
                            <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('plivo-browser-url').value); this.innerHTML='<i class=\'bi bi-check\'></i>'; setTimeout(() => this.innerHTML='<i class=\'bi bi-clipboard\'></i>', 1500)">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>
                    @else
                    @include('settings._admin-value')
                    @endif
                </div>
                @endif

                @if($plivoAuthId)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="plivo">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="plivo_enabled" {{ $plivoEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="plivo_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>
        {{-- Microsoft Graph (Email) Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-envelope me-2"></i>Microsoft Graph (Email)
                </div>
                @if($graphConnectedAt)
                    <span class="badge bg-success">Connected</span>
                @elseif($graphMailbox)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Read emails from a shared mailbox via Microsoft Graph API.
                    Uses the same Entra app registration as SSO.
                    Requires <strong>Mail.Read</strong> (Application) permission with admin consent in
                    <a href="https://portal.azure.com" target="_blank">Azure Portal</a>.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.graph.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="graph_mailbox" class="form-label">Mailbox Address</label>
                        <input type="email"
                               class="form-control @error('mailbox') is-invalid @enderror"
                               id="graph_mailbox"
                               name="mailbox"
                               value="{{ old('mailbox', $graphMailbox) }}"
                               placeholder="helpdesk@yourcompany.com"
                               required>
                        <div class="form-text">The shared mailbox to monitor for incoming emails.</div>
                        @error('mailbox')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if($graphConnectedAt)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last connected: {{ $graphConnectedAt }}
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Mailbox
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-graph-btn" onclick="testConnection('graph')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'graph'])
                @endif

                <div id="test-result-graph" class="mt-3" style="display: none;"></div>

                <hr class="my-3">

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.graph.update-signature') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="email_signature" class="form-label">Email Signature</label>
                        <textarea class="form-control @error('email_signature') is-invalid @enderror"
                                  id="email_signature"
                                  name="email_signature"
                                  rows="4"
                                  placeholder="e.g. Thanks,&#10;Jane Doe&#10;Acme MSP&#10;(123) 456-7890">{{ old('email_signature', $graphEmailSignature) }}</textarea>
                        @error('email_signature')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">Plain text, appended to all outbound emails from this mailbox. Line breaks are preserved.</div>
                    </div>

                    <div class="form-check mt-3">
                        <input type="checkbox" name="email_auto_ticket" value="1"
                               class="form-check-input" id="email_auto_ticket"
                               {{ $emailAutoTicket ? 'checked' : '' }}>
                        <label class="form-check-label" for="email_auto_ticket">
                            Auto-create tickets from inbound emails
                        </label>
                        <div class="form-text">
                            When enabled, inbound emails from known clients automatically create a new
                            ticket if no existing conversation is found. Emails from unknown senders are
                            never auto-ticketed regardless of this setting. Auto-created tickets default
                            to P3 priority, Incident type, and no assignee — triage manually as needed.
                        </div>
                    </div>

                    {{-- psa-28j4.3: an unwatched support inbox looks exactly like a quiet one. Say so. --}}
                    @if ($emailTriageUnwatched)
                        <div class="alert alert-warning d-flex gap-2 mt-3 mb-0" role="alert">
                            <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
                            <div>
                                <strong>Nobody is triaging inbound email.</strong>
                                Auto-ticketing is off, and no AI technician is being notified about emails that
                                arrive. Inbound support email still lands in PSA, but it creates no ticket and
                                reaches no agent — it will sit unhandled until someone goes looking for it.
                                <div class="mt-2">
                                    Fix this by either re-enabling <em>Auto-create tickets from inbound emails</em>
                                    above, or — to have the AI technician triage each email and decide whether to
                                    open a new ticket or attach it to an existing one — sending the
                                    <code>intake.email_unresolved</code> signal to an MCP destination in
                                    <a href="{{ route('settings.alerts.index') }}" class="alert-link">Settings &rsaquo; Alerts</a>.
                                </div>
                            </div>
                        </div>
                    @endif

                    <button type="submit" class="btn btn-primary mt-3">
                        <i class="bi bi-check-lg me-1"></i>Save Signature
                    </button>
                </form>
                @else
                <p class="text-muted small mb-1">Auto-create tickets from inbound emails: {{ $emailAutoTicket ? 'on' : 'off' }}.</p>
                @if ($emailTriageUnwatched)
                <div class="alert alert-warning d-flex gap-2 mb-2" role="alert">
                    <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
                    <div>
                        <strong>Nobody is triaging inbound email.</strong>
                        Auto-ticketing is off, and no AI technician is being notified about emails that
                        arrive. Inbound support email still lands in PSA, but it creates no ticket and
                        reaches no agent. An administrator can turn on automatic tickets here.
                    </div>
                </div>
                @endif
                @include('settings._admin-only')
                @endif

                @if($graphMailbox)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="graph">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="graph_enabled" {{ $graphEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="graph_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Tier2Tickets / HelpDesk Buttons Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-mouse me-2"></i>Tier2Tickets / HelpDesk Buttons
                </div>
                @if($t2tConfigured)
                    <span class="badge bg-success">Configured</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    ConnectWise Manage API compatibility layer for
                    <a href="https://www.tier2tickets.com" target="_blank">Tier2Tickets</a>.
                    In T2T, select <strong>ConnectWise Manage</strong> as the PSA and enter the API URL and key below.
                </p>

                <div class="mb-3">
                    <label class="form-label">Ticket System API Endpoint (for T2T)</label>
                    <div class="input-group">
                        <input type="text" class="form-control bg-light font-monospace" id="t2t_api_url" value="{{ $t2tApiUrl }}" readonly>
                        <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('t2t_api_url')">
                            <i class="bi bi-clipboard"></i>
                        </button>
                    </div>
                    <div class="form-text">
                        Paste this into T2T's <strong>Ticket System API endpoint</strong> field.
                        Do not include <code>https://</code> — T2T adds the protocol automatically.
                    </div>
                </div>

                @if(session('t2t_generated_key'))
                <div class="alert alert-warning">
                    <i class="bi bi-key me-1"></i>
                    <strong>Ticket System API Key (copy now):</strong>
                    <div class="input-group mt-1">
                        <input type="text" class="form-control font-monospace bg-light" id="t2t_full_key" value="{{ session('t2t_generated_key') }}" readonly>
                        <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('t2t_full_key')">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </div>
                    <small class="d-block mt-1">This key will not be shown again. Paste it into T2T's <strong>Ticket System API Key</strong> field.</small>
                </div>
                @endif

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.t2t.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="t2t_company_id" class="form-label">Company ID</label>
                        <input type="text"
                               class="form-control"
                               id="t2t_company_id"
                               name="company_id"
                               value="{{ $t2tCompanyId }}"
                               placeholder="SoundPSA">
                        <div class="form-text">
                            Used as the CompanyId portion of generated API keys (e.g., <code>{{ $t2tCompanyId }}+pubkey:privatekey</code>).
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="t2t_api_key" class="form-label">Private Key (manual override)</label>
                        <input type="password"
                               class="form-control @error('api_key') is-invalid @enderror"
                               id="t2t_api_key"
                               name="api_key"
                               placeholder="{{ $t2tConfigured ? 'Leave blank to keep current' : 'Generate a key below or enter manually' }}">
                        @error('api_key')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">
                            Only the private key portion (after the <code>:</code>) is stored and validated.
                            Use <strong>Generate</strong> below for the recommended workflow.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="t2t_system_user_id" class="form-label">System User (for audit trail)</label>
                        <select class="form-select" id="t2t_system_user_id" name="system_user_id">
                            <option value="">Auto (first admin user)</option>
                            @foreach($t2tUsers as $user)
                                <option value="{{ $user->id }}" {{ $t2tSystemUserId == $user->id ? 'selected' : '' }}>
                                    {{ $user->name }}{{ !$user->is_active ? ' (Inactive)' : '' }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">
                            T2T-created tickets and status changes are attributed to this user.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="t2t_callback_url" class="form-label">Ticket Notifications Webhook URL</label>
                        <input type="url" class="form-control font-monospace"
                               id="t2t_callback_url"
                               name="callback_url"
                               value="{{ $t2tCallbackUrl }}"
                               placeholder="https://...execute-api.../production/v101/thook/...">
                        <div class="form-text">
                            T2T webhook URL for ticket status change notifications. Found in T2T's ConnectWise integration docs or provided by T2T support.
                        </div>
                    </div>

                    <fieldset class="border rounded p-3 mb-3">
                        <legend class="float-none w-auto px-2 fs-6 text-muted">Reports API</legend>
                        <p class="text-muted small">Reports are read through the API. Without a saved key, the HelpDesk Buttons report tool is not available.</p>
                        <p class="text-muted small">Reading reports needs the view-endpoints, report-history, report-diagnostics and view-instant-replay permissions. The PSA only reads for now; action permissions switch on features as they ship, and a key without them still works.</p>
                        @if(auth()->user()?->isAdmin())
                            <label for="hdb_api_key" class="form-label">API key</label>
                            <input type="password" class="form-control @error('hdb_api_key') is-invalid @enderror"
                                   id="hdb_api_key" name="hdb_api_key" autocomplete="new-password"
                                   placeholder="{{ $hdbApiConfigured ? '••••••••' : 'Not set' }}">
                            @error('hdb_api_key')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Stored encrypted and never shown again.@if($hdbApiConfigured) Leave blank to keep the current key.@endif</div>
                            @if($hdbApiConfigured)
                                <div class="form-check my-2">
                                    <input class="form-check-input" type="checkbox" id="hdb_api_key_clear" name="hdb_api_key_clear" value="1">
                                    <label class="form-check-label" for="hdb_api_key_clear">Clear the stored API key</label>
                                </div>
                            @endif
                            <button type="button" class="btn btn-outline-secondary btn-sm mt-2" onclick="testHdbApiKey(this)">Test saved API key</button>
                            <div id="test-result-hdb-api" class="mt-2" role="status"></div>
                        @endif
                    </fieldset>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Settings
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif

                <hr class="my-3">

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.t2t.generate-key') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-warning"
                            onclick="return confirm('This will replace the current API key. Continue?')">
                        <i class="bi bi-key me-1"></i>Generate New API Key
                    </button>
                    <div class="form-text mt-1">
                        Generates a full <code>CompanyId+PublicKey:PrivateKey</code> string ready to paste into T2T.
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif

                @if($t2tConfigured)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="t2t">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="t2t_enabled" {{ $t2tEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="t2t_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>

        {{-- Huntress Incident Reports Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-shield-exclamation me-2"></i>Huntress Incident Reports
                </div>
                @if($huntressCwConfigured)
                    <span class="badge bg-success">Configured</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Receives Huntress security incident alerts as tickets via ConnectWise-compatible webhooks.
                    Severity mapping: CRITICAL &rarr; P1, HIGH &rarr; P2, LOW &rarr; P3.
                </p>
                <div class="alert alert-light border small mb-3">
                    <strong>Setup:</strong>
                    <ol class="mb-0 ps-3 mt-1">
                        <li>Click <strong>Generate New Credentials</strong> below to create the API key.</li>
                        <li>In Huntress, go to <strong>Integrations &rarr; Add &rarr; ConnectWise Manage</strong>.</li>
                        <li>Copy the four values (Host, Company ID, Public Key, Private Key) into the Huntress form.</li>
                        <li>Huntress will auto-map organizations to your clients by name. Fix any unmatched ones manually.</li>
                        <li>On the <strong>Ticket Routing</strong> step: set Source to <strong>Huntress</strong>. Leave Subtype and Item blank.</li>
                        <li>Skip the <strong>Billing</strong> tab &mdash; license sync is handled by the Licensing integration above, not through CW billing.</li>
                    </ol>
                    <hr class="my-2">
                    <strong>Shared Huntress accounts:</strong> Incidents for unmapped organizations are silently dropped. Only incidents matching your mapped clients create tickets.
                </div>

                @if(session('huntress_cw_generated'))
                @php $hcwKey = session('huntress_cw_generated'); @endphp
                <div class="alert alert-warning">
                    <i class="bi bi-key me-1"></i>
                    <strong>New credentials generated — copy these into the Huntress portal now:</strong>
                    <div class="row mt-2">
                        <div class="col-md-6 mb-2">
                            <label class="form-label small fw-semibold mb-1">ConnectWise Host</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control font-monospace bg-light" id="huntress_cw_host_gen" value="{{ $hcwKey['host'] }}" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_host_gen')">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label class="form-label small fw-semibold mb-1">Company ID</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control font-monospace bg-light" id="huntress_cw_company_gen" value="{{ $hcwKey['company_id'] }}" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_company_gen')">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label class="form-label small fw-semibold mb-1">Public Key</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control font-monospace bg-light" id="huntress_cw_public_gen" value="{{ $hcwKey['public_key'] }}" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_public_gen')">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label class="form-label small fw-semibold mb-1">Private Key</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control font-monospace bg-light" id="huntress_cw_private_gen" value="{{ $hcwKey['private_key'] }}" readonly>
                                <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_private_gen')">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                    <small class="d-block mt-1">The private key will not be shown again after you leave this page.</small>
                </div>
                @endif

                <div class="row mb-3">
                    <div class="col-md-6 mb-2">
                        <label class="form-label">ConnectWise Host</label>
                        <div class="input-group">
                            <input type="text" class="form-control bg-light font-monospace" id="huntress_cw_host" value="{{ $huntressCwHost }}" readonly>
                            <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_host')">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="form-label">Company ID</label>
                        <div class="input-group">
                            <input type="text" class="form-control bg-light font-monospace" id="huntress_cw_company" value="{{ $huntressCwCompanyId }}" readonly>
                            <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_company')">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="form-label">Public Key</label>
                        <div class="input-group">
                            <input type="text" class="form-control bg-light font-monospace" id="huntress_cw_public" value="{{ $huntressCwPublicKey ?: '—' }}" readonly>
                            <button class="btn btn-outline-secondary" type="button" onclick="copyToClipboard('huntress_cw_public')">
                                <i class="bi bi-clipboard"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-6 mb-2">
                        <label class="form-label">Private Key</label>
                        <div class="input-group">
                            <input type="password" class="form-control bg-light font-monospace" id="huntress_cw_private" value="{{ $huntressCwConfigured ? '••••••••••••••••' : '' }}" readonly>
                        </div>
                        <div class="form-text">This is the secret validated by Sound PSA. Masked for security.</div>
                    </div>
                </div>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.huntress-cw.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="huntress_cw_system_user_id" class="form-label">System User (for audit trail)</label>
                        <select class="form-select" id="huntress_cw_system_user_id" name="system_user_id">
                            <option value="">Auto (first admin user)</option>
                            @foreach($huntressCwUsers as $user)
                                <option value="{{ $user->id }}" {{ $huntressCwSystemUserId == $user->id ? 'selected' : '' }}>
                                    {{ $user->name }}{{ !$user->is_active ? ' (Inactive)' : '' }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">
                            Huntress incident tickets and status changes are attributed to this user.
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Settings
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif

                <hr class="my-3">

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.huntress-cw.generate-key') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-warning"
                            onclick="return confirm('This will invalidate current credentials immediately. Huntress will stop sending incidents until you update credentials in the Huntress portal. Continue?')">
                        <i class="bi bi-key me-1"></i>Generate New Credentials
                    </button>
                    <div class="form-text mt-1">
                        Generates ConnectWise Host, Company ID, Public Key, and Private Key ready to paste into the Huntress portal.
                    </div>
                </form>
                @else
                @include('settings._admin-only')
                @endif
            </div>
        </div>

        {{-- Ticket Automation Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header">
                <i class="bi bi-clock-history me-2"></i>Ticket Automation
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('settings.integrations.tickets.update') }}">
                    @csrf
                    <div class="mb-3" style="max-width: 300px;">
                        <label for="auto_close_resolved_days" class="form-label">Auto-close resolved tickets after</label>
                        <div class="input-group input-group-sm">
                            <input type="number"
                                   class="form-control @error('auto_close_resolved_days') is-invalid @enderror"
                                   id="auto_close_resolved_days"
                                   name="auto_close_resolved_days"
                                   value="{{ old('auto_close_resolved_days', $autoCloseResolvedDays ?? 0) }}"
                                   min="0" max="365">
                            <span class="input-group-text">days</span>
                        </div>
                        @error('auto_close_resolved_days')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <div class="form-text">Set to 0 to disable. Tickets in "Resolved" status for longer than this will be automatically closed daily at 6 AM.</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-check-lg me-1"></i>Save
                    </button>
                </form>
            </div>
        </div>

        {{-- Avatars Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header">
                <i class="bi bi-person-circle me-2"></i>Avatars
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Contact avatars are fetched from <a href="https://gravatar.com" target="_blank">Gravatar</a> using their email address.
                    Client logos are fetched from <a href="https://debounce.com/logo-api/" target="_blank">DeBounce</a> using their website domain.
                    No API keys required.
                </p>
                <form method="POST" action="{{ route('settings.integrations.avatars.update') }}">
                    @csrf
                    <div class="mb-3" style="max-width: 300px;">
                        <label for="gravatar_default" class="form-label">Gravatar fallback image</label>
                        <select class="form-select form-select-sm" id="gravatar_default" name="gravatar_default">
                            @foreach(\App\Support\AvatarHelper::GRAVATAR_DEFAULTS as $value => $label)
                                <option value="{{ $value }}" {{ ($gravatarDefault ?? '404') === $value ? 'selected' : '' }}>
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">What to show when a contact has no Gravatar account. "Initials" uses the app's built-in colored initials.</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-check-lg me-1"></i>Save
                    </button>
                </form>
            </div>
        </div>

        </div>{{-- /communications tab --}}

        {{-- ============================================================ --}}
        {{-- AI & AUTOMATION TAB --}}
        {{-- ============================================================ --}}
        <div class="tab-pane fade" id="ai" role="tabpanel">

        {{-- ================================================================ --}}
        {{-- AI orientation banner + grouping (psa-bv2j).                     --}}
        {{-- Presentation only — every card below keeps its own form/route/  --}}
        {{-- setting keys. This groups the panels and explains which         --}}
        {{-- PSA-native features GC Chet supersedes so they can be cleanly    --}}
        {{-- turned off.                                                      --}}
        {{-- ================================================================ --}}
        <div class="alert alert-light border mb-4">
            <div class="d-flex gap-3">
                <i class="bi bi-robot fs-4 text-primary"></i>
                <div>
                    <h5 class="mb-1">AI &amp; Automation</h5>
                    <p class="small mb-2">
                        Everything here runs on the <strong>AI Provider</strong> key in the Foundation group below.
                        These features are <strong>PSA-native</strong> — they work on their own, with no Gas City required,
                        so you can run Sound PSA standalone.
                    </p>
                    <p class="small mb-0">
                        <i class="bi bi-arrow-left-right me-1 text-warning"></i>
                        <strong>Running GC Chet?</strong> GC Chet is the external Gas City AI agent that connects through the
                        <a href="{{ route('settings.mcp-tokens.index') }}">MCP token surface</a> and works tickets and Teams
                        chat as an autonomous junior technician. When Chet is your primary AI, the PSA-native features it
                        <strong>supersedes</strong> (group 3, flagged below) become redundant — turn them off so two
                        assistants don't act on the same ticket.
                    </p>
                </div>
            </div>
        </div>

        {{-- Group 1 · Foundation ------------------------------------------- --}}
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
            <h6 class="text-uppercase small fw-bold text-muted mb-0">1 &middot; Foundation</h6>
            <span class="text-muted small">The provider key and speech-to-text every other AI feature builds on.</span>
        </div>

        {{-- AI Provider Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-robot me-2"></i>AI Provider
                </div>
                @if($aiConnectedAt)
                    <span class="badge bg-success">Connected</span>
                @elseif($aiHasKey)
                    <span class="badge bg-warning text-dark">Not tested</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Configure an AI provider for ticket triage, thread matching, and other intelligent features.
                    Get an API key from
                    <a href="https://console.anthropic.com/" target="_blank">Anthropic</a> or
                    <a href="https://platform.openai.com/" target="_blank">OpenAI</a>.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.ai.update') }}">
                    @csrf

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="ai_provider" class="form-label">Provider</label>
                            <select class="form-select @error('provider') is-invalid @enderror"
                                    id="ai_provider"
                                    name="provider"
                                    onchange="updateAiModelPlaceholder()">
                                <option value="anthropic" {{ old('provider', $aiProvider) === 'anthropic' ? 'selected' : '' }}>Claude (Anthropic)</option>
                                <option value="openai" {{ old('provider', $aiProvider) === 'openai' ? 'selected' : '' }}>OpenAI</option>
                            </select>
                            @error('provider')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="ai_api_key" class="form-label">API Key</label>
                            <input type="password"
                                   class="form-control @error('api_key') is-invalid @enderror"
                                   id="ai_api_key"
                                   name="api_key"
                                   placeholder="{{ $aiHasKey ? 'Leave blank to keep current' : 'Enter API Key' }}">
                            @error('api_key')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="ai_model" class="form-label">
                            Model
                            <small class="text-muted">(leave blank for default)</small>
                        </label>
                        <input type="text"
                               class="form-control @error('model') is-invalid @enderror"
                               id="ai_model"
                               name="model"
                               value="{{ old('model', $aiModel) }}"
                               placeholder="{{ \App\Support\AiConfig::defaultModel($aiProvider) }}">
                        @error('model')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3">
                        <label for="ai_reply_guidelines" class="form-label">
                            Reply Guidelines
                            <small class="text-muted">(optional)</small>
                        </label>
                        <textarea class="form-control @error('reply_guidelines') is-invalid @enderror"
                                  id="ai_reply_guidelines"
                                  name="reply_guidelines"
                                  rows="4"
                                  maxlength="2000"
                                  placeholder="e.g., Always greet clients by first name. Keep responses concise. Sign off with 'Best regards' followed by 'The Acme Team'.">{{ old('reply_guidelines', $aiReplyGuidelines) }}</textarea>
                        <div class="form-text">Communication style guidelines for AI-drafted replies. The AI will follow these when generating client-facing emails.</div>
                        @error('reply_guidelines')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if($aiConnectedAt)
                    <div class="mb-3">
                        <small class="text-muted">
                            <i class="bi bi-check-circle text-success me-1"></i>Last connected: {{ $aiConnectedAt }}
                        </small>
                    </div>
                    @endif

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Settings
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-ai-btn" onclick="testConnection('ai')">
                            <i class="bi bi-plug me-1"></i>Test Connection
                        </button>
                    </div>
                </form>
                @else
                @include('settings._admin-only', ['test' => 'ai'])
                @endif

                <div id="test-result-ai" class="mt-3" style="display: none;"></div>

                @if($aiHasKey)
                <div class="border-top pt-3 mt-3">
                    <form method="POST" action="{{ route('settings.integrations.toggle') }}">
                        @csrf
                        <input type="hidden" name="integration" value="ai">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1"
                                   id="ai_enabled" {{ $aiEnabled ? 'checked' : '' }} onchange="this.form.submit()">
                            <label class="form-check-label" for="ai_enabled">Integration enabled</label>
                        </div>
                    </form>
                </div>
                @endif
            </div>
        </div>
        {{-- Call Transcription Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-file-earmark-text me-2"></i>Call Transcription
                </div>
                @if($transcriptionConfigured)
                    <span class="badge bg-success">Configured</span>
                @else
                    <span class="badge bg-secondary">Not configured</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Transcribe call recordings using OpenAI Whisper (speech-to-text), then analyze with your configured AI provider above.
                    @if($aiProvider === 'openai' && $aiHasKey)
                        <br><i class="bi bi-info-circle me-1"></i>Your AI provider is OpenAI, so Whisper will use that key automatically. A dedicated key below is optional.
                    @else
                        Requires an OpenAI API key for Whisper (separate from your AI provider above).
                    @endif
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.transcription.update') }}">
                    @csrf

                    <div class="mb-3">
                        <label for="openai_api_key" class="form-label">OpenAI API Key (for Whisper)</label>
                        <input type="password"
                               class="form-control @error('openai_api_key') is-invalid @enderror"
                               id="openai_api_key"
                               name="openai_api_key"
                               placeholder="{{ $transcriptionHasKey ? 'Leave blank to keep current' : 'Enter OpenAI API Key' }}">
                        @if($aiProvider === 'openai' && $aiHasKey)
                            <div class="form-text">Optional — falls back to your AI provider key above.</div>
                        @else
                            <div class="form-text">Required for Whisper speech-to-text. Get one at <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com</a>.</div>
                        @endif
                        @error('openai_api_key')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="form-check mb-3">
                        <input type="checkbox" name="auto_transcribe" value="1"
                               class="form-check-input" id="auto_transcribe"
                               {{ $transcriptionAutoEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="auto_transcribe">
                            Auto-transcribe calls with recordings
                        </label>
                        <div class="form-text">
                            When enabled, calls with recordings are automatically transcribed after the recording webhook arrives.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="min_seconds" class="form-label">
                            Minimum Duration (seconds)
                            <small class="text-muted">(skip short calls)</small>
                        </label>
                        <input type="number"
                               class="form-control @error('min_seconds') is-invalid @enderror"
                               id="min_seconds"
                               name="min_seconds"
                               value="{{ old('min_seconds', $transcriptionMinSeconds) }}"
                               min="0" max="3600"
                               style="max-width: 120px">
                        <div class="form-text">Calls shorter than this are skipped when auto-transcribing. Default: 30.</div>
                        @error('min_seconds')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Save Settings
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="test-transcription-btn" onclick="testConnection('transcription')">
                            <i class="bi bi-plug me-1"></i>Test Whisper
                        </button>
                    </div>
                </form>
                @else
                <p class="text-muted small">Auto-transcribe calls with recordings: {{ $transcriptionAutoEnabled ? 'on' : 'off' }}. Minimum duration: {{ $transcriptionMinSeconds }} seconds.</p>
                @include('settings._admin-only', ['test' => 'transcription'])
                @endif

                <div id="test-result-transcription" class="mt-3" style="display: none;"></div>
            </div>
        </div>

        {{-- Group 2 · Ticket intelligence (PSA-native) -------------------- --}}
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3 mt-4">
            <h6 class="text-uppercase small fw-bold text-muted mb-0">2 &middot; Ticket intelligence</h6>
            <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle">PSA-native</span>
            <span class="text-muted small">Enriches and assists on tickets. Works standalone and complements GC Chet — not superseded by it.</span>
        </div>

        {{-- AI Ticket Triage Card --}}
        <div class="card card-static shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-robot me-2"></i>AI Ticket Triage
                </div>
                @if($triageEnabled ?? false)
                    <span class="badge bg-success">Enabled</span>
                @else
                    <span class="badge bg-secondary">Disabled</span>
                @endif
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">
                    Automatically classifies, enriches, and prepares new tickets for technician review using your configured AI provider.
                    Deterministic stages (junk filter, contact resolution, asset matching) work without AI.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.triage.update') }}">
                    @csrf

                    <div class="form-check mb-2">
                        <input type="checkbox" name="triage_enabled" value="1"
                               class="form-check-input" id="triage_enabled"
                               {{ ($triageEnabled ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label" for="triage_enabled">
                            <strong>Enable AI Triage</strong>
                        </label>
                    </div>

                    <div class="form-check mb-2">
                        <input type="checkbox" name="triage_auto_new_tickets" value="1"
                               class="form-check-input" id="triage_auto_new"
                               {{ ($triageAutoNew ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label" for="triage_auto_new">
                            Auto-triage new tickets
                        </label>
                        <div class="form-text">Run the triage pipeline automatically when a ticket is created.</div>
                    </div>

                    <div class="form-check mb-2">
                        <input type="checkbox" name="triage_auto_review" value="1"
                               class="form-check-input" id="triage_auto_review"
                               {{ ($triageAutoReview ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label" for="triage_auto_review">
                            Auto-review open tickets
                        </label>
                        <div class="form-text">Periodically review open tickets for status updates and auto-assign unassigned tickets.</div>
                    </div>

                    <div class="mb-3 ms-4" style="max-width: 250px;">
                        <label for="triage_review_frequency" class="form-label">Review frequency</label>
                        <div class="input-group input-group-sm">
                            <input type="number"
                                   class="form-control"
                                   id="triage_review_frequency"
                                   name="triage_review_frequency_minutes"
                                   value="{{ old('triage_review_frequency_minutes', $triageReviewFrequency ?? 60) }}"
                                   min="5" max="1440" step="5">
                            <span class="input-group-text">minutes</span>
                        </div>
                        <div class="form-text">How often to run the auto-review. Default: 60 minutes.</div>
                    </div>

                    <div class="form-check mb-2 ms-4">
                        <input type="checkbox" name="triage_review_auto_close" value="1"
                               class="form-check-input" id="triage_review_auto_close"
                               {{ ($triageReviewAutoClose ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label" for="triage_review_auto_close">
                            Auto-close resolved/junk tickets
                        </label>
                        <div class="form-text">When enabled, tickets assessed as resolved or junk above the confidence threshold are automatically closed.</div>
                    </div>

                    <div class="mb-3 ms-4" style="max-width: 250px;">
                        <label for="triage_review_threshold" class="form-label">
                            Auto-close confidence threshold
                        </label>
                        <div class="input-group input-group-sm">
                            <input type="number"
                                   class="form-control"
                                   id="triage_review_threshold"
                                   name="triage_review_auto_close_threshold"
                                   value="{{ old('triage_review_auto_close_threshold', $triageReviewThreshold ?? 80) }}"
                                   min="50" max="100" step="5">
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-text">Higher = more conservative (fewer auto-closes). 80% is recommended.</div>
                    </div>

                    <div class="mb-3">
                        <label for="triage_default_assignee" class="form-label">Default Assignee</label>
                        <select name="triage_default_assignee_id" class="form-select form-select-sm" id="triage_default_assignee" style="max-width: 250px;">
                            <option value="">None</option>
                            @foreach($users ?? [] as $u)
                                <option value="{{ $u->id }}" {{ ($triageDefaultAssignee ?? '') == $u->id ? 'selected' : '' }}>
                                    {{ $u->name }}{{ !$u->is_active ? ' (Inactive)' : '' }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">Fallback assignee when the client has no primary technician.</div>
                    </div>

                    <div class="mb-3">
                        <label for="triage_system_user" class="form-label">System User (AI Actor)</label>
                        <select name="triage_system_user_id" class="form-select form-select-sm" id="triage_system_user" style="max-width: 250px;">
                            <option value="">First user (default)</option>
                            @foreach($users ?? [] as $u)
                                <option value="{{ $u->id }}" {{ ($triageSystemUser ?? '') == $u->id ? 'selected' : '' }}>
                                    {{ $u->name }}{{ !$u->is_active ? ' (Inactive)' : '' }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">The user identity that AI triage uses for notes and status changes.</div>
                    </div>

                    {{-- Pipeline Stages --}}
                    <hr>
                    <h6 class="fw-bold mb-3">Pipeline Stages</h6>
                    <p class="text-muted small mb-3">Disable individual stages. Deterministic stages (contact resolution, junk filter, asset assignment) work without AI.</p>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_contact_resolution" id="triage_stage_contact_resolution" value="1" @checked($triageStages['contact_resolution'] ?? true)>
                                <label class="form-check-label" for="triage_stage_contact_resolution">Contact Resolution</label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_junk_filter" id="triage_stage_junk_filter" value="1" @checked($triageStages['junk_filter'] ?? true)>
                                <label class="form-check-label" for="triage_stage_junk_filter">Junk Filter</label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_classification" id="triage_stage_classification" value="1" @checked($triageStages['classification'] ?? true)>
                                <label class="form-check-label" for="triage_stage_classification">Classification</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_asset_assignment" id="triage_stage_asset_assignment" value="1" @checked($triageStages['asset_assignment'] ?? true)>
                                <label class="form-check-label" for="triage_stage_asset_assignment">Asset Assignment</label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_technical_triage" id="triage_stage_technical_triage" value="1" @checked($triageStages['technical_triage'] ?? true)>
                                <label class="form-check-label" for="triage_stage_technical_triage">Technical Triage</label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="triage_stage_conversation_review" id="triage_stage_conversation_review" value="1" @checked($triageStages['conversation_review'] ?? true)>
                                <label class="form-check-label" for="triage_stage_conversation_review">Conversation Review</label>
                            </div>
                        </div>
                    </div>

                    {{-- Advanced Settings --}}
                    <hr>
                    <h6 class="fw-bold mb-3">Advanced</h6>

                    <div class="mb-3" style="max-width: 250px;">
                        <label for="triage_model" class="form-label">AI Model Override</label>
                        <input type="text" class="form-control form-control-sm" id="triage_model" name="triage_model"
                               value="{{ old('triage_model', $triageModel ?? '') }}"
                               placeholder="{{ \App\Support\AiConfig::model() }}">
                        <div class="form-text">Leave blank to use the default AI model.</div>
                    </div>

                    <div class="mb-3" style="max-width: 250px;">
                        <label for="triage_max_tokens" class="form-label">Max Tokens per Run</label>
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="triage_max_tokens" name="triage_max_tokens_per_run"
                                   value="{{ old('triage_max_tokens_per_run', $triageMaxTokens ?? 200000) }}"
                                   min="10000" max="1000000" step="10000">
                            <span class="input-group-text">tokens</span>
                        </div>
                        <div class="form-text">Token budget (input + output) per triage run. Default: 200,000.</div>
                    </div>

                    <div class="mb-3" style="max-width: 250px;">
                        <label for="triage_daily_tokens" class="form-label">Daily Token Limit</label>
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="triage_daily_tokens" name="triage_daily_token_limit"
                                   value="{{ old('triage_daily_token_limit', $triageDailyTokens ?? 2000000) }}"
                                   min="100000" max="50000000" step="100000">
                            <span class="input-group-text">tokens</span>
                        </div>
                        <div class="form-text">Daily ceiling across all triage runs. Default: 2,000,000.</div>
                    </div>

                    <div class="mb-3" style="max-width: 250px;">
                        <label for="triage_batch_size" class="form-label">Review Batch Size</label>
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="triage_batch_size" name="triage_review_batch_size"
                                   value="{{ old('triage_review_batch_size', $triageBatchSize ?? 20) }}"
                                   min="1" max="100">
                            <span class="input-group-text">tickets</span>
                        </div>
                        <div class="form-text">Max tickets per auto-review cron run. Default: 20.</div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Triage Settings
                    </button>
                </form>
                @else
                <p class="text-muted small mb-0" id="triage-admin-only">An administrator sets this.</p>
                @endif
            </div>
        </div>

        {{-- AI Assistant Card --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-chat-dots me-2"></i>AI Assistant
                    {{-- psa-e317t: the badge reports what is actually HAPPENING, which is
                         not the same as what the switch below says. "Switched on but
                         cannot run" is a real state and gets its own badge rather than
                         being flattened into either neighbour. --}}
                    @if($assistantActive)
                        <span class="badge bg-success ms-2">Active</span>
                    @elseif($assistantIntent)
                        <span class="badge bg-warning text-dark ms-2">Not running</span>
                    @else
                        <span class="badge bg-secondary ms-2">Disabled</span>
                    @endif
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    The AI Assistant provides contextual chat on ticket and client pages. Requires Anthropic AI provider.
                </p>

                {{-- psa-uw2o.4 / psa-uw2o.3: the operator decides at this checkbox, not in
                     docs/INSTALL.md. The Assistant is not read-only, and that was previously
                     stated nowhere an operator would look. --}}
                <div class="alert alert-warning small py-2">
                    <i class="bi bi-pencil-square me-1"></i>
                    {{-- psa-uw2o.7/.8: name the control the operator can actually find. It is
                         labelled "Emergency stop" in this UI; "kill switch" is only the internal
                         setting key, and calling it "global" overstates its reach — its own card
                         says it does not cover the triage lane either. --}}
                    <strong>This assistant can write.</strong> In a ticket or client conversation it can
                    create tickets and add notes. Those take effect immediately and are not held for
                    approval, and the <em>Emergency stop</em> below does not cover this assistant —
                    this toggle is what stops it.
                </div>

                {{-- psa-e317t: ELIGIBILITY, reported separately from the switch below.
                     Folding it into the checkbox is what let this card silently rewrite
                     the operator's stored choice. --}}
                @unless($assistantEligible)
                    <div class="alert alert-danger small py-2" data-assistant-eligibility>
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <strong>This assistant cannot run with the current AI settings.</strong>
                        @if(! \App\Support\AiConfig::isConfigured())
                            No AI provider is configured — add an Anthropic API key in the
                            <em>AI Provider</em> card above.
                        @else
                            The AI provider is set to <strong>{{ \App\Support\AiConfig::provider() }}</strong>,
                            and this assistant's tool loop is Anthropic-only. Switch the provider to
                            Anthropic in the <em>AI Provider</em> card above.
                        @endif
                        The switch below records what you want; it takes effect once this is fixed.
                    </div>
                @endunless

                <form method="POST" action="{{ route('settings.integrations.assistant.update') }}">
                    @csrf
                    <div class="form-check form-switch mb-3">
                        {{-- psa-e317t: renders STORED OPERATOR INTENT, never the composite
                             isEnabled(). Rendering the composite meant an ineligible install
                             showed this box unticked despite the operator having switched it
                             on — and since browsers omit unchecked boxes from the POST, simply
                             saving this card wrote that back as '0'. --}}
                        <input class="form-check-input" type="checkbox" id="assistant_enabled" name="assistant_enabled" {{ $assistantIntent ? 'checked' : '' }}>
                        <label class="form-check-label" for="assistant_enabled"><strong>Enable AI Assistant</strong></label>
                        <div class="form-text">
                            Unticking this refuses the assistant endpoints outright, not just the on-screen
                            chat — existing conversations stay visible on their tickets as history.
                            This records your choice; the assistant also needs the Anthropic provider to run.
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-auto">
                            <label for="assistant_max_messages" class="form-label">Messages per Conversation</label>
                            <input type="number" class="form-control form-control-sm" id="assistant_max_messages" name="assistant_max_messages"
                                   value="{{ old('assistant_max_messages', $assistantMaxMessages) }}"
                                   min="10" max="500" style="width: 120px;">
                            <div class="form-text">Max messages before requiring a new conversation. Default: 50.</div>
                        </div>
                        <div class="col-auto">
                            <label for="assistant_daily_token_limit" class="form-label">Daily Token Limit (per user)</label>
                            <div class="input-group input-group-sm" style="width: 200px;">
                                <input type="number" class="form-control" id="assistant_daily_token_limit" name="assistant_daily_token_limit"
                                       value="{{ old('assistant_daily_token_limit', $assistantDailyTokens) }}"
                                       min="50000" max="10000000" step="50000">
                                <span class="input-group-text">tokens</span>
                            </div>
                            <div class="form-text">Default: 500,000.</div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Assistant Settings
                    </button>
                </form>
            </div>
        </div>

        {{-- Group 3 · Autonomous & conversational AI (superseded by GC Chet) --}}
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-2 mt-4">
            <h6 class="text-uppercase small fw-bold text-muted mb-0">3 &middot; Autonomous &amp; conversational AI</h6>
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">
                <i class="bi bi-arrow-left-right me-1"></i>Superseded by GC Chet
            </span>
        </div>
        <p class="text-muted small mb-3">PSA-native automation that GC Chet replaces — a conversational Teams teammate and an autonomous ticket handler. Kept for deployments that don't run Gas City.</p>

        @php
            // Live "what's still on" summary, computed from the same view vars the
            // cards below render. Lets the operator SEE, at a glance, which
            // Chet-superseded PSA-native features are still active.
            $supersededOn = [];
            if (($technicianEnabled ?? false) || ($technicianEmergencyEnabled ?? false)) { $supersededOn[] = 'AI Technician'; }
            if ($teamsBotEnabled ?? false) { $supersededOn[] = 'Teams Bot'; }
            if (collect($teamsPersonas ?? [])->contains(fn ($p) => $p['enabled'] ?? false)) { $supersededOn[] = 'AI Staff personas'; }
        @endphp
        @if(count($supersededOn) > 0)
            <div class="alert alert-warning small d-flex gap-2">
                <i class="bi bi-exclamation-triangle mt-1"></i>
                <div>
                    <strong>Still enabled:</strong> {{ implode(', ', $supersededOn) }}.
                    If GC Chet is your primary AI, turn {{ count($supersededOn) === 1 ? 'it' : 'them' }} off below so two assistants don't act on the same ticket.
                </div>
            </div>
        @else
            <div class="alert alert-light border small d-flex gap-2">
                <i class="bi bi-check-circle text-success mt-1"></i>
                <div>All Chet-superseded PSA-native features are off — GC Chet has the floor.</div>
            </div>
        @endif

        {{-- Teams Bot Credentials Card (Teams bridge E1) --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-microsoft-teams me-2"></i>Teams Bot
                    @if($teamsBotEnabled)
                        <span class="badge bg-success ms-2">Active</span>
                    @elseif($teamsBotConfigured)
                        <span class="badge bg-secondary ms-2">Configured</span>
                    @else
                        <span class="badge bg-secondary ms-2">Not configured</span>
                    @endif
                </span>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-auto">
                    <i class="bi bi-arrow-left-right me-1"></i>Superseded by GC Chet
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-warning small d-flex gap-2 mb-3">
                    <i class="bi bi-arrow-left-right mt-1"></i>
                    <div><strong>Superseded by GC Chet.</strong> Chet's Teams bridge is the conversational teammate now. If Gas City is running, leave this PSA-native Teams bot <strong>off</strong> to avoid two assistants in the same chat. Kept for Sound PSA deployments without Gas City.</div>
                </div>
                <p class="text-muted small">
                    Credentials for the PSA-native Teams assistant (Azure Bot / Bot Framework). The inbound endpoint <code>/api/teams/messages</code> verifies every message fail-closed against these credentials and maps it to the real staff member who sent it. Off by default — the conversational loop arrives in a later increment.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.teams-bot.update') }}">
                    @csrf
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="teams_bot_enabled" name="teams_bot_enabled" {{ $teamsBotEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="teams_bot_enabled"><strong>Enable Teams Bot</strong></label>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small" for="teams_bot_app_id">Bot App ID (Microsoft App ID)</label>
                        <input type="text" class="form-control" id="teams_bot_app_id" name="teams_bot_app_id"
                               value="{{ $teamsBotAppId }}" placeholder="00000000-0000-0000-0000-000000000000" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small" for="teams_bot_tenant_id">Tenant ID</label>
                        <input type="text" class="form-control" id="teams_bot_tenant_id" name="teams_bot_tenant_id"
                               value="{{ $teamsBotTenantId }}" placeholder="00000000-0000-0000-0000-000000000000" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small" for="teams_bot_client_secret">Client secret (Entra app secret)</label>
                        {{-- Masked, write-only: never echo the stored secret; show a mask and keep on blank submit. --}}
                        <input type="password" class="form-control" id="teams_bot_client_secret" name="teams_bot_client_secret"
                               value="" autocomplete="new-password"
                               placeholder="{{ $teamsBotSecretSet ? '••••••••  (leave blank to keep current)' : 'Paste the Entra client secret' }}">
                        <div class="form-text">Stored encrypted at rest; leave blank to keep the current secret.</div>
                    </div>

                    {{-- Ambient "culture" controls (psa-i4cf): each MSP sets how its assistant participates. --}}
                    <hr class="my-3">
                    <h6 class="text-muted text-uppercase small mb-2">Ambient participation</h6>
                    <p class="text-muted small mb-3">How your assistant joins the team chat — set the culture that fits your shop. These only apply while the Teams Bot is enabled above.</p>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="teams_ambient_enabled" name="teams_ambient_enabled" {{ $teamsBotAmbientEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="teams_ambient_enabled"><strong>Let the assistant chime in unprompted</strong></label>
                        <div class="form-text">When on, it watches the chat and joins in when it has something useful — not just when @mentioned.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small" for="teams_ambient_eagerness">Eagerness</label>
                        <select class="form-select" id="teams_ambient_eagerness" name="teams_ambient_eagerness">
                            <option value="low" @selected($teamsBotEagerness === 'low')>Reserved</option>
                            <option value="normal" @selected($teamsBotEagerness === 'normal')>Balanced</option>
                            <option value="high" @selected($teamsBotEagerness === 'high')>Eager</option>
                        </select>
                        <div class="form-text">How readily it speaks up.</div>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="teams_ambient_banter" name="teams_ambient_banter" {{ $teamsBotBanter ? 'checked' : '' }}>
                        <label class="form-check-label" for="teams_ambient_banter"><strong>Allow casual / banter participation</strong></label>
                        <div class="form-text">A little personality vs strictly-business.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small" for="teams_ambient_cooldown_seconds">Quiet gap between unprompted messages (seconds)</label>
                        <input type="number" class="form-control" id="teams_ambient_cooldown_seconds" name="teams_ambient_cooldown_seconds"
                               value="{{ $teamsBotCooldown }}" min="0" max="3600">
                        <div class="form-text">Minimum seconds between unprompted messages — higher = less chatty.</div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm">Save Teams Bot settings</button>
                </form>
                @else
                @include('settings._admin-only')
                @endif
            </div>
        </div>

        {{-- AI Staff Roster Card (Teams AI-Staff Personas P1 Task 5) — read-only stub --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-person-badge me-2"></i>AI Staff
                    <span class="badge bg-secondary ms-2">{{ count($teamsPersonas) }}</span>
                </span>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-auto">
                    <i class="bi bi-arrow-left-right me-1"></i>Superseded by GC Chet
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-warning small d-flex gap-2 mb-3">
                    <i class="bi bi-arrow-left-right mt-1"></i>
                    <div><strong>Superseded by GC Chet.</strong> These PSA-native Teams personas cover the same ground as GC Chet. Disable any you no longer need once Chet is your primary AI. Kept for deployments without Gas City.</div>
                </div>
                <p class="text-muted small">
                    Hand-registered scaffolds for this P1 release — the provisioning wizard arrives in P2.
                </p>

                @if(count($teamsPersonas) === 0)
                    <div class="text-center text-muted py-4">
                        <div class="mb-2"><i class="bi bi-person-badge fs-1"></i></div>
                        No AI-Staff personas yet — provision via the seeder/CLI; the wizard arrives in P2.
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Persona</th>
                                    <th>Role</th>
                                    <th>Status</th>
                                    <th>Secret</th>
                                    <th>MCP token label</th>
                                    <th>Operator lane</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($teamsPersonas as $persona)
                                    <tr>
                                        <td>
                                            <strong>{{ $persona['display_name'] }}</strong>
                                            <div class="text-muted small">{{ $persona['persona_key'] }}</div>
                                        </td>
                                        <td class="small">{{ $persona['role_blurb'] ?? '—' }}</td>
                                        <td>
                                            @if($persona['enabled'])
                                                <span class="badge bg-success">Persona enabled</span>
                                            @else
                                                <span class="badge bg-secondary">Persona dormant</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if($persona['has_secret'])
                                                <span class="badge bg-success">Secret set</span>
                                            @else
                                                <span class="badge bg-secondary">No secret</span>
                                            @endif
                                        </td>
                                        <td class="small">{{ $persona['mcp_token_label'] ?? '—' }}</td>
                                        <td class="small">
                                            @if($persona['conversation_bound'])
                                                <span class="badge bg-info-subtle text-info-emphasis">Bound</span>
                                                <div class="text-muted font-monospace text-truncate" style="max-width: 14rem;" title="{{ $persona['conversation_id'] }}">{{ $persona['conversation_id'] }}</div>
                                                {{-- Reset the write-once operator-lane binding (bd psa-3vr5): clears
                                                     conversation_refs so the next allowlisted contact re-captures it.
                                                     Confirm-gated + audited, mirroring the MCP-token revoke pattern. --}}
                                                @if(auth()->user()?->isAdmin())
                                                <form method="POST"
                                                      action="{{ route('settings.integrations.persona.unbind-conversation', $persona['id']) }}"
                                                      onsubmit="return confirm(@js('Reset '.$persona['display_name'].'’s operator conversation binding? This clears it so the next allowlisted contact re-establishes the lane.'))"
                                                      class="mt-1">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">
                                                        <i class="bi bi-arrow-counterclockwise me-1"></i>Reset conversation binding
                                                    </button>
                                                </form>
                                                @else
                                                @include('settings._admin-only')
                                                @endif
                                            @else
                                                <span class="text-muted">Not bound</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        {{-- AI Intake (front door) Card — psa-28j4 §3.2 --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-door-open me-2"></i>AI Intake
                    @if($intakeCallEnabled && $intakeEmailEnabled)
                        <span class="badge bg-success ms-2">Calls + Email</span>
                    @elseif($intakeEmailEnabled)
                        <span class="badge bg-success ms-2">Email only</span>
                    @elseif($intakeCallEnabled)
                        <span class="badge bg-success ms-2">Calls only</span>
                    @else
                        <span class="badge bg-secondary ms-2">Disabled</span>
                    @endif
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    The intake front door decides what an inbound <strong>call</strong> or <strong>email</strong> becomes — a brand-new ticket, or a reply attached to the existing ticket it belongs to. Each channel is switched independently.
                </p>
                <div class="alert alert-info small d-flex gap-2 mb-3">
                    <i class="bi bi-info-circle mt-1"></i>
                    <div>
                        <strong>Turn calls off if GC Chet is handling call&rarr;ticket.</strong> Two systems ticketing the same call produces duplicates and messy merges. Switching <em>calls</em> off leaves PSA-native call ticketing out of the race entirely — while inbound <em>email</em> intake keeps working exactly as before.
                    </div>
                </div>

                <form method="POST" action="{{ route('settings.integrations.intake.update') }}">
                    @csrf
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="intake_call_enabled" name="intake_call_enabled" {{ $intakeCallEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="intake_call_enabled">
                            <strong>Create tickets from inbound calls</strong>
                            <span class="d-block text-muted small">Off &rarr; a transcribed call never creates a PSA ticket. The call is still recorded, transcribed and shown in Calls; ticketing is left to your agent or a technician. Flagged-unusable transcripts are deliberately held out of call intake even when enabled and reach a human through the voicemail email and the intake.call_transcribed signal instead.</span>
                        </label>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="intake_email_enabled" name="intake_email_enabled" {{ $intakeEmailEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="intake_email_enabled">
                            <strong>Route inbound email to the right ticket</strong>
                            <span class="d-block text-muted small">Off &rarr; inbound email skips the attach-vs-create router and always auto-creates, as it did before intake existed. (Whether email creates tickets at all is set by <em>Auto-create tickets from email</em>.)</span>
                        </label>
                    </div>

                    <p class="text-muted small mb-3">
                        <i class="bi bi-shield-check me-1"></i>These are switches only. Intake stays <strong>held-first</strong>: a suggested attach is surfaced for review, never applied automatically.
                    </p>

                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-save me-1"></i>Save AI Intake settings
                    </button>
                </form>
            </div>
        </div>

        {{-- Emergency stop (technician_kill_switch) — psa-2wwh.
             Its OWN card, deliberately NOT inside the AI Technician card below. That card is
             badged "Superseded by GC Chet — leave it off", so an operator reasonably skips it
             as legacy — while this brake is what stops GC CHET's live MCP writes. Burying the
             live brake inside the superseded card would hide it at the exact moment it matters. --}}
        <div class="card shadow-sm mb-4 {{ $technicianKillSwitch ? 'border-danger border-2' : '' }}">
            <div class="card-header d-flex align-items-center {{ $technicianKillSwitch ? 'bg-danger text-white' : '' }}">
                <span>
                    <i class="bi bi-sign-stop-fill me-2"></i>Emergency stop
                    @if($technicianKillSwitch)
                        <span class="badge bg-white text-danger ms-2">ENGAGED — AI writes are paused</span>
                    @else
                        <span class="badge bg-secondary ms-2">Not engaged</span>
                    @endif
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    Pauses the AI's <strong>write</strong> actions in the agent/MCP lane — GC Chet's write tools and
                    the AI Technician's actions. Engage it when one of those is doing something you do not want it
                    doing; within this lane you do not need to work out which tool is responsible first.
                    It does <strong>not</strong> cover AI triage — see the right-hand panel.
                </p>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="border rounded p-2 h-100">
                            <div class="small fw-semibold text-success-emphasis mb-1"><i class="bi bi-check-circle me-1"></i>Engaged, this stops</div>
                            <ul class="small text-muted mb-0 ps-3">
                                <li><strong>GC Chet's write tools</strong> — client emails, ticket status changes, CIPP writes are <em>refused</em>.</li>
                                <li><strong>The AI Technician's actions</strong> — held for human approval instead of executing.</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="border rounded p-2 h-100">
                            <div class="small fw-semibold text-danger-emphasis mb-1"><i class="bi bi-exclamation-triangle me-1"></i>It does NOT stop</div>
                            <ul class="small text-muted mb-0 ps-3">
                                <li><strong>Does not stop AI triage.</strong> The junk filter's auto-close (on by default) and the
                                    hourly review auto-close run in the triage lane, which this brake does not reach — turn
                                    <em>AI Triage</em> off for those.</li>
                                {{-- psa-uw2o.8: this list reads as exhaustive, so an omission is a false
                                     all-clear. The Assistant's create_ticket / add_ticket_note are unheld
                                     writes that this brake does not reach either. --}}
                                {{-- psa-uw2o.11: the sibling triage bullet discloses its default ("on by
                                     default"), and this one must too — the Assistant is OFF by default
                                     (psa-98dq), so telling an incident responder to "untick" it would send
                                     them after a lane that is usually already dormant. --}}
                                <li><strong>Does not stop the AI Assistant.</strong> Its <em>Create ticket</em> and
                                    <em>Add note</em> tools write immediately and are outside this brake. The Assistant
                                    is <em>off by default</em> — if it has been switched on, untick
                                    <em>Enable AI Assistant</em> above to stop those.</li>
                                <li><strong>Reads.</strong> The AI can still read and analyse; it just cannot write.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                {{-- One state-dependent form with ONE input named `engaged` and a REAL submit button.
                     Deliberately not a checkbox+hidden pair driven by onchange="this.form.submit()" — the
                     review of 22f1602 proved that shape broken in a browser two ways at once: two inputs
                     sharing a name make form.engaged a RadioNodeList (so .checked reads undefined), and
                     HTMLFormElement.submit() does NOT fire onsubmit, so the release confirmation never ran
                     at all. An explicitly-labelled button carries the operator's intent in the label itself,
                     the confirm now actually fires (real submit), and the engage path needs no JS whatsoever. --}}
                @if($technicianKillSwitch)
                    @if(auth()->user()?->isAdmin())
                    <form method="POST" action="{{ route('settings.integrations.technician.kill-switch') }}"
                          onsubmit="return confirm('Release the emergency stop?\n\nAI write actions resume immediately.');">
                        @csrf
                        <input type="hidden" name="engaged" value="0">
                        <button type="submit" class="btn btn-outline-danger">
                            <i class="bi bi-play-fill me-1"></i>Release emergency stop
                        </button>
                        <span class="d-block text-muted small mt-2">
                            AI write actions in this lane resume immediately. Anything held while the stop was
                            engaged is still waiting for you — nothing was lost.
                        </span>
                    </form>
                    @else
                    <p class="text-muted small mb-0" data-stop-release-admin>Only an administrator can release the emergency stop.</p>
                    @endif
                @else
                    <form method="POST" action="{{ route('settings.integrations.technician.kill-switch') }}">
                        @csrf
                        <input type="hidden" name="engaged" value="1">
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-sign-stop-fill me-1"></i>Engage emergency stop
                        </button>
                        <span class="d-block text-muted small mt-2">
                            Takes effect immediately — it is re-checked in-flight, so an action already in
                            progress is stopped before it executes. Nothing is lost: held actions wait for you.
                        </span>
                    </form>
                    @unless(auth()->user()?->isAdmin())
                    <p class="text-muted small mb-0 mt-2" data-stop-release-admin>Only an administrator can release the emergency stop.</p>
                    @endunless
                @endif
            </div>
        </div>

        {{-- AI Technician Card --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-robot me-2"></i>AI Technician
                    @if($technicianEnabled)
                        <span class="badge bg-success ms-2">Active</span>
                    @elseif($technicianEmergencyEnabled)
                        <span class="badge bg-warning text-dark ms-2">Emergency</span>
                    @else
                        <span class="badge bg-secondary ms-2">Disabled</span>
                    @endif
                </span>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-auto">
                    <i class="bi bi-arrow-left-right me-1"></i>Superseded by GC Chet
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-warning small d-flex gap-2 mb-3">
                    <i class="bi bi-arrow-left-right mt-1"></i>
                    <div><strong>Superseded by GC Chet.</strong> GC Chet is the autonomous ticket handler now — acknowledging, working, and escalating tickets through the MCP surface. If Gas City is running, leave the PSA-native Technician <strong>off</strong> so the two don't both act on a ticket. Kept for Sound PSA deployments without Gas City.</div>
                </div>
                <p class="text-muted small">
                    Supervised foundation (Phase 0). When enabled, the AI Technician acknowledges new tickets with a clearly-disclosed AI message, authored by your configured AI actor (set in AI Triage). All other actions require approval — coming in a later phase. Off by default.
                </p>
                <p class="text-muted small">
                    <i class="bi bi-info-circle me-1"></i><strong>Requires a distinct AI System User</strong> (set in AI Triage). A ticket created by that same user is not auto-acknowledged — inbound tickets (email, the portal, another technician) are.
                </p>

                <form method="POST" action="{{ route('settings.integrations.technician.update') }}">
                    @csrf
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="technician_enabled" name="technician_enabled" {{ $technicianEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="technician_enabled"><strong>Enable AI Technician</strong></label>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="technician_emergency_enabled" name="technician_emergency_enabled" {{ $technicianEmergencyEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="technician_emergency_enabled"><strong>Enable emergency backstop</strong></label>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="technician_auto_ack" name="technician_auto_ack" {{ $technicianAutoAck ? 'checked' : '' }}>
                        <label class="form-check-label" for="technician_auto_ack"><strong>Auto-acknowledge new tickets</strong></label>
                    </div>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="direct_email_new_recipients" name="direct_email_new_recipients" {{ $directEmailNewRecipients ? 'checked' : '' }}>
                        <label class="form-check-label" for="direct_email_new_recipients">Allow the direct email path to add recipients not already on the thread <span class="text-muted">(default off — staged-only)</span></label>
                    </div>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="allow_arbitrary_email_recipients_staged" name="allow_arbitrary_email_recipients_staged" {{ $allowArbitraryEmailRecipientsStaged ? 'checked' : '' }}>
                        <label class="form-check-label" for="allow_arbitrary_email_recipients_staged">Allow custom email recipients on staged (human-approved) emails only <span class="text-muted">(default off — the cockpit approver sees the full To/CC list, with outside addresses highlighted, before anything sends)</span></label>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="allow_arbitrary_email_recipients" name="allow_arbitrary_email_recipients" {{ $allowArbitraryEmailRecipients ? 'checked' : '' }}>
                        <label class="form-check-label" for="allow_arbitrary_email_recipients">Allow arbitrary email recipients on all paths <span class="text-muted">(default off — exfil guard; immediate off-thread sends also need the direct-path toggle above; prefer the staged-only switch)</span></label>
                    </div>

                    <hr class="my-3">
                    <h6 class="text-muted text-uppercase small mb-2">Notify</h6>
                    <div class="mb-3">
                        <label class="form-label small" for="technician_teams_webhook_url">Teams webhook URL</label>
                        {{-- psa-uvuy: a stored secret — never echo the raw URL; show a mask and keep on blank submit. --}}
                        <input type="url" class="form-control" id="technician_teams_webhook_url" name="technician_teams_webhook_url"
                               value="" placeholder="{{ $technicianTeamsWebhookSet ? '••••••••  (leave blank to keep current)' : 'https://…webhook.office.com/… (or a Power Automate Workflow URL)' }}">
                        <div class="form-text">Paste an incoming-webhook / Power Automate Workflow URL for the operator chat. Optional — email is the fallback. Stored encrypted; leave blank to keep the current URL.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small" for="technician_notify_email">Notify email (fallback)</label>
                        <input type="email" class="form-control" id="technician_notify_email" name="technician_notify_email" value="{{ $technicianNotifyEmail }}">
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="technician_digest_enabled" name="technician_digest_enabled" {{ $technicianDigestEnabled ? 'checked' : '' }}>
                        <label class="form-check-label" for="technician_digest_enabled">Send a daily digest</label>
                    </div>
                    <div class="row">
                        <div class="col mb-3">
                            <label class="form-label small" for="technician_digest_time">Digest time (local)</label>
                            <input type="time" class="form-control" id="technician_digest_time" name="technician_digest_time" value="{{ $technicianDigestTime }}">
                        </div>
                        <div class="col mb-3">
                            <label class="form-label small" for="technician_heartbeat_interval">Worker-down alert after (min)</label>
                            <input type="number" min="10" class="form-control" id="technician_heartbeat_interval" name="technician_heartbeat_interval" value="{{ $technicianHeartbeatInterval }}">
                        </div>
                    </div>

                    <hr class="my-3">
                    <h6 class="text-muted text-uppercase small mb-2">Emergency backstop (Phase 2)</h6>

                    {{-- Escalation chain --}}
                    <div class="mb-3">
                        <label class="form-label small">Escalation chain (ordered)</label>
                        <div class="form-text mb-2">Tick who to page, and set a number for the order — lowest number is paged first. The Technician waits {{ $technicianEscalationTimeout }} min between each attempt before moving to the next person.</div>
                        @foreach($activeUsers as $activeUser)
                            @php
                                $chainPos = array_search($activeUser->id, $technicianEscalationChain, true);
                                $orderValue = $chainPos !== false ? $chainPos + 1 : '';
                            @endphp
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <input class="form-check-input mt-0" type="checkbox"
                                       id="escchain_{{ $activeUser->id }}"
                                       name="technician_escalation_chain[]"
                                       value="{{ $activeUser->id }}"
                                       {{ $chainPos !== false ? 'checked' : '' }}>
                                <label class="form-check-label mb-0" for="escchain_{{ $activeUser->id }}">
                                    {{ $activeUser->name }}
                                </label>
                                <input type="number" min="1"
                                       class="form-control form-control-sm"
                                       style="width:5rem"
                                       aria-label="Page order for {{ $activeUser->name }}"
                                       name="technician_escalation_order[{{ $activeUser->id }}]"
                                       value="{{ $orderValue }}"
                                       placeholder="#">
                            </div>
                        @endforeach
                    </div>

                    {{-- Per-operator availability --}}
                    <div class="mb-3">
                        <label class="form-label small">Operator availability</label>
                        <div class="form-text mb-2">Uncheck to mark an operator as unavailable for escalation (e.g. on leave). Default: available.</div>
                        @foreach($activeUsers as $activeUser)
                            @php
                                $avail = array_key_exists((string) $activeUser->id, $technicianAvailability)
                                    ? (bool) $technicianAvailability[(string) $activeUser->id]
                                    : true;
                            @endphp
                            <div class="form-check form-switch">
                                <input type="hidden" name="technician_operator_availability[{{ $activeUser->id }}]" value="0">
                                <input class="form-check-input" type="checkbox"
                                       id="avail_{{ $activeUser->id }}"
                                       name="technician_operator_availability[{{ $activeUser->id }}]"
                                       value="1"
                                       {{ $avail ? 'checked' : '' }}>
                                <label class="form-check-label" for="avail_{{ $activeUser->id }}">
                                    {{ $activeUser->name }}
                                </label>
                            </div>
                        @endforeach
                    </div>

                    {{-- CO-3: per-operator phone numbers --}}
                    <div class="mb-3">
                        <label class="form-label small">Operator SMS phones (CO-3)</label>
                        <div class="form-text mb-2">Phone numbers for SMS escalation nudges. E.164 format (+15555551234). Leave blank to skip SMS for that operator.</div>
                        @foreach($activeUsers as $activeUser)
                            <div class="mb-2">
                                <label class="form-label small" for="phone_{{ $activeUser->id }}">{{ $activeUser->name }}</label>
                                <input type="tel" class="form-control"
                                       id="phone_{{ $activeUser->id }}"
                                       name="technician_operator_phones[{{ $activeUser->id }}]"
                                       value="{{ $technicianOperatorPhones[(string) $activeUser->id] ?? '' }}"
                                       placeholder="+15555551234">
                            </div>
                        @endforeach
                    </div>

                    <hr class="my-3">
                    <h6 class="text-muted text-uppercase small mb-2">Emergency thresholds</h6>

                    {{-- Emergency age per priority --}}
                    <div class="mb-3">
                        <label class="form-label small">Emergency age by priority (minutes)</label>
                        <div class="form-text mb-2">A ticket older than this threshold (in minutes) is treated as an emergency for that priority.</div>
                        <div class="row g-2">
                            @foreach(['p1' => 'P1 Critical', 'p2' => 'P2 High', 'p3' => 'P3 Medium', 'p4' => 'P4 Low'] as $p => $label)
                                <div class="col">
                                    <label class="form-label small" for="age_{{ $p }}">{{ $label }}</label>
                                    <input type="number" min="1" class="form-control"
                                           id="age_{{ $p }}"
                                           name="technician_emergency_age_minutes[{{ $p }}]"
                                           value="{{ $technicianEmergencyAge[$p] }}">
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- Emergency keywords --}}
                    <div class="mb-3">
                        <label class="form-label small" for="technician_emergency_keywords">Emergency keywords (one per line)</label>
                        <textarea class="form-control font-monospace" id="technician_emergency_keywords" name="technician_emergency_keywords" rows="4">{{ $technicianEmergencyKeywords }}</textarea>
                        <div class="form-text">Inbound ticket subject/body containing any of these words triggers the emergency path immediately.</div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col">
                            <label class="form-label small" for="technician_escalation_timeout">Escalation timeout (min)</label>
                            <input type="number" min="5" class="form-control" id="technician_escalation_timeout" name="technician_escalation_timeout" value="{{ $technicianEscalationTimeout }}">
                            <div class="form-text">Minutes to wait before escalating to the next person in the chain.</div>
                        </div>
                        <div class="col">
                            <label class="form-label small" for="technician_emergency_reping">Re-ping interval (min)</label>
                            <input type="number" min="5" class="form-control" id="technician_emergency_reping" name="technician_emergency_reping" value="{{ $technicianEmergencyReping }}">
                            <div class="form-text">Minutes between repeat pings when no one has acknowledged.</div>
                        </div>
                        <div class="col">
                            <label class="form-label small" for="technician_storm_window">Storm window (min)</label>
                            <input type="number" min="1" class="form-control" id="technician_storm_window" name="technician_storm_window" value="{{ $technicianStormWindow }}">
                            <div class="form-text">Group emergencies arriving within this window into one alert.</div>
                        </div>
                    </div>

                    <hr class="my-3">
                    <h6 class="text-muted text-uppercase small mb-2">Max-hold backstop</h6>

                    <div class="mb-3">
                        <label class="form-label small" for="technician_max_hold_message">Max-hold client message</label>
                        <textarea class="form-control" id="technician_max_hold_message" name="technician_max_hold_message" rows="3">{{ $technicianMaxHoldMessage }}</textarea>
                        <div class="form-text">Sent to the client when the Technician has exhausted its escalation chain and enters max-hold state.</div>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="technician_max_hold_auto" name="technician_max_hold_auto" {{ $technicianMaxHoldAuto ? 'checked' : '' }}>
                        <label class="form-check-label" for="technician_max_hold_auto"><strong>Auto-send max-hold message</strong> (without operator approval)</label>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Technician Settings
                    </button>
                </form>
            </div>
        </div>

        {{-- Calendar / Scheduling Card (staff MCP toolset — psa-abl0i) --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-calendar-event me-2"></i>Calendar / Scheduling (staff MCP)
                    @if($calendarAvailable ?? false)
                        <span class="badge bg-success ms-2">Enabled</span>
                    @elseif($calendarEnabled ?? false)
                        <span class="badge bg-warning text-dark ms-2">Graph not configured</span>
                    @else
                        <span class="badge bg-secondary ms-2">Off</span>
                    @endif
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    Calendar tools for the staff MCP surface — free/busy availability and calendar/event
                    reads for a mailbox. (Creating and updating events is a separate, operator-approved
                    capability added later.) Reuses the existing Microsoft Graph app registration (the same
                    Entra credentials as email/SSO — no separate secret), with the Graph
                    <strong>Calendars.Read</strong> (Application) permission and admin consent (the event-write
                    capability will additionally need <strong>Calendars.ReadWrite</strong>).
                    <strong>Off by default.</strong>
                </p>

                {{-- THE SECURITY SPINE, stated where the operator actually makes the decision. This
                     allowlist replaced the Azure Application Access Policy — it is the only thing
                     standing between the tenant-wide Graph token and every mailbox in the tenant. --}}
                <div class="alert alert-warning small py-2">
                    <i class="bi bi-shield-lock me-1"></i>
                    <strong>The allowlist below is the sole server-side control over which mailboxes these
                    tools may read or act on.</strong> It fails closed: an empty list allows <em>no</em>
                    mailboxes, so the tools do nothing until you add at least one owner UPN. List only
                    mailboxes you own and intend the AI to act as. External or client email addresses may
                    appear as event <em>attendees</em>, but must never be listed here as an owner.
                </div>

                @unless($calendarGraphConfigured ?? false)
                    <div class="alert alert-danger small py-2">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <strong>Microsoft Graph app credentials are not configured.</strong>
                        The calendar tools ride the same Entra app registration as email/SSO
                        (<code>MICROSOFT_TENANT_ID</code> / <code>MICROSOFT_CLIENT_ID</code> /
                        <code>MICROSOFT_CLIENT_SECRET</code> in <code>.env</code>). Set those and grant the
                        <strong>Calendars.Read</strong> Application permission before the tools can run.
                        The switch below records your choice; it takes effect once Graph is configured.
                    </div>
                @endunless

                <form method="POST" action="{{ route('settings.integrations.calendar.update') }}">
                    @csrf
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="calendar_enabled" name="calendar_enabled" {{ ($calendarEnabled ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label" for="calendar_enabled"><strong>Enable calendar / scheduling tools</strong></label>
                        <div class="form-text">
                            While off, the calendar tools are not published to the staff MCP surface at all.
                            This is the master switch; when on, the allowlist still governs which mailboxes are reachable.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="calendar_allowed_owner_upns">Allowed owner / organizer mailboxes (one UPN per line)</label>
                        <textarea class="form-control font-monospace {{ $errors->has('calendar_owner_upns.*') ? 'is-invalid' : '' }}"
                                  id="calendar_allowed_owner_upns" name="calendar_allowed_owner_upns" rows="4"
                                  placeholder="scheduler@yourmsp.com&#10;dispatch@yourmsp.com">{{ old('calendar_allowed_owner_upns', $calendarAllowedOwnerUpns ?? '') }}</textarea>
                        @if($errors->has('calendar_owner_upns.*'))
                            <div class="invalid-feedback d-block">{{ $errors->first('calendar_owner_upns.*') }}</div>
                        @endif
                        <div class="form-text">
                            One mailbox UPN (email) per line — commas are also accepted. Leave empty to allow
                            <strong>no</strong> mailboxes (fail-closed). Matching is case-insensitive. A malformed
                            entry rejects the whole save — nothing is stored — rather than being silently dropped.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Calendar Settings
                    </button>
                </form>
            </div>
        </div>

        </div>{{-- /ai tab --}}

        {{-- Client Portal tab --}}
        <div class="tab-pane fade" id="portal" role="tabpanel">

        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span>
                    <i class="bi bi-person-lines-fill me-2"></i>Client Portal
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    The client portal lets your clients view tickets, invoices, devices, and service agreements.
                    Manage portal users from each client's detail page.
                </p>

                @if(auth()->user()?->isAdmin())
                <form method="POST" action="{{ route('settings.integrations.portal.update') }}">
                    @csrf

                    <div class="mb-3 form-check form-switch">
                        <input type="hidden" name="portal_enabled" value="0">
                        <input type="checkbox" class="form-check-input" name="portal_enabled" id="portal_enabled" value="1"
                               {{ App\Models\Setting::getValue('portal_enabled', '0') === '1' ? 'checked' : '' }}>
                        <label class="form-check-label" for="portal_enabled"><strong>Enable Client Portal</strong></label>
                    </div>

                    <div class="mb-3 form-check form-switch">
                        <input type="hidden" name="portal_shop_enabled" value="0">
                        <input type="checkbox" class="form-check-input" name="portal_shop_enabled" id="portal_shop_enabled" value="1"
                               {{ App\Models\Setting::getValue('portal_shop_enabled', '0') === '1' ? 'checked' : '' }}>
                        <label class="form-check-label" for="portal_shop_enabled"><strong>Enable Product Shop</strong></label>
                        <div class="form-text">Lets portal contacts browse orderable SKUs and place product orders. Mark individual SKUs as "Orderable in client portal shop" on each product.</div>
                    </div>

                    <div class="mb-3 form-check form-switch">
                        <input type="hidden" name="portal_chatbot_enabled" value="0">
                        <input type="checkbox" class="form-check-input" name="portal_chatbot_enabled" id="portal_chatbot_enabled" value="1"
                               {{ App\Models\Setting::getValue('portal_chatbot_enabled', '0') === '1' ? 'checked' : '' }}>
                        <label class="form-check-label" for="portal_chatbot_enabled"><strong>Enable AI Chatbot</strong></label>
                        <div class="form-text">
                            Adds an "Ask AI" assistant to the portal that answers clients' questions about their own
                            tickets, invoices, devices, and agreements (read-only). Requires the AI provider to be
                            configured for Anthropic on the <strong>AI Assistant</strong> tab.
                        </div>
                    </div>

                    <p class="small mb-3">
                        Company name and logo are set in <a href="{{ route('settings.general') }}#branding">General Settings › Branding</a>.
                    </p>

                    <hr>
                    <h6>External Billing Links <span class="text-muted small fw-normal">(optional)</span></h6>
                    <p class="text-muted small">
                        If using Stripe, payment links appear on invoices automatically. These fields are for MSPs
                        using external billing portals like BenjiPays or custom order forms.
                    </p>

                    <div class="mb-3">
                        <label class="form-label">Billing Portal URL</label>
                        <input type="url" name="portal_billing_url" class="form-control" placeholder="https://billing.example.com/..."
                               value="{{ App\Models\Setting::getValue('portal_billing_url', '') }}">
                        <div class="form-text">External billing portal link. Shown as a nav item in the portal.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Billing Portal Label</label>
                        <input type="text" name="portal_billing_label" class="form-control" placeholder="Billing Portal"
                               value="{{ App\Models\Setting::getValue('portal_billing_label', '') }}">
                        <div class="form-text">Label for the billing link. Defaults to "Billing Portal".</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Prepaid Time Order URL</label>
                        <input type="text" name="portal_order_url" class="form-control" placeholder="https://example.com/order?cid={client_id}"
                               value="{{ App\Models\Setting::getValue('portal_order_url', '') }}">
                        <div class="form-text">Use <code>{client_id}</code> as a placeholder — it will be replaced with the client's ID at runtime.</div>
                    </div>

                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>Save Portal Settings
                    </button>
                </form>
                @else
                <p class="text-muted small">Client portal: {{ App\Models\Setting::getValue('portal_enabled', '0') === '1' ? 'on' : 'off' }}. Product shop: {{ App\Models\Setting::getValue('portal_shop_enabled', '0') === '1' ? 'on' : 'off' }}. AI chatbot: {{ App\Models\Setting::getValue('portal_chatbot_enabled', '0') === '1' ? 'on' : 'off' }}.</p>
                @include('settings._admin-only')
                @endif
            </div>
        </div>

        </div>{{-- /portal tab --}}

        </div>{{-- /tab-content --}}
    </div>
</div>
@endsection

@push('scripts')
<script>
// Initialize Bootstrap tooltips
document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => new bootstrap.Tooltip(el));

// Tab persistence via URL hash + sessionStorage (survives redirects after form saves)
(function() {
    const storageKey = 'integrations-active-tab';
    const hash = window.location.hash.replace('#', '');
    const saved = sessionStorage.getItem(storageKey);
    const target = hash || saved;
    if (target) {
        const tab = document.querySelector('#integrationTabs button[data-bs-target="#' + target + '"]');
        if (tab) new bootstrap.Tab(tab).show();
    }
    document.querySelectorAll('#integrationTabs button[data-bs-toggle="pill"]').forEach(btn => {
        btn.addEventListener('shown.bs.tab', function(e) {
            const id = e.target.dataset.bsTarget.replace('#', '');
            history.replaceState(null, null, '#' + id);
            sessionStorage.setItem(storageKey, id);
        });
    });
})();

function generateLevelWebhookSecret() {
    const array = new Uint8Array(32);
    crypto.getRandomValues(array);
    const hex = Array.from(array, b => b.toString(16).padStart(2, '0')).join('');
    const input = document.getElementById('level_webhook_secret');
    input.value = hex;
    input.removeAttribute('readonly');
}

function copyToClipboard(inputId) {
    const input = document.getElementById(inputId);
    navigator.clipboard.writeText(input.value).then(() => {
        const btn = input.nextElementSibling?.nextElementSibling || input.parentElement.querySelector('[onclick*="copyToClipboard"]');
        if (btn) {
            const original = btn.innerHTML;
            btn.innerHTML = '<i class="bi bi-check me-1"></i>Copied';
            setTimeout(() => { btn.innerHTML = original; }, 2000);
        }
    });
}

const aiModelDefaults = { anthropic: 'claude-sonnet-4-6', openai: 'gpt-4o' };
function updateAiModelPlaceholder() {
    const provider = document.getElementById('ai_provider').value;
    document.getElementById('ai_model').placeholder = aiModelDefaults[provider] || '';
}

// The sync preview builds its markup by concatenation and assigns it with
// innerHTML, so every value interpolated into it is an HTML sink. The values are
// not ours: the details rows and errorMessages are built from names and
// exception text that originate upstream (tenant records reached through CIPP),
// and the preview renders on a staff settings page. Any value going into that
// markup goes through esc() first.
//
// Six other endpoint-fed innerHTML sinks in this file are NOT swept here and are
// ticketed separately; do not read this helper's presence as file-wide coverage.
function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, ch => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[ch]);
}

function previewCippSync(type) {
    const config = {
        contacts: {
            btn: document.getElementById('cipp-contact-preview-btn'),
            url: '{{ route("settings.integrations.cipp.sync-contacts") }}',
            confirmUrl: '{{ route("settings.integrations.cipp.sync-contacts") }}',
            icon: '<i class="bi bi-people me-1"></i>Sync Contacts...',
            label: 'contacts',
        },
        devices: {
            btn: document.getElementById('cipp-device-preview-btn'),
            url: '{{ route("settings.integrations.cipp.sync-devices") }}',
            confirmUrl: '{{ route("settings.integrations.cipp.sync-devices") }}',
            icon: '<i class="bi bi-laptop me-1"></i>Sync Devices...',
            label: 'devices',
        },
    };

    const c = config[type];
    if (!c) return;

    const preview = document.getElementById('cipp-sync-preview');
    const loading = document.getElementById('cipp-sync-preview-loading');
    const result = document.getElementById('cipp-sync-preview-result');
    const summary = document.getElementById('cipp-sync-preview-summary');
    const error = document.getElementById('cipp-sync-preview-error');
    const confirmForm = document.getElementById('cipp-sync-confirm-form');

    c.btn.disabled = true;
    c.btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Previewing...';
    preview.style.display = 'block';
    loading.style.display = 'block';
    result.style.display = 'none';
    error.style.display = 'none';

    // Set the confirm form action for this sync type
    confirmForm.action = c.confirmUrl;

    fetch(c.url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
        },
        body: JSON.stringify({ dry_run: true }),
        credentials: 'same-origin'
    })
    .then(r => r.json())
    .then(data => {
        loading.style.display = 'none';
        if (data.error) {
            error.textContent = data.error;
            error.style.display = 'block';
        } else {
            const parts = [];
            if (data.created) parts.push(data.created + ' new');
            if (data.updated) parts.push(data.updated + ' updated');
            if (data.deactivated) parts.push(data.deactivated + ' deactivated');
            if (data.errors) parts.push(data.errors + ' error(s)');
            summary.textContent = parts.length ? parts.join(', ') : 'No changes needed.';

            // Render details table
            const details = document.getElementById('cipp-sync-preview-details');
            if (data.details && data.details.length > 0) {
                const actionBadge = (a) => {
                    if (a === 'create') return '<span class="badge bg-success">New</span>';
                    if (a === 'deactivate') return '<span class="badge bg-danger">Deactivate</span>';
                    return '<span class="badge bg-secondary">Update</span>';
                };
                let html = '<table class="table table-sm table-hover mb-0" style="font-size: 0.85rem;">';
                html += '<thead><tr><th style="width:90px">Action</th><th>Client</th><th>Name</th><th>Email/Hostname</th></tr></thead><tbody>';
                const order = {create: 0, deactivate: 1, update: 2};
                data.details.sort((a, b) => (order[a.action] ?? 9) - (order[b.action] ?? 9));
                data.details.forEach(d => {
                    // actionBadge() returns markup this file wrote, so it is
                    // the one value here that must NOT be escaped.
                    html += `<tr><td>${actionBadge(d.action)}</td><td>${esc(d.client || '')}</td><td>${esc(d.name || '')}</td><td class="text-muted">${esc(d.email || '')}</td></tr>`;
                });
                html += '</tbody></table>';
                details.innerHTML = html;
                details.style.display = 'block';
            } else {
                details.innerHTML = '';
                details.style.display = 'none';
            }

            // Render errors
            const errorsDiv = document.getElementById('cipp-sync-preview-errors');
            if (data.errorMessages && data.errorMessages.length > 0) {
                errorsDiv.innerHTML = '<strong>Errors:</strong><ul class="mb-0">' + data.errorMessages.map(m => '<li>' + esc(m) + '</li>').join('') + '</ul>';
                errorsDiv.style.display = 'block';
            } else {
                errorsDiv.style.display = 'none';
            }

            result.style.display = 'block';
        }
        c.btn.disabled = false;
        c.btn.innerHTML = c.icon;
    })
    .catch(err => {
        loading.style.display = 'none';
        error.textContent = 'Preview failed: ' + err.message;
        error.style.display = 'block';
        c.btn.disabled = false;
        c.btn.innerHTML = c.icon;
    });
}

async function detectHuntressAccount(button) {
    const field = document.getElementById('huntress_webhook_account_id');
    const result = document.getElementById('huntress-account-result');
    const original = field.value;
    button.disabled = true;
    result.textContent = 'Detecting account ID…';
    try {
        const response = await fetch(@json(route('settings.integrations.huntress.account')), {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': @json(csrf_token()), 'Accept': 'application/json'}
        });
        const data = await response.json();
        if (!response.ok || !/^[1-9][0-9]*$/.test(data.account_id || '')) {
            throw new Error('detection failed');
        }
        if (field.value !== original) {
            result.textContent = 'The field changed during detection. Detected account ID: ' + data.account_id + '. Review it before saving.';
        } else if (original && original !== data.account_id) {
            result.textContent = 'Mismatch: entered account ID differs from detected account ID ' + data.account_id + '. The field was not changed. Review it before saving.';
        } else {
            field.value = data.account_id;
            result.textContent = 'Detected account ID ' + data.account_id + '. Not saved; linking is unchanged.';
        }
    } catch (_) {
        result.textContent = 'Unable to detect the account ID. Check saved Huntress API credentials and try again. No settings were changed.';
    } finally {
        button.disabled = false;
    }
}

async function testHdbApiKey(button) {
    button.disabled = true;
    const result = document.getElementById('test-result-hdb-api');
    try {
        const response = await fetch(@json(route('settings.integrations.hdb-api.test')), {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json'}
        });
        const data = await response.json();
        result.textContent = ['connected', 'rejected', 'missing_permission', 'unreachable', 'unexpected', 'not_configured'].includes(data.message) ? data.message : 'unexpected';
    } catch (error) {
        result.textContent = 'unreachable';
    } finally {
        button.disabled = false;
    }
}

function testConnection(service) {
    const btn = document.getElementById('test-' + service + '-btn');
    const result = document.getElementById('test-result-' + service);

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Testing...';
    result.style.display = 'none';

    const routes = {
        stripe: '{{ route("settings.integrations.stripe.test") }}',
        ninja: '{{ route("settings.integrations.ninja.test") }}',
        level: '{{ route("settings.integrations.level.test") }}',
        mesh: '{{ route("settings.integrations.mesh.test") }}',
        cipp: '{{ route("settings.integrations.cipp.test") }}',
        huntress: '{{ route("settings.integrations.huntress.test") }}',
        unifi: '{{ route("settings.integrations.unifi.test") }}',
        powerdmarc: '{{ route("settings.integrations.powerdmarc.test") }}',
        servosity: '{{ route("settings.integrations.servosity.test") }}',
        controld: '{{ route("settings.integrations.controld.test") }}',
        zorus: '{{ route("settings.integrations.zorus.test") }}',
        appriver: '{{ route("settings.integrations.appriver.test") }}',
        printix: '{{ route("settings.integrations.printix.test") }}',
        tactical: '{{ route("settings.integrations.tactical.test") }}',
        comet: '{{ route("settings.integrations.comet.test") }}',
        plivo: '{{ route("settings.integrations.plivo.test") }}',
        graph: '{{ route("settings.integrations.graph.test") }}',
        ai: '{{ route("settings.integrations.ai.test") }}',
        transcription: '{{ route("settings.integrations.transcription.test") }}',
        litsrmm: '{{ route("settings.integrations.litsrmm.test") }}',
    };

    fetch(routes[service], {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            'Accept': 'application/json',
        },
    })
    .then(r => r.json())
    .then(data => {
        result.style.display = 'block';
        if (data.success) {
            result.innerHTML = '<div class="alert alert-success mb-0"><i class="bi bi-check-circle me-1"></i>' + data.message + '</div>';
        } else {
            result.innerHTML = '<div class="alert alert-danger mb-0"><i class="bi bi-x-circle me-1"></i>' + data.message + '</div>';
        }
    })
    .catch(() => {
        result.style.display = 'block';
        result.innerHTML = '<div class="alert alert-danger mb-0"><i class="bi bi-x-circle me-1"></i>Request failed. Check network connection.</div>';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-plug me-1"></i>Test Connection';
    });
}

function tacticalProvisionAlerts(btn) {
    const resultDiv = document.getElementById('tactical-provision-result');
    const originalHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i>Provisioning…';
    resultDiv.style.display = 'block';
    resultDiv.innerHTML = '<span class="text-muted"><i class="bi bi-hourglass-split me-1"></i>Provisioning Tactical alert&rarr;ticket pipeline…</span>';

    fetch('{{ route("settings.integrations.tactical.provision-alerts") }}', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalHtml;
        if (data.success) {
            let html = '<span class="text-success"><i class="bi bi-check-circle me-1"></i>' + data.message + '</span>';
            if (data.warning) {
                html += '<br><span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>' + data.warning + '</span>';
            }
            resultDiv.innerHTML = html;
        } else {
            resultDiv.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>' + data.message + '</span>';
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = originalHtml;
        resultDiv.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>Request failed: ' + err + '</span>';
    });
}

function cometAutoConfigure() {
    const token = document.getElementById('comet_account_token').value;
    if (!token || token === '••••••••') {
        alert('Please enter your Comet Account API token');
        return;
    }

    const resultDiv = document.getElementById('comet-auto-configure-result');
    resultDiv.style.display = 'block';
    resultDiv.innerHTML = '<span class="text-muted"><i class="bi bi-hourglass-split me-1"></i>Connecting to Comet portal...</span>';

    fetch('{{ route("settings.integrations.comet.auto-configure") }}', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
        body: JSON.stringify({ comet_account_token: token }),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            resultDiv.innerHTML = '<span class="text-success"><i class="bi bi-check-circle me-1"></i>' + data.message + '</span>';
            setTimeout(() => location.reload(), 1500);
        } else {
            resultDiv.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>' + data.message + '</span>';
        }
    })
    .catch(err => {
        resultDiv.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>Request failed: ' + err + '</span>';
    });
}

</script>
@endpush
