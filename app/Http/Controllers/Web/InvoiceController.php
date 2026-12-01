<?php

namespace App\Http\Controllers\Web;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvoiceStoreRequest;
use App\Http\Requests\InvoiceUpdateRequest;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Sku;
use App\Services\BenjiPays\BenjiPaysException;
use App\Services\BenjiPays\BenjiPaysPayOnline;
use App\Services\InvoiceService;
use App\Services\InvoiceVoidService;
use App\Services\Qbo\QboClientException;
use App\Services\Qbo\QboSyncService;
use App\Services\Stripe\StripeClient;
use App\Services\Stripe\StripeClientException;
use App\Services\Stripe\StripeSyncService;
use App\Support\BenjiPaysConfig;
use App\Support\StripeConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class InvoiceController extends Controller
{
    /** How long one manual push may hold its per-invoice lock before it lapses. */
    private const MANUAL_PUSH_LOCK_SECONDS = 300;

    public function __construct(
        private readonly InvoiceService $invoiceService,
    ) {}

    public function index(Request $request)
    {
        $query = Invoice::query()
            ->with(['client', 'contract', 'profile'])
            ->orderByDesc('invoice_date');

        if ($request->filled('client_id')) {
            $query->forClient($request->query('client_id'));
        }

        if ($request->filled('contract_id')) {
            $query->where('contract_id', $request->query('contract_id'));
        }

        if ($request->filled('status')) {
            $query->statusFilter($request->query('status'));
        }

        if ($request->filled('from_date')) {
            $query->where('invoice_date', '>=', $request->query('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->where('invoice_date', '<=', $request->query('to_date'));
        }

        $invoices = $query->paginate(25)->withQueryString();

        return view('invoices.index', [
            'invoices' => $invoices,
            'clients' => Client::operational()->orderBy('name')->get(['id', 'name']),
            'statuses' => InvoiceStatus::filterOptions(),
            'filters' => $request->only(['client_id', 'contract_id', 'status', 'from_date', 'to_date']),
        ]);
    }

    public function create(Request $request)
    {
        $clients = Client::operational()->orderBy('name')->get(['id', 'name']);
        $skus = Sku::active()->orderBy('name')->get();

        // Pre-load contracts grouped by client for JS cascading dropdown
        $contracts = Contract::where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'client_id', 'name', 'payment_terms_days']);

        $contractsByClient = $contracts->groupBy('client_id')
            ->map(fn ($group) => $group->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'payment_terms_days' => $c->payment_terms_days,
            ])->values());

        return view('invoices.create', [
            'clients' => $clients,
            'skus' => $skus,
            'contractsByClient' => $contractsByClient,
            'preselectedClientId' => $request->query('client_id'),
            'preselectedContractId' => $request->query('contract_id'),
        ]);
    }

    public function store(InvoiceStoreRequest $request)
    {
        $invoice = $this->invoiceService->createInvoice(
            $request->validated(),
            $request->user(),
        );

        return redirect()->route('invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_number} created.");
    }

    public function show(Invoice $invoice)
    {
        // statusChangeLogs.changedBy: the Status History panel names the staff
        // member on every staff-sourced row (#1173).
        $invoice->load(['client', 'contract', 'profile', 'lines', 'statusChangeLogs.changedBy']);

        $qboViewUrl = null;
        if ($invoice->qbo_invoice_id) {
            $qboEnv = Setting::getValue('qbo_environment', 'production');
            $qboBase = $qboEnv === 'sandbox'
                ? 'https://app.sandbox.qbo.intuit.com'
                : 'https://app.qbo.intuit.com';
            $qboViewUrl = $qboBase.'/app/invoice?txnId='.$invoice->qbo_invoice_id;
        }

        $stripeDashboardUrl = null;
        if ($invoice->stripe_invoice_id) {
            $stripeMode = StripeConfig::get('mode', 'test');
            $stripeBase = $stripeMode === 'live'
                ? 'https://dashboard.stripe.com/invoices/'
                : 'https://dashboard.stripe.com/test/invoices/';
            $stripeDashboardUrl = $stripeBase.$invoice->stripe_invoice_id;
        }

        return view('invoices.show', [
            'invoice' => $invoice,
            'qboViewUrl' => $qboViewUrl,
            'stripeDashboardUrl' => $stripeDashboardUrl,
        ]);
    }

    public function edit(Invoice $invoice)
    {
        if (! $invoice->is_editable) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'This invoice cannot be edited.');
        }

        $invoice->load(['client', 'contract', 'lines.sku']);

        return view('invoices.edit', [
            'invoice' => $invoice,
            'skus' => Sku::active()->orderBy('name')->get(),
        ]);
    }

    public function update(InvoiceUpdateRequest $request, Invoice $invoice)
    {
        if (! $invoice->is_editable) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'This invoice cannot be edited.');
        }

        if (! $this->invoiceService->updateInvoice($invoice, $request->validated(), $request->user())) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'This invoice is no longer editable.');
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice updated.');
    }

    /**
     * Admin-only "Preview BenjiPays link" (#2065): mint an applied link for
     * this invoice and show the URL and expiry on the page, so an operator
     * can open it and see what amount the vendor presents for a real
     * partially paid invoice. Minting moves no money. Independent of the
     * portal toggle so it can be checked before the toggle is flipped;
     * needs a stored key, a QBO id and a client-payable status. Any failure
     * is the client's own status-only message, never a vendor string.
     */
    public function previewBenjiPaysLink(Invoice $invoice, BenjiPaysPayOnline $payOnline)
    {
        if (! BenjiPaysConfig::isConfigured()) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'BenjiPays is not configured.');
        }
        if (! $invoice->qbo_invoice_id || ! $invoice->status->isClientPayable()) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'A BenjiPays link needs a client-payable invoice with a QuickBooks id.');
        }

        try {
            $link = $payOnline->linkFor($invoice);
        } catch (BenjiPaysException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'BenjiPays link preview failed: '.$e->getMessage());
        }

        return redirect()->route('invoices.show', $invoice)->with('benjipays_preview', [
            'url' => $link->url,
            'expires_at' => $link->expiresAt->toIso8601String(),
        ]);
    }

    public function pushToQbo(Invoice $invoice, QboSyncService $syncService)
    {
        try {
            $refusal = $this->underManualPushLock($invoice, function (Invoice $fresh) use ($syncService): ?string {
                // Either id refuses: a QBO id would turn this click into an
                // UPDATE nobody asked for, and a Stripe id means the invoice is
                // already billed there (cross-backend double billing).
                if ($fresh->qbo_invoice_id || $fresh->stripe_invoice_id) {
                    return $this->alreadyLinkedRefusal($fresh, 'QuickBooks');
                }
                // The status half of the bulk filter (isManuallyPushable()):
                // pushInvoiceToQbo() has no status check of its own, so a
                // stale page must not create a QBO invoice for a Paid row.
                if (! $fresh->hasManuallyPushableStatus()) {
                    return $this->notPushableStatusRefusal($fresh, 'QuickBooks');
                }
                $syncService->pushInvoiceToQbo($fresh);

                return null;
            });
        } catch (QboClientException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'QBO sync failed: '.$e->getMessage());
        }

        if ($refusal === false) {
            return redirect()->route('invoices.show', $invoice)->with('error', $this->manualPushLockUnavailable($invoice));
        }
        if ($refusal !== null) {
            return redirect()->route('invoices.show', $invoice)->with('error', $refusal);
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice pushed to QuickBooks.');
    }

    public function syncFromQbo(Invoice $invoice, QboSyncService $syncService)
    {
        try {
            $syncService->syncInvoiceStatusFromQbo($invoice);
        } catch (QboClientException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'QBO sync failed: '.$e->getMessage());
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice refreshed from QuickBooks.');
    }

    public function pushToStripe(Request $request, Invoice $invoice)
    {
        // Container-resolved (AppServiceProvider builds StripeClient from the
        // same secret_key), as void() and sendFromStripe() already are.
        $service = app(StripeSyncService::class);
        $sendEmail = $request->boolean('send_email');

        try {
            $refusal = $this->underManualPushLock($invoice, function (Invoice $fresh) use ($service, $sendEmail): ?string {
                // Cross-backend: an invoice already in QuickBooks must not be
                // billed again through Stripe. An existing Stripe id is refused
                // by pushInvoiceToStripe()'s own locked, write-free admission
                // check, which is not duplicated here.
                if ($fresh->qbo_invoice_id) {
                    return $this->alreadyLinkedRefusal($fresh, 'Stripe');
                }
                // Status only, the same set the bulk filter uses. A row with
                // a Stripe id is left to pushInvoiceToStripe()'s own admission
                // check, which tests Void first: a Void row gets the "voided"
                // text, and any other row with a Stripe id gets the link text.
                // That check refuses only Void by status, so Paid and Synced
                // rows without a Stripe id are refused here. This covers
                // "& Email" too: it is this route with send_email=1.
                if (! $fresh->stripe_invoice_id && ! $fresh->hasManuallyPushableStatus()) {
                    return $this->notPushableStatusRefusal($fresh, 'Stripe');
                }
                $service->pushInvoiceToStripe($fresh, $sendEmail);

                return null;
            });
        } catch (StripeClientException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Stripe sync failed: '.$e->getMessage());
        }

        if ($refusal === false) {
            return redirect()->route('invoices.show', $invoice)->with('error', $this->manualPushLockUnavailable($invoice));
        }
        if ($refusal !== null) {
            return redirect()->route('invoices.show', $invoice)->with('error', $refusal);
        }

        $msg = $sendEmail
            ? 'Invoice pushed to Stripe and emailed to client.'
            : 'Invoice pushed to Stripe.';

        return redirect()->route('invoices.show', $invoice)
            ->with('success', $msg);
    }

    public function syncFromStripe(Invoice $invoice)
    {
        // A locally-voided invoice short-circuits in the sync service ("PSA wins
        // for void") — no vendor request is made — so don't claim it was
        // refreshed from Stripe (psa-bl36l). Say what actually happened.
        if ($invoice->status === InvoiceStatus::Void) {
            return redirect()->route('invoices.show', $invoice)
                ->with('info', 'This invoice is voided in Sound PSA; Stripe was not re-checked.');
        }

        $client = new \App\Services\Stripe\StripeClient([
            'secret_key' => StripeConfig::get('secret_key'),
        ]);
        $service = new StripeSyncService($client);

        try {
            $service->syncInvoiceStatusFromStripe($invoice);
        } catch (StripeClientException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Stripe sync failed: '.$e->getMessage());
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice refreshed from Stripe.');
    }

    public function sendFromStripe(Invoice $invoice, StripeSyncService $stripeSyncService)
    {
        if (! $invoice->stripe_invoice_id) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Invoice has not been pushed to Stripe.');
        }

        // Send authorization lives at the service's LOCKED boundary
        // (StripeSyncService::sendInvoiceEmail, psa-bl36l R5): a void that
        // committed first is always seen there and refused — an unlocked
        // fresh() check here could be raced past mid-commit and email a
        // cancelled invoice's live page.
        try {
            $stripeSyncService->sendInvoiceEmail($invoice);
        } catch (StripeClientException $e) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', $e->getMessage());
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice email sent to client via Stripe.');
    }

    public function importFromStripe()
    {
        if (! StripeConfig::isConfigured()) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe is not configured.');
        }

        $client = new \App\Services\Stripe\StripeClient([
            'secret_key' => StripeConfig::get('secret_key'),
        ]);
        $service = new StripeSyncService($client);

        try {
            $result = $service->importInvoicesFromStripe();
        } catch (\Throwable $e) {
            return redirect()->route('invoices.index')
                ->with('error', 'Stripe invoice import failed: '.$e->getMessage());
        }

        $skipped = $result->deactivated;
        $msg = "Stripe import: {$result->summary()}";
        if ($skipped > 0) {
            $msg .= ", {$skipped} skipped (no client match)";
        }

        return redirect()->route('invoices.index')
            ->with('success', $msg);
    }

    public function bulkAction(Request $request, QboSyncService $qboSyncService, InvoiceVoidService $voidService)
    {
        $request->validate([
            'action' => ['required', 'string', 'in:push,post,void,mark_paid'],
            'invoice_ids' => ['required', 'array', 'min:1'],
            'invoice_ids.*' => ['required', 'integer', 'exists:invoices,id'],
        ]);

        $action = $request->input('action');
        $invoices = Invoice::with('client')->whereIn('id', $request->input('invoice_ids'))->get();

        $succeeded = 0;
        $failed = 0;
        $skipped = 0;
        // Invoices whose LOCAL void committed but a billing-backend propagation
        // failed — reported as reconciliation warnings, never as a plain failure
        // that hides the local mutation (psa-bl36l MF7).
        $reconcileFailures = [];

        $stripeSyncService = StripeConfig::isConfigured()
            ? app(StripeSyncService::class)
            : null;

        foreach ($invoices as $invoice) {
            try {
                switch ($action) {
                    case 'push':
                        // Re-read under the per-invoice lock: a row that gained
                        // either backend id since the list rendered is skipped,
                        // never pushed a second time. A lock that could not be
                        // taken at all (false) pushed nothing and counts as a
                        // failure, so the summary flash is a warning.
                        $notPushed = $this->underManualPushLock($invoice, function (Invoice $fresh) use ($stripeSyncService, $qboSyncService): ?string {
                            if (! $fresh->isManuallyPushable()) {
                                return 'not pushable';
                            }
                            if ($fresh->client?->stripe_customer_id && $stripeSyncService) {
                                $stripeSyncService->pushInvoiceToStripe($fresh);
                            } elseif ($fresh->client?->qbo_customer_id) {
                                $qboSyncService->pushInvoiceToQbo($fresh);
                            } else {
                                return 'no mapped backend';
                            }

                            return null;
                        });
                        if ($notPushed === false) {
                            $failed++;
                        } elseif ($notPushed === null) {
                            $succeeded++;
                        } else {
                            $skipped++;
                        }
                        break;

                    case 'post':
                        if ($invoice->status !== InvoiceStatus::Draft) {
                            $skipped++;

                            continue 2;
                        }
                        $invoice->update(['status' => InvoiceStatus::Posted]);
                        $succeeded++;
                        break;

                    case 'void':
                        if ($invoice->status === InvoiceStatus::Void) {
                            $skipped++;

                            continue 2;
                        }
                        // The local void is the primary action; if IT throws the
                        // outer catch counts a genuine failure. Once it commits the
                        // invoice IS voided — a backend propagation failure below
                        // must not flip that to "failed" (psa-bl36l MF7).
                        $voidService->void($invoice);
                        $succeeded++;

                        $ref = $invoice->invoice_number ?: '#'.$invoice->id;
                        if ($invoice->qbo_invoice_id) {
                            try {
                                $qboSyncService->voidInvoiceInQbo($invoice);
                            } catch (\Throwable $e) {
                                $docRef = $invoice->qbo_doc_number ?? $invoice->qbo_invoice_id;
                                $reconcileFailures[] = $ref.' — QuickBooks: void invoice #'.$docRef.' manually in QuickBooks.';
                                Log::warning('[Invoice] Bulk void QBO propagation failed', [
                                    'invoice_id' => $invoice->id, 'error' => $e->getMessage(),
                                ]);
                            }
                        }
                        // Uniform Stripe seam (handles unconfigured-but-linked loudly,
                        // MF3/MF4). Carry the per-cause action VERBATIM (R4 MF2): a
                        // paid Stripe invoice needs "reconcile or refund" — a blanket
                        // "void it manually" is impossible for paid and contradicts
                        // the durable sync error on the same invoice.
                        if ($stripeWarning = $this->propagateVoidToStripe($invoice)) {
                            $reconcileFailures[] = $ref.' — Stripe: '.$stripeWarning;
                        }
                        break;

                    case 'mark_paid':
                        if ($this->invoiceService->markPaid($invoice)) {
                            $succeeded++;
                        } else {
                            $skipped++;
                        }
                        break;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('[Invoice] Bulk action failed', [
                    'action' => $action,
                    'invoice_id' => $invoice->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $labels = ['push' => 'pushed', 'post' => 'posted', 'void' => 'voided', 'mark_paid' => 'marked paid'];
        $label = $labels[$action];
        $parts = ["{$succeeded} invoice(s) {$label}"];
        if ($failed > 0) {
            $parts[] = "{$failed} failed";
        }
        if ($skipped > 0) {
            $parts[] = "{$skipped} skipped";
        }

        $summary = implode(', ', $parts).'.';
        if ($reconcileFailures !== []) {
            // The local void succeeded for these, but a billing backend still
            // needs attention — name each invoice WITH its own cause/action
            // (paid → reconcile/refund; open/API failure → the page may still
            // be live) so bulk copy cannot drift from single (MF7 + R4 MF2).
            $summary .= ' Voided locally but the billing backend was not updated: '
                .implode(' ', $reconcileFailures);
        }

        $hasProblem = $failed > 0 || $reconcileFailures !== [];

        return redirect()->route('invoices.index')
            ->with($hasProblem ? 'warning' : 'success', $summary);
    }

    /**
     * Run one manual push (the push-qbo / push-stripe routes and the bulk
     * 'push' action) under a per-invoice lock, handing $push a row re-read
     * inside that lock. The no-double-push guard lives in these entry points,
     * not in QboSyncService::pushInvoiceToQbo(), because that method's
     * existing-id UPDATE path is legitimate for its other callers (the edit
     * re-sync in InvoiceService, the Draft bulk sync, the auto-push job, and
     * the portal and prepay order pushes in
     * PortalOrderService::pushToBillingBackend() and
     * PrepayOrderService::pushToBillingBackend()).
     * The lock closes the double-click window that a re-read alone leaves
     * open: two requests that both read "no id" before either records one.
     *
     * Fails closed: when the lock store itself throws, $push never runs and
     * the caller gets false (see manualPushLockUnavailable()), which is kept
     * apart from real contention (another request holds the lock).
     *
     * @param  \Closure(Invoice): ?string  $push  returns null when it pushed, or why it did not
     * @return string|false|null null when $push pushed; false when the lock could not be taken at all; otherwise why nothing was pushed
     */
    private function underManualPushLock(Invoice $invoice, \Closure $push): string|false|null
    {
        try {
            $lock = Cache::lock('invoice-manual-push:'.$invoice->getKey(), self::MANUAL_PUSH_LOCK_SECONDS);
            if (! $lock->get()) {
                return 'Invoice '.$invoice->invoice_number.' is already being pushed by another request, so it was not pushed again. Reload the page in a minute to see the result.';
            }
        } catch (\Throwable $e) {
            Log::warning('[Invoice] Manual push lock could not be taken', [
                'invoice_id' => $invoice->id, 'error' => class_basename($e),
            ]);

            return false;
        }

        try {
            $invoice->refresh();

            return $push($invoice);
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                Log::warning('[Invoice] Manual push lock not released', [
                    'invoice_id' => $invoice->id, 'error' => class_basename($e),
                ]);
            }
        }
    }

    /** The error flash when the per-invoice push lock could not be taken because the lock store failed. */
    private function manualPushLockUnavailable(Invoice $invoice): string
    {
        return 'The push lock for invoice '.$invoice->invoice_number.' is unavailable, so nothing was pushed. Try again in a moment.';
    }

    /**
     * The error flash for a manual push refused because the invoice already
     * has a backend id. $requested is the backend this route pushes to
     * ('QuickBooks' or 'Stripe'). A push-qbo on a row with only a QBO id
     * points at "Refresh from QBO", the button the show page offers for it.
     * Every other arm (push-qbo with a Stripe id, push-stripe with a QBO id,
     * or a row holding both ids, where the page offers "Refresh from Stripe"
     * instead) names the backend it is linked to and the one requested. A
     * push-stripe with only a Stripe id is refused inside
     * StripeSyncService::pushInvoiceToStripe(), not here.
     */
    private function alreadyLinkedRefusal(Invoice $invoice, string $requested): string
    {
        if ($requested === 'QuickBooks' && $invoice->qbo_invoice_id && ! $invoice->stripe_invoice_id) {
            return 'Invoice '.$invoice->invoice_number.' is already linked to QuickBooks invoice '.$invoice->qbo_invoice_id
                .', so it was not pushed. Use "Refresh from QBO" instead.';
        }

        [$linked, $id] = $invoice->qbo_invoice_id
            ? ['QuickBooks', $invoice->qbo_invoice_id]
            : ['Stripe', $invoice->stripe_invoice_id];

        return 'Invoice '.$invoice->invoice_number.' is already linked to '.$linked.' invoice '.$id
            .', so it was not pushed to '.$requested.'.';
    }

    /**
     * The error flash for a single manual push refused because the invoice's
     * status, read inside the push lock, is not one Invoice::hasManuallyPushableStatus()
     * allows (Synced, Paid or Void). $requested is 'QuickBooks' or 'Stripe'.
     */
    private function notPushableStatusRefusal(Invoice $invoice, string $requested): string
    {
        return 'Invoice '.$invoice->invoice_number.' is '.$invoice->status->label().', so it was not pushed to '.$requested.'.';
    }

    public function markPaid(Invoice $invoice)
    {
        if (! $this->invoiceService->markPaid($invoice)) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'This invoice cannot be marked as paid. Only a posted invoice with no Stripe/QuickBooks link can be paid manually.');
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice marked as paid.');
    }

    /**
     * Propagate a local void to Stripe for a linked invoice — the SINGLE seam
     * shared by void() and bulkAction() so the two paths cannot drift
     * (psa-bl36l MF3/MF4). Returns null when there is nothing to do or the void
     * converged; a human-readable warning otherwise (a durable stripe_sync_error
     * is recorded in every failure case). A linked invoice whose Stripe
     * credentials are unavailable is a LOUD, recorded failure — never a silent
     * skip that leaves the hosted payment page live.
     */
    private function propagateVoidToStripe(Invoice $invoice): ?string
    {
        if (! $invoice->stripe_invoice_id) {
            return null; // not Stripe-linked
        }

        if (! StripeConfig::isConfigured()) {
            $message = 'Stripe is not configured, so invoice '.$invoice->stripe_invoice_id.' could not be voided upstream — the hosted payment page may still be live; void it manually in Stripe.';
            $invoice->update(['stripe_sync_error' => $message]);

            return $message;
        }

        try {
            app(StripeSyncService::class)->voidInvoiceInStripe($invoice);

            return null;
        } catch (StripeClientException $e) {
            // The service already recorded a durable, per-cause stripe_sync_error
            // (paid → reconcile/refund; else → page may still be live). Surface it
            // verbatim rather than a hardcoded "void manually" that lies for paid.
            return $e->getMessage();
        }
    }

    public function void(Invoice $invoice, QboSyncService $syncService, InvoiceVoidService $voidService)
    {
        if ($invoice->status === InvoiceStatus::Void) {
            return redirect()->route('invoices.show', $invoice)
                ->with('error', 'Invoice is already voided.');
        }

        $voidService->void($invoice);

        // Attempt every linked backend INDEPENDENTLY after the local void — a
        // failure in one must not short-circuit propagation to another, and each
        // failure is aggregated so the operator sees the full reconciliation
        // picture (psa-bl36l MF4).
        $warnings = [];

        if ($invoice->qbo_invoice_id) {
            try {
                $syncService->voidInvoiceInQbo($invoice);
            } catch (QboClientException $e) {
                $docRef = $invoice->qbo_doc_number ?? $invoice->qbo_invoice_id;
                $warnings[] = "QBO void failed — void invoice #{$docRef} manually in QuickBooks.";
            }
        }

        if ($stripeWarning = $this->propagateVoidToStripe($invoice)) {
            $warnings[] = 'Stripe: '.$stripeWarning;
        }

        if ($warnings !== []) {
            return redirect()->route('invoices.show', $invoice)
                ->with('warning', 'Invoice voided in Sound PSA. '.implode(' ', $warnings));
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice voided.');
    }
}
