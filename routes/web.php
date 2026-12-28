<?php

use App\Http\Controllers\Web\AboutController;
use App\Http\Controllers\Web\AlertController;
use App\Http\Controllers\Web\AlertsHubController;
use App\Http\Controllers\Web\AssetController;
use App\Http\Controllers\Web\AssistantController;
use App\Http\Controllers\Web\AttachmentController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\CallController;
use App\Http\Controllers\Web\CippTenantController;
use App\Http\Controllers\Web\ClientController;
use App\Http\Controllers\Web\ClientIntegrationController;
use App\Http\Controllers\Web\ClientReportController;
use App\Http\Controllers\Web\ContractAssignmentController;
use App\Http\Controllers\Web\ContractController;
use App\Http\Controllers\Web\ContractDocumentController;
use App\Http\Controllers\Web\ContractorTimePoolController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\EmailController;
use App\Http\Controllers\Web\EntityTagController;
use App\Http\Controllers\Web\GeneralSettingsController;
use App\Http\Controllers\Web\IntegrationsController;
use App\Http\Controllers\Web\InvoiceController;
use App\Http\Controllers\Web\LevelGroupController;
use App\Http\Controllers\Web\LicenseController;
use App\Http\Controllers\Web\LicenseTypeController;
use App\Http\Controllers\Web\McpTokensController;
use App\Http\Controllers\Web\MeshCustomerController;
use App\Http\Controllers\Web\NinjaOrgController;
use App\Http\Controllers\Web\PersonController;
use App\Http\Controllers\Web\PortalManagementController;
use App\Http\Controllers\Web\PreferencesController;
use App\Http\Controllers\Web\PrepayController;
use App\Http\Controllers\Web\ProfitabilityController;
use App\Http\Controllers\Web\QboClientMatchController;
use App\Http\Controllers\Web\QboController;
use App\Http\Controllers\Web\QboFinancialsController;
use App\Http\Controllers\Web\QuickSearchController;
use App\Http\Controllers\Web\RecurringProfileController;
use App\Http\Controllers\Web\ResellerReportController;
use App\Http\Controllers\Web\SkuController;
use App\Http\Controllers\Web\StaffController;
use App\Http\Controllers\Web\TacticalSiteController;
use App\Http\Controllers\Web\TagController;
use App\Http\Controllers\Web\TicketCategoryController;
use App\Http\Controllers\Web\TicketController;
use App\Http\Controllers\Web\TicketNoteController;
use App\Http\Controllers\Web\TicketVendorController;
use App\Http\Controllers\Web\TimeReportController;
use App\Http\Controllers\Web\VendorContactController;
use App\Http\Controllers\Web\VendorController;
use App\Http\Controllers\Web\WikiController;
use App\Http\Controllers\Web\WikiFactController;
use Illuminate\Support\Facades\Route;

// Public legal pages (required by Intuit for QBO production app)
Route::get('/legal/eula', fn () => view('legal.eula'))->name('legal.eula');
Route::get('/legal/privacy', fn () => view('legal.privacy'))->name('legal.privacy');

// Public self-service RMM installer landing — no auth required. The bare GET
// renders availability only (#857); the credential mint lives behind the
// CSRF-protected POST below, and the download behind a signed URL (#860).
Route::get('/setup/{token}', [\App\Http\Controllers\Portal\PortalInstallController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('portal.install.show')
    ->where('token', '[A-Za-z0-9]{16,64}');

Route::post('/setup/{token}/command', [\App\Http\Controllers\Portal\PortalInstallController::class, 'command'])
    ->middleware('throttle:5,1')
    ->name('portal.install.command')
    ->where('token', '[A-Za-z0-9]{16,64}');

Route::get('/setup/{token}/download', [\App\Http\Controllers\Portal\PortalInstallController::class, 'download'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('portal.install.download')
    ->where('token', '[A-Za-z0-9]{16,64}');

// QBO disconnect landing page — Intuit redirects users here when they disconnect from QBO
Route::get('/auth/quickbooks/disconnected', [QboController::class, 'disconnected'])->name('auth.qbo.disconnected');

// AI Technician — one-tap emergency acknowledgement (Phase 2). PUBLIC by design:
// the signed token IS the auth (it binds the acking user id), so an away operator
// clicking the link must NOT be bounced to SSO (CO-16). Throttled as a bearer
// credential to blunt link-leak abuse against the backstop (CO-5b).
Route::get('/technician/emergency/ack/{token}', [\App\Http\Controllers\Web\EmergencyAckController::class, 'ack'])
    ->middleware('throttle:30,1')
    ->name('emergency.ack');

// CW Manage companyinfo — T2T calls GET /login/companyinfo/{companyId} at the root
// domain (not under /api) to discover the API version before making real API calls.
Route::get('/login/companyinfo/{companyId}', function (string $companyId) {
    // Match real CW companyinfo format exactly. T2T validates the Codebase
    // format and IsCloud type. T2T strips /v4_6_release from the user-entered
    // endpoint to get the base path, then appends Codebase from here.
    // User enters: your-psa-domain/api/tier2tickets/v4_6_release
    // T2T base:    your-psa-domain/api/tier2tickets
    // API URL:     your-psa-domain/api/tier2tickets/v4_6_release/apis/3.0/...
    return response()->json([
        'CompanyName' => $companyId,
        'CompanyID' => $companyId,
        'Codebase' => 'v4_6_release/',
        'VersionCode' => 'v2021.3',
        'VersionNumber' => 'v4.6.1000',
        'IsCloud' => 'True',
        'SiteUrl' => preg_replace('#^https?://#', '', url('/api/tier2tickets')),
    ]);
})->withoutMiddleware([
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
]);

// Auth routes — Entra ID SSO
Route::get('/login', fn () => view('auth.login'))->name('login');
Route::get('/auth/microsoft', [AuthController::class, 'redirectToMicrosoft'])->name('auth.microsoft');
Route::get('/auth/microsoft/callback', [AuthController::class, 'handleMicrosoftCallback']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Dev-only login bypass — only registered when APP_ENV=local
if (app()->environment('local')) {
    Route::get('/dev/login/{user?}', function (int $user = 1) {
        $u = \App\Models\User::findOrFail($user);
        \Illuminate\Support\Facades\Auth::login($u);

        return request()->expectsJson()
            ? response()->json(['message' => "Logged in as {$u->name}", 'user_id' => $u->id])
            : redirect()->intended(route('dashboard'));
    })->name('dev.login');
}

// Public signing routes run without session middleware: StartSession would store the token URL
// as _previous.url. A cross-site form cannot post here without the 48-char token, so CSRF adds nothing.
Route::match(['get', 'post'], '/sign/{token}', [\App\Http\Controllers\Web\SigningController::class, 'publicPage'])
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1')->name('signing.public')
    ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
Route::get('/sign/{token}/pdf', [\App\Http\Controllers\Web\SigningController::class, 'pdf'])
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1')->name('signing.pdf')
    ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);

// Authenticated routes
Route::middleware('auth')->group(function () {
    Route::middleware('admin')->group(function () {
        Route::prefix('settings/agreement-templates')->name('settings.agreement-templates.')->controller(\App\Http\Controllers\Web\AgreementTemplateController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{template}/edit', 'edit')->name('edit');
            Route::patch('/{template}', 'update')->name('update');
            Route::post('/{template}/activate', 'activate')->name('activate');
            Route::post('/{template}/deactivate', 'deactivate')->name('deactivate');
        });
        Route::post('/contracts/{contract}/signing/generate', [\App\Http\Controllers\Web\SigningController::class, 'generate'])->name('signing.generate');
        Route::post('/contracts/{contract}/signing/{document}/{action}', [\App\Http\Controllers\Web\SigningController::class, 'action'])
            ->where('action', 'send|void|countersign')->name('signing.action');
        Route::get('/contracts/{contract}/signing/{document}/download', [\App\Http\Controllers\Web\SigningController::class, 'action'])
            ->defaults('action', 'download')->name('signing.download');
    });
    Route::get('/contact-intake', [\App\Http\Controllers\Web\ContactIntakeController::class, 'index'])->name('contact-intake.index');
    Route::get('/contact-intake/{id}', [\App\Http\Controllers\Web\ContactIntakeController::class, 'show'])->name('contact-intake.show');
    Route::post('/contact-intake/{id}/action', [\App\Http\Controllers\Web\ContactIntakeController::class, 'act'])->name('contact-intake.act');
    Route::post('/contact-intake/{id}/draft', [\App\Http\Controllers\Web\ContactIntakeController::class, 'draft'])->middleware('throttle:6,1')->name('contact-intake.draft');
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/activity', [DashboardController::class, 'activity'])->name('dashboard.activity');
    Route::post('/dashboard/refresh-profitability', [DashboardController::class, 'refreshProfitability'])->name('dashboard.refresh-profitability');
    Route::get('/search/quick', [QuickSearchController::class, 'index'])->name('search.quick');
    // Clients
    Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
    Route::get('/clients/create', [ClientController::class, 'create'])->name('clients.create');
    Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
    Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
    Route::get('/clients/{client}/hardware', [\App\Http\Controllers\Web\ClientHardwareController::class, 'show'])->name('clients.hardware');
    Route::post('/clients/{client}/hardware/mapping', [\App\Http\Controllers\Web\ClientHardwareController::class, 'mapping'])->name('clients.hardware.mapping');
    Route::post('/clients/{client}/hardware/models/{operation}', [\App\Http\Controllers\Web\ClientHardwareController::class, 'model'])->name('clients.hardware.model');
    Route::post('/settings/integrations/carbon/hardware', [\App\Http\Controllers\Web\ClientHardwareController::class, 'settings'])->middleware('admin')->name('settings.integrations.carbon.hardware');
    Route::get('/clients/{client}/edit', [ClientController::class, 'edit'])->name('clients.edit');
    Route::patch('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
    Route::post('/clients/{client}/tags', [EntityTagController::class, 'client'])->name('clients.tags.sync');
    Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->name('clients.destroy');
    Route::post('/clients/{client}/merge', [ClientController::class, 'merge'])->name('clients.merge');
    Route::patch('/clients/{client}/site-notes', [ClientController::class, 'updateSiteNotes'])->name('clients.site-notes.update');
    Route::patch('/clients/{client}/credentials', [ClientController::class, 'updateCredentials'])->name('clients.credentials.update');
    Route::post('/clients/{client}/install-link/generate', [ClientController::class, 'generateInstallLink'])->name('clients.install-link.generate');
    Route::post('/clients/{client}/install-link/rotate', [ClientController::class, 'rotateInstallLink'])->name('clients.install-link.rotate');
    Route::post('/clients/{client}/install-link/disable', [ClientController::class, 'disableInstallLink'])->name('clients.install-link.disable');
    Route::patch('/clients/{client}/portal-primary-rmm', [ClientController::class, 'updatePortalPrimaryRmm'])->name('clients.portal-primary-rmm.update');
    Route::patch('/clients/{client}/default-contract', [ClientController::class, 'updateDefaultContract'])->name('clients.default-contract.update');
    Route::get('/clients/{client}/activity', [ClientController::class, 'activity'])->name('clients.activity');
    Route::get('/clients/{client}/tickets', [ClientController::class, 'tickets'])->name('clients.tickets');
    Route::get('/clients/{client}/people', [ClientController::class, 'people'])->name('clients.people');
    Route::get('/clients/{client}/licenses', [ClientController::class, 'licenses'])->name('clients.licenses');
    Route::get('/clients/{client}/billing', [ClientController::class, 'billing'])->name('clients.billing');
    Route::get('/clients/{client}/weekly-report', [ClientReportController::class, 'show'])->name('clients.weekly-report');
    Route::post('/clients/{client}/weekly-report/email', [ClientReportController::class, 'email'])->name('clients.weekly-report.email');

    // Client Integrations (per-client link/unlink)
    Route::get('/clients/{client}/integrations/{vendor}/entities', [ClientIntegrationController::class, 'entities'])->name('clients.integrations.entities')
        ->whereIn('vendor', \App\Services\ClientIntegrationService::VENDORS);
    Route::post('/clients/{client}/integrations/{vendor}/link', [ClientIntegrationController::class, 'link'])->name('clients.integrations.link')
        ->whereIn('vendor', \App\Services\ClientIntegrationService::VENDORS);
    Route::post('/clients/{client}/integrations/{vendor}/unlink', [ClientIntegrationController::class, 'unlink'])->name('clients.integrations.unlink')
        ->whereIn('vendor', \App\Services\ClientIntegrationService::VENDORS);
    Route::post('/clients/{client}/comet/provision', [ClientIntegrationController::class, 'provisionComet'])->name('clients.comet.provision');
    // AutoElevate stage 2: read-only computers panel, fetched when the Integrations tab opens.
    Route::get('/clients/{client}/autoelevate/computers', [\App\Http\Controllers\Web\ClientAutoElevateController::class, 'computers'])->name('clients.autoelevate.computers');
    // Control D onboarding button (B4): Admin-only; stages the same cockpit proposal as
    // the controld_onboard_client verb. 404 unless the onboarding switch + six defaults.
    Route::post('/clients/{client}/controld/onboard', [\App\Http\Controllers\Web\ClientControlDOnboardingController::class, 'stage'])->middleware(['admin', 'throttle:10,1'])->name('clients.controld.onboard');
    // Admin-only, audited release of a never-admitted (staged/preflight) onboarding intent.
    // 404 unless the onboarding switch + six defaults, like the stage route.
    Route::post('/clients/{client}/controld/intents/{intent}/release', [\App\Http\Controllers\Web\ClientControlDOnboardingController::class, 'release'])->middleware(['admin', 'throttle:10,1'])->name('clients.controld.intent.release');
    // P7A74iGD (a): GET-only reconcile of an uncertain intent (no Control D write), and
    // staging the invalidate-code step for a second Admin's cockpit approval. Admin-only.
    Route::post('/clients/{client}/controld/intents/{intent}/reconcile', [\App\Http\Controllers\Web\ClientControlDOnboardingController::class, 'reconcile'])->middleware(['admin', 'throttle:10,1'])->name('clients.controld.intent.reconcile');
    Route::post('/clients/{client}/controld/invalidate', [\App\Http\Controllers\Web\ClientControlDOnboardingController::class, 'invalidate'])->middleware(['admin', 'throttle:10,1'])->name('clients.controld.invalidate');
    Route::post('/clients/{client}/comet/provision-user', [ClientIntegrationController::class, 'provisionCometUser'])->name('clients.comet.provision-user');
    Route::post('/clients/{client}/litsrmm/sync', [ClientIntegrationController::class, 'syncLitsrmm'])->middleware(['admin', 'throttle:10,1,litsrmm-sync'])->name('clients.litsrmm.sync');
    Route::post('/clients/{client}/tactical/provision', [ClientIntegrationController::class, 'provisionTactical'])->name('clients.tactical.provision');
    // #3737: creates a customer in the accounting system, so Admin-only and throttled
    // like the Control D onboarding route above (the Comet/Tactical provision routes are not gated).
    Route::post('/clients/{client}/qbo/provision', [ClientIntegrationController::class, 'provisionQbo'])->middleware(['admin', 'throttle:10,1'])->name('clients.qbo.provision');

    // Client Portal Management
    Route::get('/clients/{client}/portal', [PortalManagementController::class, 'index'])->name('clients.portal');
    Route::post('/clients/{client}/portal/invite', [PortalManagementController::class, 'invite'])->name('clients.portal.invite');
    Route::post('/clients/{client}/portal/toggle', [PortalManagementController::class, 'toggle'])->name('clients.portal.toggle');
    Route::post('/clients/{client}/portal/toggle-access', [PortalManagementController::class, 'toggleAccess'])->name('clients.portal.toggle-access');
    Route::post('/clients/{client}/portal/reset-password', [PortalManagementController::class, 'resetPassword'])->name('clients.portal.reset-password');
    Route::post('/clients/{client}/portal/impersonate', [PortalManagementController::class, 'impersonate'])->name('clients.portal.impersonate');

    // People
    Route::get('/people', [PersonController::class, 'index'])->name('people.index');
    Route::post('/people/bulk-type', [PersonController::class, 'bulkUpdateType'])->name('people.bulk-type');
    Route::get('/people/create', [PersonController::class, 'create'])->name('people.create');
    Route::post('/people', [PersonController::class, 'store'])->name('people.store');
    Route::get('/people/{person}', [PersonController::class, 'show'])->name('people.show');
    Route::get('/people/{person}/edit', [PersonController::class, 'edit'])->name('people.edit');
    Route::patch('/people/{person}', [PersonController::class, 'update'])->name('people.update');
    Route::post('/people/{person}/tags', [EntityTagController::class, 'person'])->name('people.tags.sync');
    Route::post('/people/{person}/merge', [PersonController::class, 'merge'])->name('people.merge');
    Route::get('/people/{person}/tickets', [PersonController::class, 'tickets'])->name('people.tickets');
    Route::get('/people/{person}/activity', [PersonController::class, 'activity'])->name('people.activity');
    Route::delete('/people/{person}', [PersonController::class, 'destroy'])->name('people.destroy');

    // Vendors (the companies we buy from). All staff read; only admins change them.
    // Registered before /vendors/{vendor}, so "create" is not taken for an id.
    Route::middleware('admin')->group(function () {
        Route::get('/vendors/create', [VendorController::class, 'create'])->name('vendors.create');
        Route::post('/vendors', [VendorController::class, 'store'])->name('vendors.store');
        Route::get('/vendors/{vendor}/edit', [VendorController::class, 'edit'])->name('vendors.edit');
        Route::patch('/vendors/{vendor}', [VendorController::class, 'update'])->name('vendors.update');
        Route::post('/vendors/{vendor}/deactivate', [VendorController::class, 'deactivate'])->name('vendors.deactivate');
        Route::post('/vendors/{vendor}/reactivate', [VendorController::class, 'reactivate'])->name('vendors.reactivate');
        // Scoped: a contact of another vendor is a 404.
        Route::scopeBindings()->group(function () {
            Route::get('/vendors/{vendor}/contacts/create', [VendorContactController::class, 'create'])->name('vendors.contacts.create');
            Route::post('/vendors/{vendor}/contacts', [VendorContactController::class, 'store'])->name('vendors.contacts.store');
            Route::get('/vendors/{vendor}/contacts/{contact}/edit', [VendorContactController::class, 'edit'])->name('vendors.contacts.edit');
            Route::patch('/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'update'])->name('vendors.contacts.update');
            Route::post('/vendors/{vendor}/contacts/{contact}/deactivate', [VendorContactController::class, 'deactivate'])->name('vendors.contacts.deactivate');
            Route::post('/vendors/{vendor}/contacts/{contact}/reactivate', [VendorContactController::class, 'reactivate'])->name('vendors.contacts.reactivate');
        });
    });
    Route::get('/vendors', [VendorController::class, 'index'])->name('vendors.index');
    Route::get('/vendors/{vendor}', [VendorController::class, 'show'])->name('vendors.show');

    // Tags vocabulary. Deliberately outside the admin group: Tech reads and
    // creates here too. TagPolicy decides each action (Admin-only for rename,
    // recolour, retire, reactivate and delete).
    Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
    Route::post('/tags', [TagController::class, 'store'])->name('tags.store');
    Route::get('/tags/{tag}', [TagController::class, 'show'])->name('tags.show');
    Route::patch('/tags/{tag}/name', [TagController::class, 'rename'])->name('tags.rename');
    Route::patch('/tags/{tag}/color', [TagController::class, 'recolour'])->name('tags.recolour');
    Route::post('/tags/{tag}/retire', [TagController::class, 'retire'])->name('tags.retire');
    Route::post('/tags/{tag}/reactivate', [TagController::class, 'reactivate'])->name('tags.reactivate');
    Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('tags.destroy');

    // Tickets
    Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::post('/tickets/bulk-action', [TicketController::class, 'bulkAction'])->name('tickets.bulk-action');
    Route::get('/tickets/create', [TicketController::class, 'create'])->name('tickets.create');
    Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
    Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
    Route::patch('/tickets/{ticket}', [TicketController::class, 'update'])->name('tickets.update');
    Route::patch('/tickets/{ticket}/contract', [\App\Http\Controllers\Web\TicketContractChangeController::class, 'update'])->name('tickets.contract.update');
    Route::patch('/tickets/{ticket}/status', [TicketController::class, 'updateStatus'])->name('tickets.update-status');
    Route::post('/tickets/{ticket}/assets', [TicketController::class, 'linkAsset'])->name('tickets.linkAsset');
    Route::delete('/tickets/{ticket}/assets/{asset}', [TicketController::class, 'unlinkAsset'])->name('tickets.unlinkAsset');
    Route::get('/tickets/{ticket}/vendors/options', [TicketVendorController::class, 'options'])->name('tickets.vendors.options');
    Route::post('/tickets/{ticket}/vendors', [TicketVendorController::class, 'store'])->name('tickets.vendors.store');
    Route::delete('/tickets/{ticket}/vendors/{vendor}', [TicketVendorController::class, 'destroy'])->name('tickets.vendors.destroy');
    Route::patch('/tickets/{ticket}/move', [TicketController::class, 'move'])->name('tickets.move');
    Route::post('/tickets/{ticket}/merge', [TicketController::class, 'merge'])->name('tickets.merge');
    Route::post('/tickets/{ticket}/triage', [TicketController::class, 'triggerTriage'])->name('tickets.triage');
    Route::post('/tickets/{ticket}/review', [TicketController::class, 'triggerReview'])->name('tickets.review');
    Route::post('/tickets/{ticket}/draft-reply', [TicketController::class, 'draftReply'])->name('tickets.draft-reply');
    Route::post('/tickets/{ticket}/draft-resolution', [TicketController::class, 'draftResolution'])->name('tickets.draft-resolution');
    Route::post('/tickets/{ticket}/tactical/run-script', [TicketController::class, 'runTacticalScript'])->name('tickets.run-tactical-script');
    Route::post('/tickets/{ticket}/tactical/command', [TicketController::class, 'runTacticalCommand'])->name('tickets.run-tactical-command');
    Route::post('/triage-runs/{triageRun}/feedback', [TicketController::class, 'storeFeedback'])->name('triage-runs.feedback');
    Route::delete('/triage-runs/{triageRun}/feedback', [TicketController::class, 'clearFeedback'])->name('triage-runs.feedback.clear');
    Route::post('/tickets/{ticket}/notes', [TicketNoteController::class, 'store'])->name('tickets.notes.store');
    Route::put('/tickets/{ticket}/notes/{note}', [TicketNoteController::class, 'update'])->name('tickets.notes.update');
    Route::delete('/tickets/{ticket}/notes/{note}', [TicketNoteController::class, 'destroy'])->name('tickets.notes.destroy');

    // Ticket Categories (so-0ftg taxonomy — tree CRUD, all staff, edit-in-place)
    Route::get('/ticket-categories', [TicketCategoryController::class, 'index'])->name('ticket-categories.index');
    Route::get('/ticket-categories/create', [TicketCategoryController::class, 'create'])->name('ticket-categories.create');
    Route::post('/ticket-categories', [TicketCategoryController::class, 'store'])->name('ticket-categories.store');
    Route::get('/ticket-categories/{ticketCategory}', [TicketCategoryController::class, 'show'])->name('ticket-categories.show');
    Route::get('/ticket-categories/{ticketCategory}/edit', [TicketCategoryController::class, 'edit'])->name('ticket-categories.edit');
    Route::patch('/ticket-categories/{ticketCategory}', [TicketCategoryController::class, 'update'])->name('ticket-categories.update');

    // Alerts
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts/bulk-acknowledge', [AlertController::class, 'bulkAcknowledge'])->name('alerts.bulk-acknowledge');
    Route::post('/alerts/bulk-create-tickets', [AlertController::class, 'bulkCreateTickets'])->name('alerts.bulk-create-tickets');
    Route::post('/alerts/bulk-resolve', [AlertController::class, 'bulkResolve'])->name('alerts.bulk-resolve');
    Route::post('/alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('alerts.acknowledge');
    Route::post('/alerts/{alert}/create-ticket', [AlertController::class, 'createTicket'])->name('alerts.create-ticket');
    Route::post('/alerts/{alert}/attach-ticket', [AlertController::class, 'attachTicket'])->name('alerts.attach-ticket');
    Route::post('/alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');

    // Attachments
    Route::post('/tickets/{ticket}/attachments', [AttachmentController::class, 'store'])->name('tickets.attachments.store');
    Route::get('/attachments/{attachment}/{filename}', [AttachmentController::class, 'show'])->name('attachments.show');

    // Call log
    Route::get('/calls', [CallController::class, 'index'])->name('calls.index');
    Route::get('/calls/latest', [CallController::class, 'latest'])->name('calls.latest');
    Route::post('/calls/bulk-action', [CallController::class, 'bulkAction'])->middleware('throttle:60,1,bulk-money:')->name('calls.bulk-action');
    Route::get('/calls/{call}', [CallController::class, 'show'])->name('calls.show');
    Route::get('/calls/{call}/create-ticket', [CallController::class, 'createTicket'])->name('calls.create-ticket');
    Route::post('/calls/{call}/create-ticket', [CallController::class, 'storeTicket'])->name('calls.store-ticket');
    Route::patch('/calls/{call}/notes', [CallController::class, 'updateNotes'])->name('calls.update-notes');
    Route::post('/calls/{call}/link-ticket', [CallController::class, 'linkTicket'])->name('calls.link-ticket');
    Route::delete('/calls/{call}/unlink-ticket', [CallController::class, 'unlinkTicket'])->name('calls.unlink-ticket');
    Route::post('/calls/{call}/toggle-billable', [CallController::class, 'toggleBillable'])->name('calls.toggle-billable');
    Route::post('/calls/{call}/mark-followed-up', [CallController::class, 'markFollowedUp'])->name('calls.mark-followed-up');
    Route::post('/calls/{call}/transcribe', [CallController::class, 'transcribe'])->name('calls.transcribe');
    Route::get('/calls/{call}/recording', [CallController::class, 'recording'])->name('calls.recording');
    Route::post('/calls/{call}/append-transcription', [CallController::class, 'appendTranscriptionToTicket'])->name('calls.append-transcription');
    Route::patch('/calls/{call}/person', [CallController::class, 'updatePerson'])->name('calls.update-person');
    Route::post('/calls/{call}/block-caller', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'blockFromCall'])->name('calls.block-caller');
    Route::post('/calls/{call}/allow-caller', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'allowFromCall'])->name('calls.allow-caller');

    // Prospect intake
    Route::post('/prospects', [\App\Http\Controllers\Web\ProspectController::class, 'store'])->name('prospects.store');
    Route::post('/calls/{call}/dismiss', [\App\Http\Controllers\Web\ProspectController::class, 'dismiss'])->name('prospects.dismiss');
    Route::post('/prospects/{prospect}/convert', [\App\Http\Controllers\Web\ProspectController::class, 'convert'])->name('prospects.convert');
    Route::get('/prospects/{client}/converted', [\App\Http\Controllers\Web\ProspectController::class, 'converted'])->name('prospects.converted');

    // Phone Directory (IVR caller block + allow lists)
    Route::get('/phone-directory', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'index'])->name('phone-directory.index');
    Route::post('/phone-directory', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'store'])->name('phone-directory.store');
    Route::delete('/phone-directory/bulk', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'bulkDestroy'])->name('phone-directory.bulk-destroy');
    Route::delete('/phone-directory/{entry}', [\App\Http\Controllers\Web\PhoneDirectoryController::class, 'destroy'])->name('phone-directory.destroy');

    // Emails (compose MUST come before {email} wildcard)
    Route::get('/emails', [EmailController::class, 'index'])->name('emails.index');
    Route::post('/emails/bulk-action', [EmailController::class, 'emailBulkAction'])->name('emails.bulk-action');
    Route::get('/emails/compose', [EmailController::class, 'compose'])->name('emails.compose');
    Route::post('/emails/compose', [EmailController::class, 'send'])->name('emails.send');
    Route::get('/emails/{email}', [EmailController::class, 'show'])->name('emails.show');
    Route::post('/emails/{email}/reply', [EmailController::class, 'reply'])->name('emails.reply');
    Route::get('/emails/{email}/create-ticket', [EmailController::class, 'createTicket'])->name('emails.create-ticket');
    Route::post('/emails/{email}/create-ticket', [EmailController::class, 'storeTicket'])->name('emails.store-ticket');
    Route::post('/emails/{email}/link-ticket', [EmailController::class, 'linkTicket'])->name('emails.link-ticket');
    Route::delete('/emails/{email}/link-ticket', [EmailController::class, 'unlinkTicket'])->name('emails.unlink-ticket');
    Route::post('/emails/{email}/link-client', [EmailController::class, 'linkClient'])->name('emails.link-client');
    Route::patch('/emails/{email}/reassign-client', [EmailController::class, 'reassignClient'])->name('emails.reassign-client');
    Route::post('/emails/{email}/dismiss', [EmailController::class, 'dismiss'])->name('emails.dismiss');
    Route::post('/emails/{email}/undismiss', [EmailController::class, 'undismiss'])->name('emails.undismiss');
    Route::post('/emails/{email}/create-contact', [EmailController::class, 'createContact'])->name('emails.create-contact');
    Route::post('/emails/{email}/link-contact', [EmailController::class, 'linkContact'])->name('emails.link-contact');

    // Preferences
    Route::get('/preferences', [PreferencesController::class, 'edit'])->name('preferences.edit');
    Route::post('/preferences', [PreferencesController::class, 'update'])->name('preferences.update');
    Route::post('/preferences/notifications', [PreferencesController::class, 'updateNotifications'])->name('preferences.notifications.update');
    Route::post('/preferences/signature', [PreferencesController::class, 'updateSignature'])->name('preferences.signature.update');
    Route::post('/preferences/avatar', [PreferencesController::class, 'updateAvatar'])->middleware('throttle:6,1')->name('preferences.avatar.update');
    Route::delete('/preferences/avatar', [PreferencesController::class, 'destroyAvatar'])->name('preferences.avatar.destroy');

    // Settings — General
    Route::get('/settings/general', [GeneralSettingsController::class, 'index'])->name('settings.general');
    Route::post('/settings/general', [GeneralSettingsController::class, 'update'])->name('settings.general.update');
    Route::post('/settings/general/billing-types', [GeneralSettingsController::class, 'updateBillingTypes'])->name('settings.general.billing-types');
    Route::post('/settings/general/billing-numbering', [GeneralSettingsController::class, 'updateBillingNumbering'])->name('settings.general.billing-numbering');
    Route::post('/settings/general/billing-skip-zero', [GeneralSettingsController::class, 'updateBillingSkipZero'])->name('settings.general.billing-skip-zero');
    Route::post('/settings/general/wiki', [GeneralSettingsController::class, 'updateWiki'])->name('settings.general.wiki');

    // Settings — Staff
    Route::get('/settings/staff', [StaffController::class, 'index'])->name('settings.staff.index');
    Route::get('/settings/staff/create', [StaffController::class, 'create'])->name('settings.staff.create');
    Route::post('/settings/staff', [StaffController::class, 'store'])->name('settings.staff.store');
    Route::get('/settings/staff/{user}/edit', [StaffController::class, 'edit'])->name('settings.staff.edit');
    Route::patch('/settings/staff/{user}', [StaffController::class, 'update'])->name('settings.staff.update');
    Route::patch('/settings/staff/{user}/notifications', [StaffController::class, 'updateNotifications'])->name('settings.staff.notifications.update');
    Route::patch('/settings/staff/{user}/toggle-active', [StaffController::class, 'toggleActive'])->name('settings.staff.toggle-active');
    Route::post('/settings/staff/{user}/avatar', [StaffController::class, 'updateAvatar'])->middleware('throttle:6,1')->name('settings.staff.avatar.update');
    Route::delete('/settings/staff/{user}/avatar', [StaffController::class, 'destroyAvatar'])->name('settings.staff.avatar.destroy');

    // Settings — MCP Tokens. The read-only GETs (index, show) stay under `auth`: the
    // index lists tokens read-only for non-admins. Every MUTATING route is Admin-only
    // (B4.2, #2056): an `ai_actor` token granted controld_onboard_client is the token
    // lane's whole staging authority (B4.1), so minting, flagging, granting, activating,
    // renaming, regenerating or revoking one is an Admin's act — RequireAdmin (#762),
    // the same gate the client-page onboarding button carries.
    Route::get('/settings/mcp-tokens', [McpTokensController::class, 'index'])->name('settings.mcp-tokens.index');
    Route::post('/settings/mcp-tokens', [McpTokensController::class, 'store'])->middleware('admin')->name('settings.mcp-tokens.store');
    Route::patch('/settings/mcp-tokens/tool-instructions', [McpTokensController::class, 'updateToolInstructions'])->middleware('admin')->name('settings.mcp-tokens.tool-instructions');
    Route::get('/settings/mcp-tokens/{token}', [McpTokensController::class, 'show'])->name('settings.mcp-tokens.show');
    Route::patch('/settings/mcp-tokens/{token}/tools', [McpTokensController::class, 'updateTools'])->middleware('admin')->name('settings.mcp-tokens.tools');
    Route::patch('/settings/mcp-tokens/{token}/directive', [McpTokensController::class, 'updateDirective'])->middleware('admin')->name('settings.mcp-tokens.directive');
    Route::patch('/settings/mcp-tokens/{token}/trust-flags', [McpTokensController::class, 'updateTrustFlags'])->middleware('admin')->name('settings.mcp-tokens.trust-flags');
    Route::patch('/settings/mcp-tokens/{token}/rename', [McpTokensController::class, 'rename'])->middleware('admin')->name('settings.mcp-tokens.rename');
    Route::post('/settings/mcp-tokens/{token}/activate', [McpTokensController::class, 'activate'])->middleware('admin')->name('settings.mcp-tokens.activate');
    Route::post('/settings/mcp-tokens/{token}/pause', [McpTokensController::class, 'pause'])->middleware('admin')->name('settings.mcp-tokens.pause');
    Route::post('/settings/mcp-tokens/{token}/resume', [McpTokensController::class, 'resume'])->middleware('admin')->name('settings.mcp-tokens.resume');
    Route::post('/settings/mcp-tokens/{token}/regenerate', [McpTokensController::class, 'regenerate'])->middleware('admin')->name('settings.mcp-tokens.regenerate');
    Route::post('/settings/mcp-tokens/{token}/signal-destinations', [McpTokensController::class, 'linkSignalDestination'])->middleware('admin')->name('settings.mcp-tokens.signal-destinations.link');
    Route::delete('/settings/mcp-tokens/{token}/signal-destinations/{destination}', [McpTokensController::class, 'unlinkSignalDestination'])->middleware('admin')->name('settings.mcp-tokens.signal-destinations.unlink');
    Route::delete('/settings/mcp-tokens/{token}', [McpTokensController::class, 'revoke'])->middleware('admin')->name('settings.mcp-tokens.revoke');

    // API Tokens (PSA REST API bearer tokens). Reads need auth; every write is admin-only.
    Route::get('/settings/api-tokens', [\App\Http\Controllers\Web\ApiTokensController::class, 'index'])->name('settings.api-tokens.index');
    Route::post('/settings/api-tokens', [\App\Http\Controllers\Web\ApiTokensController::class, 'store'])->middleware('admin')->name('settings.api-tokens.store');
    Route::get('/settings/api-tokens/{token}', [\App\Http\Controllers\Web\ApiTokensController::class, 'show'])->name('settings.api-tokens.show');
    Route::patch('/settings/api-tokens/{token}', [\App\Http\Controllers\Web\ApiTokensController::class, 'update'])->middleware('admin')->name('settings.api-tokens.update');
    Route::patch('/settings/api-tokens/{token}/endpoints', [\App\Http\Controllers\Web\ApiTokensController::class, 'updateEndpoints'])->middleware('admin')->name('settings.api-tokens.endpoints');
    Route::post('/settings/api-tokens/{token}/activate', [\App\Http\Controllers\Web\ApiTokensController::class, 'activate'])->middleware('admin')->name('settings.api-tokens.activate');
    Route::post('/settings/api-tokens/{token}/pause', [\App\Http\Controllers\Web\ApiTokensController::class, 'pause'])->middleware('admin')->name('settings.api-tokens.pause');
    Route::post('/settings/api-tokens/{token}/resume', [\App\Http\Controllers\Web\ApiTokensController::class, 'resume'])->middleware('admin')->name('settings.api-tokens.resume');
    Route::post('/settings/api-tokens/{token}/regenerate', [\App\Http\Controllers\Web\ApiTokensController::class, 'regenerate'])->middleware('admin')->name('settings.api-tokens.regenerate');
    Route::delete('/settings/api-tokens/{token}', [\App\Http\Controllers\Web\ApiTokensController::class, 'revoke'])->middleware('admin')->name('settings.api-tokens.revoke');

    // Settings — AI Tooling Gaps (agent-reported missing/unused/broken tools + operator corrections)
    Route::get('/settings/tooling-gaps', [\App\Http\Controllers\Web\ToolingGapController::class, 'index'])->name('settings.tooling-gaps.index');
    Route::patch('/settings/tooling-gaps/{toolingGap}', [\App\Http\Controllers\Web\ToolingGapController::class, 'update'])->name('settings.tooling-gaps.update');

    // Contractor Time Pool
    Route::get('/contractors/{user}/time-pool', [ContractorTimePoolController::class, 'show'])->name('contractors.time-pool');
    Route::post('/contractors/{user}/time-pool', [ContractorTimePoolController::class, 'store'])->name('contractors.time-pool.store');

    // Settings — Integrations
    Route::get('/settings/integrations', [IntegrationsController::class, 'index'])->name('settings.integrations');
    Route::get('/settings/alerts', [AlertsHubController::class, 'index'])->name('settings.alerts.index');
    Route::post('/settings/alerts/destinations', [AlertsHubController::class, 'store'])->middleware('admin')->name('settings.alerts.destinations.store');
    Route::get('/settings/alerts/destinations/create', [AlertsHubController::class, 'createDestination'])->middleware('admin')->name('settings.alerts.destinations.create');
    Route::get('/settings/alerts/destinations/{destination}', [AlertsHubController::class, 'showDestination'])->name('settings.alerts.destinations.show');
    Route::put('/settings/alerts/destinations/{destination}', [AlertsHubController::class, 'update'])->middleware('admin')->name('settings.alerts.destinations.update');
    Route::post('/settings/alerts/destinations/{destination}/test', [AlertsHubController::class, 'test'])->middleware(['admin', 'throttle:6,1'])->name('settings.alerts.destinations.test');
    Route::post('/settings/alerts/destinations/{destination}/toggle', [AlertsHubController::class, 'toggle'])->middleware('admin')->name('settings.alerts.destinations.toggle');
    Route::post('/settings/alerts/routes', [AlertsHubController::class, 'storeRoute'])->middleware('admin')->name('settings.alerts.routes.store');
    Route::get('/settings/alerts/routes/create', [AlertsHubController::class, 'createRoute'])->middleware('admin')->name('settings.alerts.routes.create');
    Route::get('/settings/alerts/routes/{route}', [AlertsHubController::class, 'showRoute'])->name('settings.alerts.routes.show');
    Route::put('/settings/alerts/routes/{route}', [AlertsHubController::class, 'updateRoute'])->middleware('admin')->name('settings.alerts.routes.update');
    Route::post('/settings/alerts/routes/{route}/toggle', [AlertsHubController::class, 'toggleRoute'])->middleware('admin')->name('settings.alerts.routes.toggle');
    Route::get('/settings/alerts/matrix', [AlertsHubController::class, 'matrix'])->name('settings.alerts.matrix');
    Route::post('/settings/alerts/matrix/relay', [AlertsHubController::class, 'setRelay'])->middleware('admin')->name('settings.alerts.matrix.relay');
    Route::post('/settings/alerts/matrix/nudge', [AlertsHubController::class, 'setNudge'])->middleware('admin')->name('settings.alerts.matrix.nudge');
    Route::post('/settings/alerts/matrix/type-toggle', [AlertsHubController::class, 'setTypeGlobalEnabled'])->middleware('admin')->name('settings.alerts.matrix.type-toggle');
    Route::post('/settings/integrations/toggle', [IntegrationsController::class, 'toggleIntegration'])->name('settings.integrations.toggle');
    Route::post('/settings/integrations/ninja', [IntegrationsController::class, 'updateNinja'])->middleware('admin')->name('settings.integrations.ninja.update');
    Route::post('/settings/integrations/ninja/test', [IntegrationsController::class, 'testNinja'])->name('settings.integrations.ninja.test');
    Route::post('/settings/integrations/ninja/sync-backup', [IntegrationsController::class, 'syncNinjaBackup'])->name('settings.integrations.ninja.sync-backup');
    Route::post('/settings/integrations/level', [IntegrationsController::class, 'updateLevel'])->middleware('admin')->name('settings.integrations.level.update');
    Route::post('/settings/integrations/level/test', [IntegrationsController::class, 'testLevel'])->name('settings.integrations.level.test');
    // These two carry their own 'admin' middleware rather than relying on the
    // enclosing group, which is bare 'auth': one writes a vendor credential and
    // the other sends it to a configured host, so neither should be reachable
    // by every authenticated user. The sibling integration routes in this group
    // do not carry it, which is a wider question than this vendor - noted on
    // the card rather than changed here.
    Route::post('/settings/integrations/litsrmm', [IntegrationsController::class, 'updateLitsrmm'])->middleware('admin')->name('settings.integrations.litsrmm.update');
    Route::post('/settings/integrations/litsrmm/test', [IntegrationsController::class, 'testLitsrmm'])->middleware('admin')->name('settings.integrations.litsrmm.test');
    Route::post('/settings/integrations/litsrmm/sync-devices', [IntegrationsController::class, 'syncLitsrmmDevices'])->middleware(['admin', 'throttle:10,1,litsrmm-sync'])->name('settings.integrations.litsrmm.sync-devices');
    Route::post('/settings/integrations/litsrmm/schedule', [IntegrationsController::class, 'updateLitsrmmSchedule'])->middleware('admin')->name('settings.integrations.litsrmm.schedule');
    Route::post('/settings/integrations/screenconnect', [IntegrationsController::class, 'updateScreenConnect'])->middleware('admin')->name('settings.integrations.screenconnect.update');
    Route::post('/settings/integrations/tactical', [IntegrationsController::class, 'updateTactical'])->middleware('admin')->name('settings.integrations.tactical.update');
    Route::post('/settings/integrations/tactical/test', [IntegrationsController::class, 'testTactical'])->name('settings.integrations.tactical.test');
    Route::post('/settings/integrations/tactical/sync-devices', [IntegrationsController::class, 'syncTacticalDevices'])->name('settings.integrations.tactical.sync-devices');
    Route::post('/settings/integrations/tactical/sync-scripts', [IntegrationsController::class, 'syncTacticalScripts'])->name('settings.integrations.tactical.sync-scripts');
    Route::post('/settings/integrations/tactical/provision-alerts', [IntegrationsController::class, 'provisionTacticalAlerts'])->name('settings.integrations.tactical.provision-alerts');
    Route::post('/settings/integrations/comet', [IntegrationsController::class, 'updateComet'])->middleware('admin')->name('settings.integrations.comet.update');
    Route::post('/settings/integrations/comet/auto-configure', [IntegrationsController::class, 'autoConfigureComet'])->middleware('admin')->name('settings.integrations.comet.auto-configure');
    Route::post('/settings/integrations/comet/test', [IntegrationsController::class, 'testComet'])->name('settings.integrations.comet.test');
    Route::post('/settings/integrations/comet/sync-backup', [IntegrationsController::class, 'syncCometBackup'])->name('settings.integrations.comet.sync-backup');
    Route::post('/settings/integrations/plivo', [IntegrationsController::class, 'updatePlivo'])->middleware('admin')->name('settings.integrations.plivo.update');
    Route::post('/settings/integrations/plivo/test', [IntegrationsController::class, 'testPlivo'])->name('settings.integrations.plivo.test');
    Route::post('/settings/integrations/graph', [IntegrationsController::class, 'updateGraph'])->middleware('admin')->name('settings.integrations.graph.update');
    Route::post('/settings/integrations/graph/signature', [IntegrationsController::class, 'updateGraphSignature'])->middleware('admin')->name('settings.integrations.graph.update-signature');
    Route::post('/settings/integrations/graph/test', [IntegrationsController::class, 'testGraph'])->name('settings.integrations.graph.test');
    Route::post('/settings/integrations/calendar', [IntegrationsController::class, 'updateCalendar'])->name('settings.integrations.calendar.update');
    Route::post('/settings/integrations/ai', [IntegrationsController::class, 'updateAi'])->middleware('admin')->name('settings.integrations.ai.update');
    Route::post('/settings/integrations/ai/test', [IntegrationsController::class, 'testAi'])->name('settings.integrations.ai.test');
    Route::post('/settings/integrations/transcription', [IntegrationsController::class, 'updateTranscription'])->middleware('admin')->name('settings.integrations.transcription.update');
    Route::post('/settings/integrations/transcription/test', [IntegrationsController::class, 'testTranscription'])->name('settings.integrations.transcription.test');

    // Settings — NinjaRMM Org Mapping
    Route::get('/settings/integrations/ninja/orgs', [NinjaOrgController::class, 'index'])->name('settings.ninja-orgs.index');
    Route::post('/settings/integrations/ninja/orgs', [NinjaOrgController::class, 'update'])->name('settings.ninja-orgs.update');

    // Settings — Tactical RMM Site Mapping
    Route::get('/settings/integrations/tactical/sites', [TacticalSiteController::class, 'index'])->name('settings.tactical-sites.index');
    Route::post('/settings/integrations/tactical/sites', [TacticalSiteController::class, 'update'])->name('settings.tactical-sites.update');

    // Settings — Level RMM Group Mapping
    Route::get('/settings/integrations/level/groups', [LevelGroupController::class, 'index'])->name('settings.level-groups.index');
    Route::post('/settings/integrations/level/groups', [LevelGroupController::class, 'update'])->name('settings.level-groups.update');

    // Settings — Mesh Customer Mapping
    Route::get('/settings/integrations/mesh/customers', [MeshCustomerController::class, 'index'])->name('settings.mesh-customers.index');
    Route::post('/settings/integrations/mesh/customers', [MeshCustomerController::class, 'update'])->name('settings.mesh-customers.update');
    Route::post('/settings/integrations/mesh', [IntegrationsController::class, 'updateMesh'])->middleware('admin')->name('settings.integrations.mesh.update');
    Route::post('/settings/integrations/mesh/test', [IntegrationsController::class, 'testMesh'])->name('settings.integrations.mesh.test');
    Route::post('/settings/integrations/mesh/sync', [IntegrationsController::class, 'syncMesh'])->name('settings.integrations.mesh.sync');

    // Settings — CIPP Tenant Mapping
    Route::get('/settings/integrations/cipp/tenants', [CippTenantController::class, 'index'])->name('settings.cipp-tenants.index');
    Route::post('/settings/integrations/cipp/tenants', [CippTenantController::class, 'update'])->name('settings.cipp-tenants.update');
    Route::post('/settings/integrations/cipp', [IntegrationsController::class, 'updateCipp'])->middleware('admin')->name('settings.integrations.cipp.update');
    Route::post('/settings/integrations/cipp/test', [IntegrationsController::class, 'testCipp'])->name('settings.integrations.cipp.test');
    // Check setup: admin-only, gated like Connect CIPP MCP (auth.cipp-mcp).
    Route::post('/settings/integrations/cipp/check-setup', [IntegrationsController::class, 'checkCippSetup'])->middleware('admin')->name('settings.integrations.cipp.check-setup');
    Route::post('/settings/integrations/cipp/sync', [IntegrationsController::class, 'syncCipp'])->name('settings.integrations.cipp.sync');
    Route::post('/settings/integrations/cipp/sync-mcp-catalog', [IntegrationsController::class, 'syncCippMcpCatalog'])->name('settings.integrations.cipp.sync-mcp-catalog');
    Route::post('/settings/integrations/cipp/sync-contacts', [IntegrationsController::class, 'syncCippContacts'])->name('settings.integrations.cipp.sync-contacts');
    Route::get('/settings/integrations/cipp/tenants/{domain}/groups', [CippTenantController::class, 'groups'])->where('domain', '.*')->name('settings.cipp-tenants.groups');
    Route::post('/settings/integrations/cipp/sync-devices', [IntegrationsController::class, 'syncCippDevices'])->name('settings.integrations.cipp.sync-devices');

    // Settings — Huntress Organization Mapping
    Route::get('/settings/integrations/huntress/organizations', [\App\Http\Controllers\Web\HuntressOrganizationController::class, 'index'])->name('settings.huntress-orgs.index');
    Route::post('/settings/integrations/huntress/organizations', [\App\Http\Controllers\Web\HuntressOrganizationController::class, 'update'])->name('settings.huntress-orgs.update');
    Route::post('/settings/integrations/huntress/organizations/auto-match', [\App\Http\Controllers\Web\HuntressOrganizationController::class, 'autoMatch'])->name('settings.huntress-orgs.auto-match');
    Route::post('/settings/integrations/huntress/account', [IntegrationsController::class, 'detectHuntressAccount'])->middleware(['admin', 'throttle:6,1'])->name('settings.integrations.huntress.account');
    Route::post('/settings/integrations/huntress/webhooks', [IntegrationsController::class, 'updateHuntressWebhooks'])->middleware('admin')->name('settings.integrations.huntress-webhooks.update');
    Route::post('/settings/integrations/huntress', [IntegrationsController::class, 'updateHuntress'])->name('settings.integrations.huntress.update');
    Route::post('/settings/integrations/huntress/test', [IntegrationsController::class, 'testHuntress'])->name('settings.integrations.huntress.test');
    Route::post('/settings/integrations/huntress/sync', [IntegrationsController::class, 'syncHuntress'])->name('settings.integrations.huntress.sync');
    Route::post('/settings/integrations/huntress/cw', [IntegrationsController::class, 'updateHuntressCw'])->middleware('admin')->name('settings.integrations.huntress-cw.update');
    Route::post('/settings/integrations/huntress/cw/generate-key', [IntegrationsController::class, 'generateHuntressCwKey'])->middleware('admin')->name('settings.integrations.huntress-cw.generate-key');

    // UniFi credentials + Site Mapping (writes the client_unifi_sites pivot — a client may map to several sites)
    Route::get('/settings/integrations/unifi/sites', [\App\Http\Controllers\Web\UnifiSiteController::class, 'index'])->name('settings.unifi-sites.index');
    Route::post('/settings/integrations/unifi/sites', [\App\Http\Controllers\Web\UnifiSiteController::class, 'update'])->name('settings.unifi-sites.update');
    Route::post('/settings/integrations/unifi/sites/auto-match', [\App\Http\Controllers\Web\UnifiSiteController::class, 'autoMatch'])->name('settings.unifi-sites.auto-match');
    Route::post('/settings/integrations/unifi', [IntegrationsController::class, 'updateUnifi'])->middleware('admin')->name('settings.integrations.unifi.update');
    Route::post('/settings/integrations/unifi/test', [IntegrationsController::class, 'testUnifi'])->name('settings.integrations.unifi.test');

    // PowerDMARC credentials + Domain Mapping (writes the client_powerdmarc_domains pivot — a client may map to several domains)
    Route::get('/settings/integrations/powerdmarc/domains', [\App\Http\Controllers\Web\PowerDmarcDomainController::class, 'index'])->name('settings.powerdmarc-domains.index');
    Route::post('/settings/integrations/powerdmarc/domains', [\App\Http\Controllers\Web\PowerDmarcDomainController::class, 'update'])->name('settings.powerdmarc-domains.update');
    // Auto-match WRITES pivot rows, so it is a POST under the web group's CSRF
    // middleware — a GET here is forgeable by an <img> tag or a link prefetcher.
    Route::post('/settings/integrations/powerdmarc/domains/auto-match', [\App\Http\Controllers\Web\PowerDmarcDomainController::class, 'autoMatch'])->name('settings.powerdmarc-domains.auto-match');
    // Per-client API keys (ops 440/442). BOTH halves are credential operations,
    // so both are admin-gated like powerdmarc.update below (#762 pattern). The
    // test is not merely a read: it signs an outbound call with a stored
    // credential, writes verified_at, and its replies say which clients hold a
    // key and whether it is valid — an ungated oracle over credentials the
    // caller may not manage. POST keeps both behind CSRF.
    Route::post('/settings/integrations/powerdmarc/domains/keys', [\App\Http\Controllers\Web\PowerDmarcDomainController::class, 'updateKeys'])->middleware('admin')->name('settings.powerdmarc-domains.keys.update');
    // withTrashed() on the binding: the mapping page deliberately lists a
    // SOFT-DELETED client that still holds a key (its credential must stay
    // revocable) and renders a Test button on that row — a soft-delete-scoped
    // binding would 404 every one of those buttons.
    Route::post('/settings/integrations/powerdmarc/domains/keys/{client}/test', [\App\Http\Controllers\Web\PowerDmarcDomainController::class, 'testKey'])->middleware('admin')->withTrashed()->name('settings.powerdmarc-domains.keys.test');
    // Credential write is admin-only (#762): repointing base_url ships the
    // stored Bearer key to the host it names (#724), so this is the write half
    // of that chain. First route on the UserRole 'admin' gate; widening the
    // gate across the other integration credential writes is #762's follow-up.
    Route::post('/settings/integrations/powerdmarc', [IntegrationsController::class, 'updatePowerDmarc'])->middleware('admin')->name('settings.integrations.powerdmarc.update');
    Route::post('/settings/integrations/powerdmarc/test', [IntegrationsController::class, 'testPowerDmarc'])->name('settings.integrations.powerdmarc.test');

    // Settings — Servosity
    Route::post('/settings/integrations/servosity', [IntegrationsController::class, 'updateServosity'])->middleware('admin')->name('settings.integrations.servosity.update');
    Route::post('/settings/integrations/servosity/test', [IntegrationsController::class, 'testServosity'])->name('settings.integrations.servosity.test');
    Route::post('/settings/integrations/servosity/sync', [IntegrationsController::class, 'syncServosity'])->name('settings.integrations.servosity.sync');
    Route::get('/settings/integrations/servosity/companies', [\App\Http\Controllers\Web\ServosityCompanyController::class, 'index'])->name('settings.servosity-companies.index');
    Route::post('/settings/integrations/servosity/companies', [\App\Http\Controllers\Web\ServosityCompanyController::class, 'update'])->name('settings.servosity-companies.update');
    Route::post('/settings/integrations/servosity/companies/auto-match', [\App\Http\Controllers\Web\ServosityCompanyController::class, 'autoMatch'])->name('settings.servosity-companies.auto-match');

    // Settings — Control D Organization Mapping
    Route::get('/settings/integrations/controld/organizations', [\App\Http\Controllers\Web\ControlDOrganizationController::class, 'index'])->name('settings.controld-orgs.index');
    Route::post('/settings/integrations/controld/organizations', [\App\Http\Controllers\Web\ControlDOrganizationController::class, 'update'])->name('settings.controld-orgs.update');
    Route::post('/settings/integrations/controld/organizations/auto-match', [\App\Http\Controllers\Web\ControlDOrganizationController::class, 'autoMatch'])->name('settings.controld-orgs.auto-match');
    Route::post('/settings/integrations/controld', [IntegrationsController::class, 'updateControlD'])->middleware('admin')->name('settings.integrations.controld.update');
    Route::post('/settings/integrations/controld/test', [IntegrationsController::class, 'testControlD'])->name('settings.integrations.controld.test');
    Route::post('/settings/integrations/controld/sync', [IntegrationsController::class, 'syncControlD'])->name('settings.integrations.controld.sync');
    Route::post('/settings/integrations/controld/sync-devices', [IntegrationsController::class, 'syncControlDDevices'])->name('settings.integrations.controld.sync-devices');

    // Settings — Zorus
    Route::get('/settings/integrations/zorus/customers', [\App\Http\Controllers\Web\ZorusCustomerController::class, 'index'])->name('settings.zorus-customers.index');
    Route::post('/settings/integrations/zorus/customers', [\App\Http\Controllers\Web\ZorusCustomerController::class, 'update'])->name('settings.zorus-customers.update');
    Route::post('/settings/integrations/zorus/customers/auto-match', [\App\Http\Controllers\Web\ZorusCustomerController::class, 'autoMatch'])->name('settings.zorus-customers.auto-match');
    Route::post('/settings/integrations/zorus', [IntegrationsController::class, 'updateZorus'])->middleware('admin')->name('settings.integrations.zorus.update');
    Route::post('/settings/integrations/zorus/test', [IntegrationsController::class, 'testZorus'])->name('settings.integrations.zorus.test');
    Route::post('/settings/integrations/zorus/sync', [IntegrationsController::class, 'syncZorus'])->name('settings.integrations.zorus.sync');
    Route::post('/settings/integrations/zorus/sync-devices', [IntegrationsController::class, 'syncZorusDevices'])->name('settings.integrations.zorus.sync-devices');

    // Settings — AppRiver Customer Mapping
    Route::get('/settings/integrations/appriver/customers', [\App\Http\Controllers\Web\AppRiverCustomerController::class, 'index'])->name('settings.appriver-customers.index');
    Route::post('/settings/integrations/appriver/customers', [\App\Http\Controllers\Web\AppRiverCustomerController::class, 'update'])->name('settings.appriver-customers.update');
    Route::post('/settings/integrations/appriver/customers/auto-match', [\App\Http\Controllers\Web\AppRiverCustomerController::class, 'autoMatch'])->name('settings.appriver-customers.auto-match');
    Route::post('/settings/integrations/appriver', [IntegrationsController::class, 'updateAppRiver'])->middleware('admin')->name('settings.integrations.appriver.update');
    Route::post('/settings/integrations/appriver/test', [IntegrationsController::class, 'testAppRiver'])->name('settings.integrations.appriver.test');
    Route::post('/settings/integrations/appriver/sync', [IntegrationsController::class, 'syncAppRiver'])->name('settings.integrations.appriver.sync');

    // Settings — Printix Tenant Mapping
    Route::get('/settings/integrations/printix/tenants', [\App\Http\Controllers\Web\PrintixTenantController::class, 'index'])->name('settings.printix-tenants.index');
    Route::post('/settings/integrations/printix/tenants', [\App\Http\Controllers\Web\PrintixTenantController::class, 'update'])->name('settings.printix-tenants.update');
    Route::post('/settings/integrations/printix/tenants/auto-match', [\App\Http\Controllers\Web\PrintixTenantController::class, 'autoMatch'])->name('settings.printix-tenants.auto-match');
    Route::post('/settings/integrations/printix', [IntegrationsController::class, 'updatePrintix'])->middleware('admin')->name('settings.integrations.printix.update');
    Route::post('/settings/integrations/printix/test', [IntegrationsController::class, 'testPrintix'])->name('settings.integrations.printix.test');
    Route::post('/settings/integrations/printix/sync', [IntegrationsController::class, 'syncPrintix'])->name('settings.integrations.printix.sync');

    // Settings — Stripe
    Route::post('/settings/integrations/stripe', [IntegrationsController::class, 'updateStripe'])->middleware('admin')->name('settings.integrations.stripe.update');
    Route::post('/settings/integrations/stripe/test', [IntegrationsController::class, 'testStripe'])->name('settings.integrations.stripe.test');
    Route::post('/settings/integrations/autoelevate', [IntegrationsController::class, 'updateAutoElevate'])->middleware('admin')->name('settings.integrations.autoelevate.update');
    Route::post('/settings/integrations/autoelevate/test', [IntegrationsController::class, 'testAutoElevate'])->middleware(['admin', 'throttle:6,1'])->name('settings.integrations.autoelevate.test');
    // Settings — AutoElevate Company Mapping (stage 2; admin-only like the stage 1 routes)
    Route::get('/settings/integrations/autoelevate/companies', [\App\Http\Controllers\Web\AutoElevateCompanyController::class, 'index'])->middleware('admin')->name('settings.autoelevate-companies.index');
    Route::post('/settings/integrations/autoelevate/companies', [\App\Http\Controllers\Web\AutoElevateCompanyController::class, 'update'])->middleware('admin')->name('settings.autoelevate-companies.update');
    // POST, not GET: autoMatch() writes client rows and spends a vendor read, so it must carry
    // the CSRF token and must not be reachable by an <img> tag or a link prefetcher.
    Route::post('/settings/integrations/autoelevate/companies/auto-match', [\App\Http\Controllers\Web\AutoElevateCompanyController::class, 'autoMatch'])->middleware('admin')->name('settings.autoelevate-companies.auto-match');
    Route::post('/settings/integrations/benjipays', [IntegrationsController::class, 'updateBenjiPays'])->middleware('admin')->name('settings.integrations.benjipays.update');
    Route::post('/settings/integrations/benjipays/test', [IntegrationsController::class, 'testBenjiPays'])->middleware(['admin', 'throttle:6,1'])->name('settings.integrations.benjipays.test');
    Route::post('/settings/integrations/benjipays/pay-online', [IntegrationsController::class, 'updateBenjiPaysPayOnline'])->middleware('admin')->name('settings.integrations.benjipays.pay-online');
    Route::get('/settings/integrations/stripe/customers', [\App\Http\Controllers\Web\StripeCustomerController::class, 'index'])->name('settings.stripe-customers.index');
    Route::post('/settings/integrations/stripe/customers', [\App\Http\Controllers\Web\StripeCustomerController::class, 'update'])->name('settings.stripe-customers.update');
    Route::post('/settings/integrations/stripe/customers/auto-match', [\App\Http\Controllers\Web\StripeCustomerController::class, 'autoMatch'])->name('settings.stripe-customers.auto-match');

    // Settings — Avatars
    Route::post('/settings/integrations/avatars', [IntegrationsController::class, 'updateAvatars'])->name('settings.integrations.avatars.update');

    // Settings — Ticket Automation
    Route::post('/settings/integrations/tickets', [IntegrationsController::class, 'updateTicketSettings'])->name('settings.integrations.tickets.update');

    // Settings — AI Triage. Admin only.
    Route::post('/settings/integrations/triage', [IntegrationsController::class, 'updateTriage'])->middleware('admin')->name('settings.integrations.triage.update');

    // Settings — AI Assistant
    Route::post('/settings/integrations/assistant', [IntegrationsController::class, 'updateAssistant'])->name('settings.integrations.assistant.update');

    // Settings — AI Intake (per-channel front-door gates)
    Route::post('/settings/integrations/intake', [IntegrationsController::class, 'updateIntake'])->name('settings.integrations.intake.update');

    // Settings — AI Technician
    // Admin-gated, not merely `auth`: the form's "absent = off" semantics make every
    // save rewrite the coverage toggles (technician_enabled, emergency backstop), so
    // an authenticated non-admin staff session must not reach it (psa #1344 for this
    // action only; the rest of the page is unchanged). The scheduled-execution
    // checkbox this form once carried is gone: scheduling is the execute_at tool
    // parameter under the per-tool token grant, not a settings switch.
    Route::post('/settings/integrations/technician', [IntegrationsController::class, 'updateTechnician'])->middleware('admin')->name('settings.integrations.technician.update');
    // psa-2wwh: the emergency brake gets its OWN route, deliberately NOT folded into
    // updateTechnician. That form's semantics are "absent = off", so sharing it would
    // let an unrelated settings save silently disarm the kill switch mid-incident.
    Route::post('/settings/integrations/technician/kill-switch', [IntegrationsController::class, 'updateTechnicianKillSwitch'])->name('settings.integrations.technician.kill-switch');
    Route::post('/settings/integrations/teams-bot', [IntegrationsController::class, 'updateTeamsBot'])->middleware('admin')->name('settings.integrations.teams-bot.update');
    Route::delete('/settings/integrations/personas/{persona}/conversation-binding', [IntegrationsController::class, 'unbindPersonaConversation'])->middleware('admin')->name('settings.integrations.persona.unbind-conversation');

    // Settings — T2T / HelpDesk Buttons
    Route::post('/settings/integrations/t2t', [IntegrationsController::class, 'updateT2t'])->middleware('admin')->name('settings.integrations.t2t.update');
    Route::post('/settings/integrations/t2t/generate-key', [IntegrationsController::class, 'generateT2tKey'])->middleware('admin')->name('settings.integrations.t2t.generate-key');
    // Admin-gated inside the action, not here — see IntegrationsController::testHdbApi().
    Route::post('/settings/integrations/hdb-api/test', [IntegrationsController::class, 'testHdbApi'])->name('settings.integrations.hdb-api.test');

    // Settings — QBO
    Route::post('/settings/integrations/qbo', [IntegrationsController::class, 'updateQbo'])->middleware('admin')->name('settings.integrations.qbo.update');
    Route::post('/settings/integrations/qbo/sales-term', [IntegrationsController::class, 'updateQboSalesTerm'])->middleware('admin')->name('settings.integrations.qbo.sales-term');
    Route::post('/settings/integrations/qbo/disconnect', [QboController::class, 'disconnect'])->middleware('admin')->name('settings.qbo.disconnect');
    Route::get('/settings/integrations/qbo/clients', [QboClientMatchController::class, 'index'])->name('settings.qbo-clients.index');
    Route::post('/settings/integrations/qbo/clients', [QboClientMatchController::class, 'update'])->name('settings.qbo-clients.update');
    Route::post('/settings/integrations/qbo/clients/auto-match', [QboClientMatchController::class, 'autoMatch'])->name('settings.qbo-clients.auto-match');

    // Settings — Client Portal
    Route::post('/settings/integrations/portal', [IntegrationsController::class, 'updatePortal'])->middleware('admin')->name('settings.integrations.portal.update');

    // QBO OAuth
    Route::get('/auth/quickbooks', [QboController::class, 'redirect'])->middleware('admin')->name('auth.qbo');
    Route::get('/auth/quickbooks/callback', [QboController::class, 'callback'])->middleware('admin')->name('auth.qbo.callback');

    // AppRiver OAuth
    Route::get('/auth/appriver', [\App\Http\Controllers\Web\AppRiverOAuthController::class, 'redirect'])->middleware('admin')->name('auth.appriver');
    Route::get('/auth/appriver/callback', [\App\Http\Controllers\Web\AppRiverOAuthController::class, 'callback'])->middleware('admin')->name('auth.appriver.callback');

    // CIPP MCP delegated connector (auth-code + PKCE, CIPP v11+). Admin-only: it
    // grants the PSA a standing delegated sign-in to CIPP.
    Route::get('/auth/cipp-mcp', [\App\Http\Controllers\Web\CippMcpOAuthController::class, 'redirect'])->middleware('admin')->name('auth.cipp-mcp');
    Route::get('/auth/cipp-mcp/callback', [\App\Http\Controllers\Web\CippMcpOAuthController::class, 'callback'])->middleware('admin')->name('auth.cipp-mcp.callback');

    // Carbon Connect MCP (card PEYvh4NL): OAuth + PKCE with dynamic registration.
    // Admin-only, as Connect CIPP MCP: it grants the PSA a standing Carbon sign-in.
    Route::get('/auth/carbon-mcp', [\App\Http\Controllers\Web\CarbonMcpOAuthController::class, 'redirect'])->middleware('admin')->name('auth.carbon-mcp');
    Route::get('/auth/carbon-mcp/callback', [\App\Http\Controllers\Web\CarbonMcpOAuthController::class, 'callback'])->middleware('admin')->name('auth.carbon-mcp.callback');
    Route::post('/auth/carbon-mcp/disconnect', [\App\Http\Controllers\Web\CarbonMcpOAuthController::class, 'disconnect'])->middleware('admin')->name('auth.carbon-mcp.disconnect');
    Route::post('/settings/integrations/carbon/sync-mcp-catalog', [IntegrationsController::class, 'syncCarbonMcpCatalog'])->middleware('admin')->name('settings.integrations.carbon.sync-mcp-catalog');

    // AJAX endpoints (must be in web.php for session auth, NOT api.php)
    Route::get('/api/qbo/customers', [QboController::class, 'customers'])->name('api.qbo.customers');
    Route::get('/api/ninja/orgs', [NinjaOrgController::class, 'apiOrgs'])->name('api.ninja.orgs');
    Route::get('/api/level/groups', [LevelGroupController::class, 'apiGroups'])->name('api.level.groups');
    Route::get('/api/clients/search', [NinjaOrgController::class, 'apiClientSearch'])->name('api.clients.search');
    Route::get('/api/clients/search-all', [\App\Http\Controllers\Web\ProspectController::class, 'search'])->name('clients.search');
    Route::get('/api/tickets/search', [TicketController::class, 'apiSearch'])->name('api.tickets.search');
    Route::get('/api/clients/{client}/contacts', [ClientController::class, 'contacts'])->name('api.clients.contacts');
    Route::get('/api/clients/{client}/assets', [ClientController::class, 'assets'])->name('api.clients.assets');
    Route::get('/api/clients/{client}/active-contracts', [ClientController::class, 'activeContracts'])->name('api.clients.active-contracts');

    // Assets (top-level)
    Route::get('/assets', [AssetController::class, 'indexAll'])->name('assets.index');
    Route::get('/assets/create', [AssetController::class, 'create'])->name('assets.create');
    Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
    Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
    Route::get('/assets/{asset}/edit', [AssetController::class, 'edit'])->name('assets.edit');
    Route::patch('/assets/{asset}', [AssetController::class, 'update'])->name('assets.update');
    Route::post('/assets/{asset}/tags', [EntityTagController::class, 'asset'])->name('assets.tags.sync');
    Route::delete('/assets/{asset}', [AssetController::class, 'destroy'])->name('assets.destroy');
    Route::post('/assets/{asset}/restore', [AssetController::class, 'restore'])->name('assets.restore');
    Route::post('/assets/{asset}/merge', [AssetController::class, 'merge'])->name('assets.merge');
    Route::post('/assets/{asset}/controld/link', [AssetController::class, 'linkControlD'])->name('assets.controld.link');
    Route::post('/assets/{asset}/controld/unlink', [AssetController::class, 'unlinkControlD'])->name('assets.controld.unlink');
    Route::get('/assets/{asset}/controld/activity', [AssetController::class, 'controldActivity'])->name('assets.controld.activity');
    Route::post('/assets/{asset}/zorus/link', [AssetController::class, 'linkZorus'])->name('assets.zorus.link');
    Route::post('/assets/{asset}/zorus/unlink', [AssetController::class, 'unlinkZorus'])->name('assets.zorus.unlink');
    Route::post('/assets/{asset}/comet/toggle-backup', [AssetController::class, 'toggleCometBackup'])->name('assets.comet.toggle-backup');
    Route::post('/assets/{asset}/servosity/toggle-backup', [AssetController::class, 'toggleServosityBackup'])->name('assets.servosity.toggle-backup');
    Route::post('/assets/{asset}/tactical/run-script', [AssetController::class, 'runTacticalScript'])->name('assets.run-tactical-script');
    Route::post('/assets/{asset}/tactical/reboot', [AssetController::class, 'rebootTacticalAgent'])->name('assets.reboot-tactical');
    Route::post('/assets/{asset}/tactical/recover', [AssetController::class, 'recoverTacticalAgent'])->name('assets.recover-tactical');
    Route::post('/assets/{asset}/tactical/maintenance', [AssetController::class, 'setTacticalMaintenance'])->name('assets.maintenance-tactical');
    // Local only: releases the agent binding, no vendor call (TacticalAssetUnlinkService).
    Route::post('/assets/{asset}/tactical/unlink', [AssetController::class, 'unlinkTactical'])->withTrashed()->name('assets.tactical-unlink');
    // Asset Sources S1: refresh-now runs the shared Sync now pipeline, so it shares the
    // sync route's request throttle bucket (prefix source-sync, keyed per user).
    Route::post('/assets/{asset}/tactical/refresh', [AssetController::class, 'refreshTactical'])
        ->middleware('throttle:30,1,source-sync')->name('assets.tactical-refresh');
    Route::post('/assets/{asset}/tactical/command', [AssetController::class, 'runTacticalCommand'])->name('assets.run-tactical-command');
    Route::post('/assets/{asset}/tactical/shutdown', [AssetController::class, 'shutdownTacticalAgent'])->name('assets.shutdown-tactical');
    Route::post('/assets/{asset}/tactical/meshcentral', [AssetController::class, 'openTacticalMeshCentral'])
        ->middleware('throttle:30,1')->name('assets.tactical-meshcentral');
    Route::post('/assets/{asset}/users', [AssetController::class, 'addUser'])->name('assets.add-user');
    Route::delete('/assets/{asset}/users/{person}', [AssetController::class, 'removeUser'])->name('assets.remove-user');
    Route::post('/assets/{asset}/users/{person}/primary', [AssetController::class, 'setPrimaryUser'])->name('assets.set-primary-user');
    Route::get('/assets/{asset}/tickets', [AssetController::class, 'tickets'])->name('assets.tickets');
    Route::get('/assets/{asset}/quick-look', [AssetController::class, 'quickLook'])->name('assets.quickLook');
    Route::get('/assets/{asset}/device-data/{section}', [AssetController::class, 'deviceData'])->name('assets.deviceData');
    Route::post('/assets/{asset}/sources/{source}/sync', \App\Http\Controllers\Web\AssetSourceSyncController::class)
        ->whereIn('source', \App\Services\AssetSources\AssetSources::ORDER)
        // 30 requests per user per minute (the meshcentral precedent), answered 429 before
        // the pipeline runs, so refusals cannot grow the append-only audit table without limit.
        // The prefix gives Sync now its own bucket instead of sharing other throttle:N,1 routes'.
        ->middleware('throttle:30,1,source-sync')
        ->name('assets.sources.sync');

    // Assets (per-client)
    Route::get('/clients/{client}/assets', [ClientController::class, 'assetList'])->name('clients.assets');

    // Contracts (top-level index + nested under clients)
    Route::get('/contracts', [ContractController::class, 'indexAll'])->name('contracts.index-all');
    Route::post('/contracts/bulk-action', [ContractController::class, 'bulkAction'])->name('contracts.bulk-action');
    Route::get('/clients/{client}/contracts', [ClientController::class, 'contracts'])->name('clients.contracts');
    Route::get('/clients/{client}/contracts/create', [ContractController::class, 'create'])->name('contracts.create');
    Route::post('/clients/{client}/contracts', [ContractController::class, 'store'])->name('contracts.store');
    Route::get('/contracts/{contract}', [ContractController::class, 'show'])->name('contracts.show');
    Route::get('/contracts/{contract}/tickets', [ContractController::class, 'tickets'])->name('contracts.tickets');
    Route::get('/contracts/{contract}/invoices', [ContractController::class, 'invoices'])->name('contracts.invoices');
    Route::patch('/contracts/{contract}', [ContractController::class, 'update'])->name('contracts.update');
    Route::post('/contracts/{contract}/prepay/adjust', [ContractController::class, 'prepayAdjust'])->name('contracts.prepay-adjust');
    Route::post('/contracts/{contract}/prepay/transfer', [ContractController::class, 'prepayTransfer'])->name('contracts.prepay-transfer');
    Route::post('/contracts/{contract}/prepay/initialize', [ContractController::class, 'initializePrepay'])->name('contracts.initialize-prepay');
    Route::put('/contracts/{contract}/portal-sku', [ContractController::class, 'updatePortalSku'])->name('contracts.update-portal-sku');
    Route::put('/contracts/{contract}/alert-settings', [ContractController::class, 'updateAlertSettings'])->name('contracts.update-alert-settings');
    Route::put('/contracts/{contract}/sla-terms', [ContractController::class, 'updateSlaTerms'])->name('contracts.update-sla-terms');

    // Contract Documents
    Route::post('/contracts/{contract}/documents', [ContractDocumentController::class, 'store'])->name('contracts.upload-document');
    Route::get('/contracts/{contract}/documents/{document}/download', [ContractDocumentController::class, 'download'])->name('contracts.download-document');
    Route::delete('/contracts/{contract}/documents/{document}', [ContractDocumentController::class, 'destroy'])->name('contracts.delete-document');
    Route::post('/contracts/{contract}/documents/{document}/resummarize', [ContractDocumentController::class, 'resummarize'])->name('contracts.resummarize-document');
    Route::get('/contracts/{contract}/documents/{document}/status', [ContractDocumentController::class, 'status'])->name('contracts.document-status');

    // Contract Assignments
    Route::post('/contracts/{contract}/assets', [ContractAssignmentController::class, 'assignAsset'])->name('contracts.assign-asset');
    Route::delete('/contracts/{contract}/assets/{asset}', [ContractAssignmentController::class, 'unassignAsset'])->name('contracts.unassign-asset');
    Route::post('/contracts/{contract}/people', [ContractAssignmentController::class, 'assignPerson'])->name('contracts.assign-person');
    Route::delete('/contracts/{contract}/people/{person}', [ContractAssignmentController::class, 'unassignPerson'])->name('contracts.unassign-person');
    Route::post('/contracts/{contract}/rules', [ContractAssignmentController::class, 'storeRule'])->name('contracts.store-rule');
    Route::delete('/rules/{rule}', [ContractAssignmentController::class, 'destroyRule'])->name('rules.destroy');
    Route::post('/contracts/{contract}/evaluate-rules', [ContractAssignmentController::class, 'evaluateRules'])->name('contracts.evaluate-rules');

    // Recurring Profiles (top-level index + nested under contracts)
    Route::get('/profiles', [RecurringProfileController::class, 'index'])->name('profiles.index');
    Route::post('/profiles/bulk-action', [RecurringProfileController::class, 'bulkAction'])->name('profiles.bulk-action');
    Route::get('/contracts/{contract}/profiles/create', [RecurringProfileController::class, 'create'])->name('profiles.create');
    Route::post('/contracts/{contract}/profiles', [RecurringProfileController::class, 'store'])->name('profiles.store');
    Route::get('/profiles/{profile}', [RecurringProfileController::class, 'show'])->name('profiles.show');
    Route::patch('/profiles/{profile}', [RecurringProfileController::class, 'update'])->name('profiles.update');
    Route::get('/profiles/{profile}/preview', [RecurringProfileController::class, 'preview'])->name('profiles.preview');
    Route::post('/profiles/{profile}/generate', [RecurringProfileController::class, 'generate'])->name('profiles.generate');

    // Prepay Dashboard
    Route::get('/prepay', [PrepayController::class, 'index'])->name('prepay.index');

    // Invoices
    Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::post('/invoices/bulk-action', [InvoiceController::class, 'bulkAction'])->middleware('throttle:60,1,bulk-money:')->name('invoices.bulk-action');
    Route::get('/invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
    Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
    Route::get('/invoices/{invoice}/edit', [InvoiceController::class, 'edit'])->name('invoices.edit');
    Route::patch('/invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');
    Route::post('/invoices/import-stripe', [InvoiceController::class, 'importFromStripe'])->name('invoices.import-stripe');
    Route::post('/invoices/{invoice}/push-qbo', [InvoiceController::class, 'pushToQbo'])->name('invoices.push-qbo');
    Route::post('/invoices/{invoice}/sync-qbo', [InvoiceController::class, 'syncFromQbo'])->name('invoices.sync-qbo');
    Route::post('/invoices/{invoice}/benjipays-preview', [InvoiceController::class, 'previewBenjiPaysLink'])->middleware(['admin', 'throttle:6,1'])->name('invoices.benjipays-preview');
    Route::post('/invoices/{invoice}/push-stripe', [InvoiceController::class, 'pushToStripe'])->name('invoices.push-stripe');
    Route::post('/invoices/{invoice}/sync-stripe', [InvoiceController::class, 'syncFromStripe'])->name('invoices.sync-stripe');
    Route::post('/invoices/{invoice}/send-stripe', [InvoiceController::class, 'sendFromStripe'])->name('invoices.send-stripe');
    Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])->name('invoices.void');
    Route::post('/invoices/{invoice}/mark-paid', [InvoiceController::class, 'markPaid'])->name('invoices.mark-paid');

    // Profitability
    Route::get('/profitability', [ProfitabilityController::class, 'index'])->name('profitability.index');
    Route::get('/profitability/clients/{client}', [ProfitabilityController::class, 'client'])->name('profitability.client');
    Route::get('/profitability/contracts/{contract}', [ProfitabilityController::class, 'contract'])->name('profitability.contract');

    // QBO Financials (bank balances + expenses)
    Route::get('/qbo/financials', [QboFinancialsController::class, 'index'])->name('qbo.financials.index');
    Route::post('/qbo/financials/sync', [QboFinancialsController::class, 'sync'])->name('qbo.financials.sync');

    // Reports
    Route::get('/reseller-report', [ResellerReportController::class, 'index'])->name('reseller-report.index');
    Route::get('/reports/time', [TimeReportController::class, 'index'])->name('reports.time');

    // License Types
    Route::get('/license-types', [LicenseTypeController::class, 'index'])->name('license-types.index');
    Route::get('/license-types/create', [LicenseTypeController::class, 'create'])->name('license-types.create');
    Route::post('/license-types', [LicenseTypeController::class, 'store'])->name('license-types.store');
    Route::get('/license-types/{licenseType}', [LicenseTypeController::class, 'show'])->name('license-types.show');
    Route::get('/license-types/{licenseType}/edit', [LicenseTypeController::class, 'edit'])->name('license-types.edit');
    Route::patch('/license-types/{licenseType}', [LicenseTypeController::class, 'update'])->name('license-types.update');

    // Licenses
    Route::get('/licenses', [LicenseController::class, 'index'])->name('licenses.index');
    Route::get('/licenses/create', [LicenseController::class, 'create'])->name('licenses.create');
    Route::post('/licenses', [LicenseController::class, 'store'])->name('licenses.store');
    Route::patch('/licenses/{license}', [LicenseController::class, 'update'])->name('licenses.update');
    Route::delete('/licenses/{license}', [LicenseController::class, 'destroy'])->name('licenses.destroy');
    Route::patch('/licenses/{license}/quantity', [LicenseController::class, 'updateQuantity'])->name('licenses.update-quantity');
    Route::post('/contracts/{contract}/licenses', [LicenseController::class, 'assignToContract'])->name('contracts.assign-license');
    Route::post('/contracts/{contract}/licenses/assign-all', [LicenseController::class, 'assignAllToContract'])->name('contracts.assign-all-licenses');
    Route::delete('/contracts/{contract}/licenses/{license}', [LicenseController::class, 'unassignFromContract'])->name('contracts.unassign-license');

    // SKUs
    Route::get('/skus', [SkuController::class, 'index'])->name('skus.index');
    Route::get('/skus/create', [SkuController::class, 'create'])->name('skus.create');
    Route::post('/skus', [SkuController::class, 'store'])->name('skus.store');
    Route::get('/skus/{sku}/edit', [SkuController::class, 'edit'])->name('skus.edit');
    Route::patch('/skus/{sku}', [SkuController::class, 'update'])->name('skus.update');
    Route::delete('/skus/{sku}', [SkuController::class, 'destroy'])->name('skus.destroy');
    Route::post('/skus/bulk-action', [SkuController::class, 'bulkAction'])->name('skus.bulk-action');
    Route::post('/skus/import-qbo', [SkuController::class, 'importFromQbo'])->name('skus.import-qbo');
    Route::post('/skus/{sku}/push-qbo', [SkuController::class, 'pushToQbo'])->name('skus.push-qbo');
    Route::post('/skus/import-stripe', [SkuController::class, 'importFromStripe'])->name('skus.import-stripe');
    Route::post('/skus/{sku}/push-stripe', [SkuController::class, 'pushToStripe'])->name('skus.push-stripe');
    Route::get('/api/skus/search', [SkuController::class, 'apiSearch'])->name('api.skus.search');

    // Softphone (opens as popup window, not iframe)
    Route::get('/softphone', fn () => view('softphone.index'))
        ->name('softphone');

    // About
    Route::get('/about', [AboutController::class, 'index'])->name('about');
    Route::post('/about/check-updates', [AboutController::class, 'checkForUpdates'])->name('about.check-updates');

    // Client Wiki (spec docs/superpowers/specs/2026-06-12-client-wiki-design.md §8)
    // search and CRUD live at /wiki-search and /wiki-pages/* to stay ahead of the wiki/{slug} catch-all
    Route::post('/wiki-facts/{fact}/confirm', [WikiFactController::class, 'confirm'])->name('wiki.facts.confirm');
    Route::post('/wiki-facts/{fact}/retire', [WikiFactController::class, 'retire'])->name('wiki.facts.retire');
    Route::patch('/wiki-facts/{fact}/correct', [WikiFactController::class, 'correct'])->name('wiki.facts.correct');
    Route::post('/wiki-facts/{fact}/resolve', [WikiFactController::class, 'resolve'])->name('wiki.facts.resolve');
    Route::get('/wiki', [WikiController::class, 'index'])->name('wiki.index');
    Route::get('/wiki-search', [WikiController::class, 'search'])->name('wiki.search');
    Route::get('/wiki-pages/create', [WikiController::class, 'create'])->name('wiki.create');
    Route::post('/wiki-pages', [WikiController::class, 'store'])->name('wiki.store');
    Route::get('/wiki-pages/{page}/edit', [WikiController::class, 'edit'])->name('wiki.edit');
    Route::patch('/wiki-pages/{page}', [WikiController::class, 'update'])->name('wiki.update');
    Route::get('/wiki-pages/{page}/history', [WikiController::class, 'history'])->name('wiki.history');
    Route::post('/wiki-pages/{page}/archive', [WikiController::class, 'archive'])->name('wiki.archive');
    Route::get('/wiki/{slug}', [WikiController::class, 'show'])
        ->where('slug', '.*')->name('wiki.show');
    Route::get('/clients/{client}/wiki', [WikiController::class, 'clientIndex'])->name('clients.wiki.index');
    Route::get('/clients/{client}/wiki/{slug}', [WikiController::class, 'clientShow'])
        ->where('slug', '.*')->name('clients.wiki.show');

    // AI Assistant
    // psa-uw2o: grouped behind `assistant.enabled` so the toggle is visibly a
    // real off switch where the routes are read. The binding that actually
    // enforces it lives on AssistantController (HasMiddleware), so a route to
    // that controller added ANYWHERE is gated — a group only covers what is
    // written inside it (psa-uw2o.2).
    Route::middleware('assistant.enabled')->group(function () {
        Route::post('/assistant/conversations', [AssistantController::class, 'createConversation'])->name('assistant.create');
        Route::get('/assistant/conversations/for-ticket/{ticket}', [AssistantController::class, 'forTicket'])->name('assistant.for-ticket');
        Route::get('/assistant/conversations/{conversation}', [AssistantController::class, 'getMessages'])->name('assistant.show');
        Route::post('/assistant/conversations/{conversation}/messages', [AssistantController::class, 'sendMessage'])
            ->middleware('throttle:10,1')
            ->name('assistant.message');
        Route::post('/assistant/conversations/{conversation}/save-note', [AssistantController::class, 'saveNote'])->name('assistant.save-note');
        Route::get('/assistant/general', [AssistantController::class, 'general'])->name('assistant.general');
    });

    Route::post('/cockpit/phone-call-resolutions/{proposal}/approve', [\App\Http\Controllers\Web\PhoneCallResolutionController::class, 'approve'])->name('phone-call-resolutions.approve')->middleware('throttle:30,1');
    Route::post('/cockpit/phone-call-resolutions/{proposal}/deny', [\App\Http\Controllers\Web\PhoneCallResolutionController::class, 'deny'])->name('phone-call-resolutions.deny')->middleware('throttle:30,1');
    Route::post('/cockpit/phone-call-actions/{proposal}/approve', [\App\Http\Controllers\Web\PhoneCallActionController::class, 'approve'])->name('phone-call-actions.approve')->middleware('throttle:30,1');
    Route::post('/cockpit/phone-call-actions/{proposal}/deny', [\App\Http\Controllers\Web\PhoneCallActionController::class, 'deny'])->name('phone-call-actions.deny')->middleware('throttle:30,1');
    Route::post('/cockpit/time-entry-billing/{proposal}/approve', [\App\Http\Controllers\Web\TimeEntryBillingController::class, 'approve'])->name('time-entry-billing.approve')->middleware('throttle:30,1');
    Route::post('/cockpit/time-entry-billing/{proposal}/deny', [\App\Http\Controllers\Web\TimeEntryBillingController::class, 'deny'])->name('time-entry-billing.deny')->middleware('throttle:30,1');
    Route::post('/cockpit/time-entry-moves/{proposal}/approve', [\App\Http\Controllers\Web\TicketContractChangeController::class, 'approve'])->name('time-entry-moves.approve')->middleware('throttle:30,1');
    Route::post('/cockpit/time-entry-moves/{proposal}/deny', [\App\Http\Controllers\Web\TicketContractChangeController::class, 'deny'])->name('time-entry-moves.deny')->middleware('throttle:30,1');
    Route::post('/cockpit/email-resolutions/{proposal}/approve', [\App\Http\Controllers\Web\EmailResolutionController::class, 'approve'])->name('email-resolutions.approve')->middleware('throttle:30,1');
    Route::post('/cockpit/email-resolutions/{proposal}/deny', [\App\Http\Controllers\Web\EmailResolutionController::class, 'deny'])->name('email-resolutions.deny')->middleware('throttle:30,1');

    // Scheduled execution: the schedule form is gone (the run time is the execute_at
    // parameter on the proposal; the ordinary cockpit Approve admits it). Cancel stays.
    Route::post('/cockpit/runs/{run}/schedule/cancel', [\App\Http\Controllers\Web\ScheduledMailboxController::class, 'cancel'])->name('cockpit.schedule.cancel')->middleware('throttle:30,1');

    // AI Technician cockpit (Plan 1B)
    Route::get('/cockpit', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'index'])->name('cockpit.index');
    Route::post('/cockpit/undo', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'undo'])->name('cockpit.undo')->middleware('throttle:60,1');
    Route::post('/cockpit/runs/{run}/approve', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'approve'])->name('cockpit.approve');
    // PSA-539: the read the cockpit polls after an approve or hold got no answer within 12 s.
    // Same group, middleware and admin check as cockpit.approve; GET only; the state alone.
    Route::get('/cockpit/runs/{run}/state', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'state'])->name('cockpit.state');
    Route::post('/cockpit/runs/{run}/deny', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'deny'])->name('cockpit.deny');
    // psa-y4ft.1: one-click reopen for an autonomous DIRECT close (durable lane action, not the 5-min undo toast).
    Route::post('/cockpit/runs/{run}/reopen', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'reopenDirectClose'])->name('cockpit.reopen')->middleware('throttle:60,1');
    // bd psa-xr84 — offline-script queue: cancel a queued_offline action, or re-confirm one that expired.
    Route::post('/cockpit/runs/{run}/cancel', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'cancel'])->name('cockpit.cancel');
    Route::post('/cockpit/runs/{run}/reconfirm', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'reconfirm'])->name('cockpit.reconfirm');
    // Increment H — resolve a held flag (no execution): acknowledge (→ Done) or dismiss (→ Denied).
    Route::post('/cockpit/runs/{run}/acknowledge', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'acknowledge'])->name('cockpit.acknowledge');
    Route::post('/cockpit/runs/{run}/dismiss', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'dismiss'])->name('cockpit.dismiss');
    // Throttled: each correction dispatches an Opus re-assessment, so cap the rate (parity
    // with the assistant message route). A correction-driven run skips the depth-cap (psa-rmus),
    // so the bounds for this path are: this rate-limit + supersede-first (it replaces the pending
    // proposal rather than accumulating) + the agent's daily token budget.
    Route::post('/cockpit/runs/{run}/correct', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'correct'])->name('cockpit.correct')->middleware('throttle:20,1');
    // Intake duplicate lane — explicitly confirmed merge with a chosen survivor.
    Route::post('/cockpit/runs/{run}/intake-merge', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'intakeMerge'])->name('cockpit.intake-merge')->middleware('throttle:60,1');
    // Dismiss is visibility-only and retains its independent undo.
    Route::post('/cockpit/runs/{run}/intake-dismiss', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'intakeDismiss'])->name('cockpit.intake-dismiss')->middleware('throttle:60,1');
    // psa-xcyo Task 6b: spam lane — one-tap mark-followed-up + block number for a suspected-spam call.
    Route::post('/cockpit/calls/{call}/intake-spam-block', [\App\Http\Controllers\Web\TechnicianCockpitController::class, 'intakeSpamBlock'])->name('cockpit.intake-spam-block')->middleware('throttle:60,1');
});
