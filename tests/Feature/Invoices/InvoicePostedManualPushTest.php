<?php

namespace Tests\Feature\Invoices;

use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Setting;
use App\Models\User;
use App\Services\Qbo\QboClient;
use App\Services\Stripe\StripeClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Manual push for a Posted invoice that has no backend id, and the
 * server-side no-double-push guard on the manual push paths.
 *
 * Portal and prepay orders create invoices as Posted; when their own push
 * fails the invoice is stranded with no QBO or Stripe id. The show page and
 * the bulk 'push' action used to offer a push only for Draft and Pending
 * Sync, so nothing could push it again. They now also accept Posted with no
 * id. The push-qbo, push-stripe and bulk 'push' paths refuse an invoice that
 * already holds either id, with no upstream call and no write.
 *
 * Both vendor clients are raw Guzzle (not the Http facade), so they are
 * driven through a real Guzzle stack: a MockHandler with explicit stubbed
 * responses plus a history middleware that records every request actually
 * sent. "No upstream call" is asserted from that history (and from an empty
 * MockHandler queue for an unexpected call, which throws). Http::fake with
 * preventStrayRequests() also guards the facade, and phpunit.xml points the
 * Guzzle proxy at a dead port. All data is synthetic.
 *
 * Response shapes: QBO's create-invoice response wraps the entity in
 * "Invoice" with Id/DocNumber/TotalAmt/TxnTaxDetail.TotalTax (the keys
 * QboSyncService::pushInvoiceToQbo reads, Intuit Accounting API invoice
 * entity); Stripe invoice and invoiceitem objects carry id/object/status/
 * hosted_invoice_url (StripeSyncService::pushInvoiceToStripe's reads).
 */
class InvoicePostedManualPushTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $qboHistory = [];

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $stripeHistory = [];

    private MockHandler $qboMock;

    private MockHandler $stripeMock;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        Setting::setValue('qbo_environment', 'sandbox');
        Setting::setValue('qbo_realm_id', '4620816365');
        Setting::setEncrypted('qbo_access_token', 'test-access-token');
        Setting::setValue('qbo_token_expires_at', now()->addHour()->toDateTimeString());

        $this->qboHistory = [];
        $this->qboMock = new MockHandler;
        $qboStack = HandlerStack::create($this->qboMock);
        $qboStack->push(Middleware::history($this->qboHistory));
        $this->app->instance(QboClient::class, new QboClient(new GuzzleClient(['handler' => $qboStack])));

        $this->stripeHistory = [];
        $this->stripeMock = new MockHandler;
        $stripeStack = HandlerStack::create($this->stripeMock);
        $stripeStack->push(Middleware::history($this->stripeHistory));
        $this->app->instance(StripeClient::class, new StripeClient(
            ['secret_key' => 'sk_test_synthetic'],
            new GuzzleClient(['handler' => $stripeStack]),
        ));
    }

    // ── fixtures ──

    private function enableStripe(): void
    {
        Setting::setEncrypted('stripe_secret_key', 'sk_test_synthetic'); // StripeConfig::isConfigured()
    }

    private function makeInvoice(InvoiceStatus $status, array $attrs = [], array $clientAttrs = ['qbo_customer_id' => '58']): Invoice
    {
        // Customer ids are unique per client: suffix any mapped one so two
        // invoices in one test get two distinct synthetic clients.
        $n = ++self::$seq;
        foreach (['qbo_customer_id', 'stripe_customer_id'] as $key) {
            if (($clientAttrs[$key] ?? null) !== null) {
                $clientAttrs[$key] .= '-'.$n;
            }
        }
        $attrs['client_id'] ??= Client::factory()->create($clientAttrs)->id;

        $invoice = Invoice::create(array_merge([
            'invoice_number' => 'INV-PPUSH-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'invoice_date' => now()->subDays(2),
            'due_date' => now()->addDays(28),
            'subtotal' => '500.00',
            'tax' => '0.00',
            'total' => '500.00',
            'total_cost' => '200.00',
            'margin' => '300.00',
            'status' => $status,
        ], $attrs));

        InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'description' => 'Managed services',
            'quantity' => 5,
            'unit_price' => '100.00',
            'unit_cost' => '40.00',
            'amount' => '500.00',
            'cost_amount' => '200.00',
            'is_taxable' => false,
            'sort_order' => 0,
        ]);

        return $invoice->fresh();
    }

    private function qboCreated(string $id, string $docNumber): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'Invoice' => [
                'Id' => $id,
                'SyncToken' => '0',
                'DocNumber' => $docNumber,
                'TotalAmt' => 500.00,
                'TxnTaxDetail' => ['TotalTax' => 0],
            ],
            'time' => '2026-12-01T10:30:00Z',
        ]));
    }

    private function stripeJson(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** Draft create, one invoice item, then finalize — the sends a no-email Stripe push makes. */
    private function queueStripePush(string $id): void
    {
        $this->stripeMock->append(
            $this->stripeJson(['id' => $id, 'object' => 'invoice', 'status' => 'draft']),
            $this->stripeJson(['id' => 'ii_synthetic', 'object' => 'invoiceitem']),
            $this->stripeJson([
                'id' => $id,
                'object' => 'invoice',
                'status' => 'open',
                'hosted_invoice_url' => 'https://invoice.stripe.example/i/'.$id,
            ]),
        );
    }

    private function staff(): User
    {
        return User::factory()->create();
    }

    private function showHtml(Invoice $invoice): string
    {
        return $this->actingAs($this->staff())
            ->get(route('invoices.show', $invoice))
            ->assertOk()
            ->getContent();
    }

    private function assertNoUpstreamCall(): void
    {
        $this->assertSame([], $this->qboHistory, 'no request may reach QBO');
        $this->assertSame([], $this->stripeHistory, 'no request may reach Stripe');
        Http::assertNothingSent();
    }

    /** Every persisted column except the timestamps a read could touch. */
    private function snapshot(Invoice $invoice): array
    {
        return collect(Invoice::withTrashed()->findOrFail($invoice->getKey())->getAttributes())
            ->except(['updated_at'])
            ->all();
    }

    // ── (a) show page: Posted with no backend id offers the push ──

    public function test_show_offers_push_to_qbo_for_a_posted_invoice_with_no_backend_id(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);

        $html = $this->showHtml($invoice);

        $this->assertStringContainsString(route('invoices.push-qbo', $invoice), $html);
        $this->assertStringContainsString('Push to QBO', $html);
        $this->assertStringNotContainsString(route('invoices.push-stripe', $invoice), $html);
        $this->assertNoUpstreamCall();
    }

    public function test_show_offers_push_to_stripe_for_a_posted_invoice_with_no_backend_id_when_stripe_is_configured_and_mapped(): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);

        $html = $this->showHtml($invoice);

        // Same backend choice as Draft: Stripe wins when configured and mapped.
        $this->assertStringContainsString(route('invoices.push-stripe', $invoice), $html);
        $this->assertStringContainsString('Push to Stripe', $html);
        $this->assertStringNotContainsString(route('invoices.push-qbo', $invoice), $html);
        $this->assertNoUpstreamCall();
    }

    public function test_show_offers_push_to_qbo_for_a_posted_stripe_mapped_invoice_when_stripe_is_not_configured(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);

        $html = $this->showHtml($invoice);

        $this->assertStringContainsString(route('invoices.push-qbo', $invoice), $html);
        $this->assertStringNotContainsString(route('invoices.push-stripe', $invoice), $html);
    }

    /** @return array<string, array{InvoiceStatus}> */
    public static function draftAndPendingSync(): array
    {
        return ['draft' => [InvoiceStatus::Draft], 'pending sync' => [InvoiceStatus::PendingSync]];
    }

    #[DataProvider('draftAndPendingSync')]
    public function test_control_show_still_offers_push_for_draft_and_pending_sync(InvoiceStatus $status): void
    {
        $qbo = $this->makeInvoice($status);
        $this->assertStringContainsString(route('invoices.push-qbo', $qbo), $this->showHtml($qbo));

        $this->enableStripe();
        $stripe = $this->makeInvoice($status, [], ['stripe_customer_id' => 'cus_synthetic']);
        $this->assertStringContainsString(route('invoices.push-stripe', $stripe), $this->showHtml($stripe));
    }

    // ── (c)/(d) show page: an invoice with either id gets no push button ──

    /** @return array<string, array{InvoiceStatus, array<string, string>}> */
    public static function linkedInvoices(): array
    {
        return [
            'posted with qbo id' => [InvoiceStatus::Posted, ['qbo_invoice_id' => '9101']],
            'synced with qbo id' => [InvoiceStatus::Synced, ['qbo_invoice_id' => '9102']],
            'paid with qbo id' => [InvoiceStatus::Paid, ['qbo_invoice_id' => '9103']],
            'posted with stripe id' => [InvoiceStatus::Posted, ['stripe_invoice_id' => 'in_posted_linked']],
            'synced with stripe id' => [InvoiceStatus::Synced, ['stripe_invoice_id' => 'in_synced_linked']],
            'paid with stripe id' => [InvoiceStatus::Paid, ['stripe_invoice_id' => 'in_paid_linked']],
        ];
    }

    #[DataProvider('linkedInvoices')]
    public function test_show_offers_no_push_for_an_invoice_with_a_backend_id(InvoiceStatus $status, array $ids): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice($status, $ids, ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);

        $html = $this->showHtml($invoice);

        $this->assertStringNotContainsString(route('invoices.push-qbo', $invoice), $html);
        $this->assertStringNotContainsString(route('invoices.push-stripe', $invoice), $html);
    }

    /** @return array<string, array{InvoiceStatus}> */
    public static function neverPushableWithoutId(): array
    {
        return ['synced' => [InvoiceStatus::Synced], 'paid' => [InvoiceStatus::Paid], 'void' => [InvoiceStatus::Void]];
    }

    #[DataProvider('neverPushableWithoutId')]
    public function test_show_offers_no_push_for_synced_paid_or_void_even_without_an_id(InvoiceStatus $status): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice($status, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);

        $html = $this->showHtml($invoice);

        $this->assertStringNotContainsString(route('invoices.push-qbo', $invoice), $html);
        $this->assertStringNotContainsString(route('invoices.push-stripe', $invoice), $html);
    }

    // ── direct push of a Posted invoice with no backend id ──

    public function test_push_qbo_pushes_a_posted_invoice_with_no_backend_id(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $this->qboMock->append($this->qboCreated('9201', $invoice->invoice_number));

        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('success', 'Invoice pushed to QuickBooks.');

        $this->assertCount(1, $this->qboHistory);
        $this->assertSame('POST', $this->qboHistory[0]['request']->getMethod());
        $fresh = $invoice->fresh();
        $this->assertSame('9201', $fresh->qbo_invoice_id);
        $this->assertSame(InvoiceStatus::Synced, $fresh->status);
        $this->assertSame([], $this->stripeHistory);
    }

    public function test_push_stripe_pushes_a_posted_invoice_with_no_backend_id(): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic']);
        $this->queueStripePush('in_posted_new');

        $this->actingAs($this->staff())
            ->post(route('invoices.push-stripe', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('success', 'Invoice pushed to Stripe.');

        $this->assertCount(3, $this->stripeHistory); // create, item, finalize
        $this->assertSame('/v1/invoices', $this->stripeHistory[0]['request']->getUri()->getPath());
        $this->assertSame('in_posted_new', $invoice->fresh()->stripe_invoice_id);
        $this->assertSame([], $this->qboHistory);
    }

    // ── (c)/(d) server-side guard: a direct POST for a linked invoice is refused ──

    /** @return array<string, array{string, InvoiceStatus, array<string, string>, string}> the last element is the exact error flash, %s = invoice number */
    public static function refusedDirectPushes(): array
    {
        return [
            'push-qbo, posted with qbo id' => ['invoices.push-qbo', InvoiceStatus::Posted, ['qbo_invoice_id' => '9301'], 'Invoice %s is already linked to QuickBooks invoice 9301, so it was not pushed. Use "Refresh from QBO" instead.'],
            'push-qbo, synced with qbo id' => ['invoices.push-qbo', InvoiceStatus::Synced, ['qbo_invoice_id' => '9302'], 'Invoice %s is already linked to QuickBooks invoice 9302, so it was not pushed. Use "Refresh from QBO" instead.'],
            'push-qbo, paid with qbo id' => ['invoices.push-qbo', InvoiceStatus::Paid, ['qbo_invoice_id' => '9303'], 'Invoice %s is already linked to QuickBooks invoice 9303, so it was not pushed. Use "Refresh from QBO" instead.'],
            'push-stripe, posted with stripe id' => ['invoices.push-stripe', InvoiceStatus::Posted, ['stripe_invoice_id' => 'in_linked_1'], 'Stripe sync failed: Invoice %s is already linked to Stripe invoice in_linked_1 — pushing again would create a duplicate. Use "Refresh from Stripe" or "Email to Client" instead.'],
            'push-stripe, synced with stripe id' => ['invoices.push-stripe', InvoiceStatus::Synced, ['stripe_invoice_id' => 'in_linked_2'], 'Stripe sync failed: Invoice %s is already linked to Stripe invoice in_linked_2 — pushing again would create a duplicate. Use "Refresh from Stripe" or "Email to Client" instead.'],
            'push-stripe, paid with stripe id' => ['invoices.push-stripe', InvoiceStatus::Paid, ['stripe_invoice_id' => 'in_linked_3'], 'Stripe sync failed: Invoice %s is already linked to Stripe invoice in_linked_3 — pushing again would create a duplicate. Use "Refresh from Stripe" or "Email to Client" instead.'],
            // Cross-backend: billed in one system must never be billed in the other.
            'cross: push-qbo, posted with stripe id' => ['invoices.push-qbo', InvoiceStatus::Posted, ['stripe_invoice_id' => 'in_linked_4'], 'Invoice %s is already linked to Stripe invoice in_linked_4, so it was not pushed to QuickBooks.'],
            'cross: push-qbo, synced with stripe id' => ['invoices.push-qbo', InvoiceStatus::Synced, ['stripe_invoice_id' => 'in_linked_5'], 'Invoice %s is already linked to Stripe invoice in_linked_5, so it was not pushed to QuickBooks.'],
            'cross: push-stripe, posted with qbo id' => ['invoices.push-stripe', InvoiceStatus::Posted, ['qbo_invoice_id' => '9304'], 'Invoice %s is already linked to QuickBooks invoice 9304, so it was not pushed to Stripe.'],
            'cross: push-stripe, synced with qbo id' => ['invoices.push-stripe', InvoiceStatus::Synced, ['qbo_invoice_id' => '9305'], 'Invoice %s is already linked to QuickBooks invoice 9305, so it was not pushed to Stripe.'],
            'cross: push-stripe, draft with qbo id' => ['invoices.push-stripe', InvoiceStatus::Draft, ['qbo_invoice_id' => '9306'], 'Invoice %s is already linked to QuickBooks invoice 9306, so it was not pushed to Stripe.'],
            // Both ids: the show page offers "Refresh from Stripe" for such a
            // row, not "Refresh from QBO", so push-qbo must not point at the
            // QBO button; both routes name the QuickBooks link first.
            'both ids: push-qbo, posted' => ['invoices.push-qbo', InvoiceStatus::Posted, ['qbo_invoice_id' => '9307', 'stripe_invoice_id' => 'in_both_1'], 'Invoice %s is already linked to QuickBooks invoice 9307, so it was not pushed to QuickBooks.'],
            'both ids: push-stripe, posted' => ['invoices.push-stripe', InvoiceStatus::Posted, ['qbo_invoice_id' => '9308', 'stripe_invoice_id' => 'in_both_2'], 'Invoice %s is already linked to QuickBooks invoice 9308, so it was not pushed to Stripe.'],
        ];
    }

    #[DataProvider('refusedDirectPushes')]
    public function test_direct_push_of_an_invoice_with_a_backend_id_is_refused_with_no_upstream_call_and_no_write(
        string $route, InvoiceStatus $status, array $ids, string $expected,
    ): void {
        $this->enableStripe();
        // Mapped to BOTH backends, so only the guard can stop the push.
        $invoice = $this->makeInvoice($status, $ids, ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $before = $this->snapshot($invoice);

        $response = $this->actingAs($this->staff())->post(route($route, $invoice));

        // The exact flash per arm. push-qbo with a QBO id names Refresh from
        // QBO and makes no claim about what a second push would do (it would
        // UPDATE that QBO invoice). The cross-backend arm names the backend
        // the invoice is linked to and the one that was requested. push-stripe
        // with a Stripe id is StripeSyncService's own admission refusal.
        $response->assertRedirect(route('invoices.show', $invoice))->assertSessionMissing('success');
        $this->assertSame(sprintf($expected, $invoice->invoice_number), session('error'));
        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice), 'a refused push writes nothing to the invoice');
    }

    // ── status: the single routes refuse what the bulk filter refuses ──

    /**
     * Every status isManuallyPushable() refuses, with no backend id, on each
     * single push route; push-stripe "& Email" is the same route with
     * send_email=1. The last element is the exact error flash, %s = invoice number.
     *
     * @return array<string, array{string, bool, InvoiceStatus, string}>
     */
    public static function refusedStatusPushes(): array
    {
        $rows = [];
        foreach ([InvoiceStatus::Paid, InvoiceStatus::Void, InvoiceStatus::Synced] as $status) {
            $rows['push-qbo, '.$status->value] = ['invoices.push-qbo', false, $status, 'Invoice %s is '.$status->label().', so it was not pushed to QuickBooks.'];
            $rows['push-stripe, '.$status->value] = ['invoices.push-stripe', false, $status, 'Invoice %s is '.$status->label().', so it was not pushed to Stripe.'];
            $rows['push-stripe & email, '.$status->value] = ['invoices.push-stripe', true, $status, 'Invoice %s is '.$status->label().', so it was not pushed to Stripe.'];
        }

        return $rows;
    }

    #[DataProvider('refusedStatusPushes')]
    public function test_direct_push_of_a_synced_paid_or_void_invoice_with_no_backend_id_is_refused_by_status(
        string $route, bool $sendEmail, InvoiceStatus $status, string $expected,
    ): void {
        $this->enableStripe();
        // Mapped to both backends, with upstream replies queued, so a push
        // that skipped the status check would really go out and be recorded.
        $invoice = $this->makeInvoice($status, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $before = $this->snapshot($invoice);
        $this->qboMock->append($this->qboCreated('9601', $invoice->invoice_number));
        $this->queueStripePush('in_status_refused');
        $this->stripeMock->append($this->stripeJson(['id' => 'in_status_refused', 'object' => 'invoice', 'status' => 'open']));

        $response = $this->actingAs($this->staff())
            ->post(route($route, $invoice), $sendEmail ? ['send_email' => '1'] : []);

        $response->assertRedirect(route('invoices.show', $invoice))->assertSessionMissing('success');
        $this->assertSame(sprintf($expected, $invoice->invoice_number), session('error'));
        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice), 'a refused push writes nothing to the invoice');
        // Refused inside the lock body, so the lock was released.
        $this->assertTrue(Cache::lock('invoice-manual-push:'.$invoice->id, 1)->get(), 'the push lock was released');
    }

    public function test_a_push_already_in_flight_for_the_invoice_refuses_the_second_request(): void
    {
        // A double click: the first request holds the per-invoice push lock.
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $before = $this->snapshot($invoice);
        $held = Cache::lock('invoice-manual-push:'.$invoice->id, 300);
        $this->assertTrue($held->get());

        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'already being pushed by another request'));

        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice));
        $held->release();
    }

    // ── (e) unmapped client: the push fails clearly and leaves the invoice Posted with no id ──

    public function test_push_qbo_for_an_unmapped_client_fails_clearly_and_leaves_the_invoice_posted_with_no_id(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['qbo_customer_id' => null, 'stripe_customer_id' => null]);

        // The button may still show for an unmapped client (no per-backend button
        // here because neither backend is mapped); the POST is what must fail.
        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', fn (string $e) => str_starts_with($e, 'QBO sync failed: ')
                && str_contains($e, 'has no QBO customer linked'));

        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Posted, $fresh->status);
        $this->assertNull($fresh->qbo_invoice_id);
        $this->assertNull($fresh->stripe_invoice_id);
        $this->assertNoUpstreamCall();
    }

    public function test_push_stripe_for_a_client_unmapped_in_stripe_fails_clearly_and_leaves_the_invoice_posted_with_no_id(): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['qbo_customer_id' => null, 'stripe_customer_id' => null]);

        $this->actingAs($this->staff())
            ->post(route('invoices.push-stripe', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'has no Stripe customer linked'));

        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Posted, $fresh->status);
        $this->assertNull($fresh->qbo_invoice_id);
        $this->assertNull($fresh->stripe_invoice_id);
        $this->assertNoUpstreamCall();
    }

    // ── (b) bulk push ──

    private function bulkPush(array $ids): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->staff())
            ->post(route('invoices.bulk-action'), ['action' => 'push', 'invoice_ids' => $ids])
            ->assertRedirect(route('invoices.index'));
    }

    public function test_bulk_push_pushes_a_posted_invoice_with_no_backend_id_to_qbo(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $this->qboMock->append($this->qboCreated('9401', $invoice->invoice_number));

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '1 invoice(s) pushed.');

        $this->assertCount(1, $this->qboHistory);
        $this->assertSame('POST', $this->qboHistory[0]['request']->getMethod());
        $this->assertSame('9401', $invoice->fresh()->qbo_invoice_id);
        $this->assertSame(InvoiceStatus::Synced, $invoice->fresh()->status);
        $this->assertSame([], $this->stripeHistory);
    }

    public function test_bulk_push_pushes_a_posted_invoice_with_no_backend_id_to_stripe(): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $this->queueStripePush('in_bulk_posted');

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '1 invoice(s) pushed.');

        $this->assertCount(3, $this->stripeHistory);
        $this->assertSame('in_bulk_posted', $invoice->fresh()->stripe_invoice_id);
        $this->assertSame([], $this->qboHistory);
    }

    #[DataProvider('draftAndPendingSync')]
    public function test_control_bulk_push_still_pushes_draft_and_pending_sync(InvoiceStatus $status): void
    {
        $invoice = $this->makeInvoice($status);
        $this->qboMock->append($this->qboCreated('9402', $invoice->invoice_number));

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '1 invoice(s) pushed.');

        $this->assertCount(1, $this->qboHistory);
        $this->assertSame('9402', $invoice->fresh()->qbo_invoice_id);
    }

    /** @return array<string, array{InvoiceStatus, array<string, string>}> */
    public static function bulkSkipped(): array
    {
        return self::linkedInvoices() + [
            // Cross-backend and pre-existing id on a Draft: skipped, never pushed to the other system.
            'draft with qbo id' => [InvoiceStatus::Draft, ['qbo_invoice_id' => '9501']],
            'draft with stripe id' => [InvoiceStatus::Draft, ['stripe_invoice_id' => 'in_draft_linked']],
            'pending sync with stripe id' => [InvoiceStatus::PendingSync, ['stripe_invoice_id' => 'in_pending_linked']],
            'synced, no id' => [InvoiceStatus::Synced, []],
            'void, no id' => [InvoiceStatus::Void, []],
        ];
    }

    #[DataProvider('bulkSkipped')]
    public function test_bulk_push_skips_an_invoice_with_a_backend_id_with_no_upstream_call_and_no_write(InvoiceStatus $status, array $ids): void
    {
        $this->enableStripe();
        // Mapped to BOTH backends, so only the status/id filter can stop the push.
        $invoice = $this->makeInvoice($status, $ids, ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $before = $this->snapshot($invoice);

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '0 invoice(s) pushed, 1 skipped.');

        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice));
    }

    public function test_bulk_push_in_one_request_pushes_the_stranded_invoice_and_skips_the_linked_one(): void
    {
        $stranded = $this->makeInvoice(InvoiceStatus::Posted);
        $linked = $this->makeInvoice(InvoiceStatus::Posted, ['qbo_invoice_id' => '9601']);
        $linkedBefore = $this->snapshot($linked);
        $this->qboMock->append($this->qboCreated('9602', $stranded->invoice_number));

        $this->bulkPush([$stranded->id, $linked->id])->assertSessionHas('success', '1 invoice(s) pushed, 1 skipped.');

        $this->assertCount(1, $this->qboHistory);
        $this->assertSame('9602', $stranded->fresh()->qbo_invoice_id);
        $this->assertSame($linkedBefore, $this->snapshot($linked));
    }

    public function test_bulk_push_for_an_unmapped_posted_invoice_is_skipped_and_stays_posted_with_no_id(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['qbo_customer_id' => null, 'stripe_customer_id' => null]);

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '0 invoice(s) pushed, 1 skipped.');

        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Posted, $fresh->status);
        $this->assertNull($fresh->qbo_invoice_id);
        $this->assertNoUpstreamCall();
    }

    // ── the per-invoice push lock: re-read inside it, fail closed, always release ──

    /**
     * Make the default cache store a real ArrayStore whose locks run $onAcquire
     * just before they acquire. The controller's Cache::lock()->get() goes
     * through it, so the hook runs after route binding and before the lock
     * body, inside the real request.
     *
     * @param  \Closure(string): void  $onAcquire  receives the lock name
     */
    private function useHookedLockStore(\Closure $onAcquire): void
    {
        $store = new class($onAcquire) extends ArrayStore
        {
            public function __construct(private \Closure $onAcquire)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                return new class($this, $name, $seconds, $owner, $this->onAcquire) extends ArrayLock
                {
                    public function __construct($store, $name, $seconds, $owner, private \Closure $hook)
                    {
                        parent::__construct($store, $name, $seconds, $owner);
                    }

                    public function acquire()
                    {
                        ($this->hook)($this->name);

                        return parent::acquire();
                    }
                };
            }
        };

        Cache::extend('manual-push-hooked', fn () => Cache::repository($store));
        config(['cache.stores.manual-push-hooked' => ['driver' => 'manual-push-hooked']]);
        Cache::setDefaultDriver('manual-push-hooked');
    }

    /** As if another request recorded a QBO id between this request's binding and its lock body. */
    private function qboIdAppearsAtLockTime(Invoice $invoice, string $qboId): void
    {
        $this->useHookedLockStore(function (string $name) use ($invoice, $qboId): void {
            if ($name === 'invoice-manual-push:'.$invoice->id) {
                // Query builder: no model events, no in-memory model touched.
                Invoice::whereKey($invoice->id)->update(['qbo_invoice_id' => $qboId]);
            }
        });
    }

    /** The lock store fails: taking the per-invoice push lock throws. */
    private function lockStoreThrows(): void
    {
        $this->useHookedLockStore(function (string $name): void {
            if (str_starts_with($name, 'invoice-manual-push:')) {
                throw new \RuntimeException('synthetic lock store failure');
            }
        });
    }

    public function test_push_qbo_refuses_when_the_invoice_gains_a_qbo_id_after_the_controller_bound_it(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        // Queued so that a push which ignored the new id would really go out
        // (and be recorded) instead of dying on an empty mock queue.
        $this->qboMock->append($this->qboCreated('9701', $invoice->invoice_number));
        $this->qboIdAppearsAtLockTime($invoice, '9700');

        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', 'Invoice '.$invoice->invoice_number.' is already linked to QuickBooks invoice 9700, so it was not pushed. Use "Refresh from QBO" instead.');

        $this->assertNoUpstreamCall();
        $this->assertSame(1, $this->qboMock->count(), 'the queued QBO create was never consumed');
        $fresh = $invoice->fresh();
        $this->assertSame('9700', $fresh->qbo_invoice_id);
        $this->assertSame(InvoiceStatus::Posted, $fresh->status);
    }

    public function test_bulk_push_skips_an_invoice_that_gains_a_qbo_id_after_the_list_was_loaded(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $this->qboMock->append($this->qboCreated('9711', $invoice->invoice_number));
        $this->qboIdAppearsAtLockTime($invoice, '9710');

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '0 invoice(s) pushed, 1 skipped.');

        $this->assertNoUpstreamCall();
        $this->assertSame(1, $this->qboMock->count());
        $this->assertSame('9710', $invoice->fresh()->qbo_invoice_id);
    }

    public function test_push_stripe_refuses_when_the_invoice_gains_a_qbo_id_after_the_controller_bound_it(): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $this->queueStripePush('in_stale_bound');
        $this->qboIdAppearsAtLockTime($invoice, '9720');

        $this->actingAs($this->staff())
            ->post(route('invoices.push-stripe', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', 'Invoice '.$invoice->invoice_number.' is already linked to QuickBooks invoice 9720, so it was not pushed to Stripe.');

        $this->assertNoUpstreamCall();
        $fresh = $invoice->fresh();
        $this->assertSame('9720', $fresh->qbo_invoice_id);
        $this->assertNull($fresh->stripe_invoice_id);
    }

    /** As if a colleague marked the invoice Paid between this request's binding and its lock body. */
    private function markedPaidAtLockTime(Invoice $invoice): void
    {
        $this->useHookedLockStore(function (string $name) use ($invoice): void {
            if ($name === 'invoice-manual-push:'.$invoice->id) {
                Invoice::whereKey($invoice->id)->update(['status' => InvoiceStatus::Paid->value]);
            }
        });
    }

    /** @return array<string, array{string, bool, string}> route, send_email, the backend named in the flash */
    public static function stalePagePushes(): array
    {
        return [
            'push-qbo' => ['invoices.push-qbo', false, 'QuickBooks'],
            'push-stripe' => ['invoices.push-stripe', false, 'Stripe'],
            'push-stripe & email' => ['invoices.push-stripe', true, 'Stripe'],
        ];
    }

    #[DataProvider('stalePagePushes')]
    public function test_a_push_from_a_stale_page_is_refused_when_the_invoice_was_marked_paid_after_binding(
        string $route, bool $sendEmail, string $backend,
    ): void {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $this->qboMock->append($this->qboCreated('9731', $invoice->invoice_number));
        $this->queueStripePush('in_stale_paid');
        $this->stripeMock->append($this->stripeJson(['id' => 'in_stale_paid', 'object' => 'invoice', 'status' => 'open']));
        $this->markedPaidAtLockTime($invoice);

        $this->actingAs($this->staff())
            ->post(route($route, $invoice), $sendEmail ? ['send_email' => '1'] : [])
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', 'Invoice '.$invoice->invoice_number.' is Paid, so it was not pushed to '.$backend.'.');

        $this->assertNoUpstreamCall();
        $fresh = $invoice->fresh();
        $this->assertSame(InvoiceStatus::Paid, $fresh->status);
        $this->assertNull($fresh->qbo_invoice_id);
        $this->assertNull($fresh->stripe_invoice_id);
    }

    /** @return array<string, array{string}> */
    public static function singlePushRoutes(): array
    {
        return ['push-qbo' => ['invoices.push-qbo'], 'push-stripe' => ['invoices.push-stripe']];
    }

    #[DataProvider('singlePushRoutes')]
    public function test_a_lock_store_failure_pushes_nothing_and_says_the_lock_is_unavailable(string $route): void
    {
        $this->enableStripe();
        $invoice = $this->makeInvoice(InvoiceStatus::Posted, [], ['stripe_customer_id' => 'cus_synthetic', 'qbo_customer_id' => '58']);
        $before = $this->snapshot($invoice);
        // Queued so that a push made without the lock would really go out.
        $this->qboMock->append($this->qboCreated('9801', $invoice->invoice_number));
        $this->queueStripePush('in_failopen');
        $this->lockStoreThrows();

        $this->actingAs($this->staff())
            ->post(route($route, $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', 'The push lock for invoice '.$invoice->invoice_number.' is unavailable, so nothing was pushed. Try again in a moment.');

        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice));
    }

    public function test_bulk_push_counts_a_lock_store_failure_as_failed_under_a_warning_flash(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $before = $this->snapshot($invoice);
        $this->qboMock->append($this->qboCreated('9811', $invoice->invoice_number));
        $this->lockStoreThrows();

        $this->bulkPush([$invoice->id])
            ->assertSessionMissing('success')
            ->assertSessionHas('warning', '0 invoice(s) pushed, 1 failed.');

        $this->assertNoUpstreamCall();
        $this->assertSame($before, $this->snapshot($invoice));
    }

    public function test_control_bulk_push_still_counts_real_contention_as_skipped(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $held = Cache::lock('invoice-manual-push:'.$invoice->id, 300);
        $this->assertTrue($held->get());

        $this->bulkPush([$invoice->id])->assertSessionHas('success', '0 invoice(s) pushed, 1 skipped.');

        $this->assertNoUpstreamCall();
        $held->release();
    }

    public function test_a_push_that_throws_releases_the_lock_so_the_next_push_proceeds(): void
    {
        $invoice = $this->makeInvoice(InvoiceStatus::Posted);
        $this->qboMock->append(
            new Response(500, ['Content-Type' => 'application/json'], '{}'),
            $this->qboCreated('9901', $invoice->invoice_number),
        );

        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('error', fn (string $e) => str_starts_with($e, 'QBO sync failed: '));
        $this->assertCount(1, $this->qboHistory);
        $this->assertNull($invoice->fresh()->qbo_invoice_id);

        // The retry, at once: it must find the lock free and reach QBO.
        $this->actingAs($this->staff())
            ->post(route('invoices.push-qbo', $invoice))
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('success', 'Invoice pushed to QuickBooks.');
        $this->assertCount(2, $this->qboHistory);
        $this->assertSame('9901', $invoice->fresh()->qbo_invoice_id);
    }

    // ── the predicate the page and the bulk filter share ──

    public function test_is_manually_pushable_truth_table(): void
    {
        $cases = [
            [InvoiceStatus::Draft, [], true],
            [InvoiceStatus::PendingSync, [], true],
            [InvoiceStatus::Posted, [], true],
            [InvoiceStatus::Posted, ['qbo_invoice_id' => '1'], false],
            [InvoiceStatus::Posted, ['stripe_invoice_id' => 'in_1'], false],
            [InvoiceStatus::Draft, ['qbo_invoice_id' => '1'], false],
            [InvoiceStatus::Synced, [], false],
            [InvoiceStatus::Paid, [], false],
            [InvoiceStatus::Void, [], false],
        ];
        foreach ($cases as [$status, $ids, $expected]) {
            $invoice = new Invoice(array_merge(['status' => $status], $ids));
            $this->assertSame($expected, $invoice->isManuallyPushable(), $status->value.' '.json_encode($ids));
        }
    }
}
