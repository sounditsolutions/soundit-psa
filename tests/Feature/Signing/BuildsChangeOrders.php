<?php

namespace Tests\Feature\Signing;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\RecurringInvoiceProfile;
use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A contract with a signed agreement and final change orders. A change order
 * cannot be sent or signed yet, so finalChangeOrder() makes it final in the
 * database. Synthetic data only.
 *
 * Lines by position: 0 fixed, linked to its profile line; 1 counted, with rate
 * bands, linked; 2 fixed, with no link.
 */
trait BuildsChangeOrders
{
    private Contract $contract;

    private AgreementTemplate $template;

    private RecurringInvoiceProfile $profile;

    private User $admin;

    /** Profile line ids by position. @var array<int, int> */
    private array $rows;

    private function buildContract(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2026-12-15 18:00:00', 'UTC'));
        config(['signing.enabled' => true]);
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->contract = Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
        // An id of its own, so a test fails when the contract's id is used for the profile's.
        $this->profile = RecurringInvoiceProfile::forceCreate([
            'id' => $this->contract->id + 40, 'contract_id' => $this->contract->id, 'name' => 'Example profile', 'is_active' => true,
            'next_run_date' => '2027-01-01', 'last_run_date' => '2026-12-01',
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
        ]);
        $lines = [
            ['description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00', 'unit_price' => '45.00', 'is_taxable' => false],
            ['description' => 'Example endpoints', 'quantity_type' => 'per_workstation', 'fixed_quantity' => '1.00', 'unit_price' => '12.00', 'is_taxable' => false,
                'pricing_tiers' => [['up_to' => 10, 'unit_price' => 12], ['up_to' => null, 'unit_price' => 9]]],
            ['description' => 'Example support', 'quantity_type' => 'fixed', 'fixed_quantity' => '1.00', 'unit_price' => '80.00', 'is_taxable' => true],
        ];
        foreach ($lines as $position => $line) {
            $this->rows[$position] = $this->profile->lines()->create(['sort_order' => $position] + $line)->id;
            $this->contract->lines()->create($line + [
                'version' => 1, 'source' => 'backfill', 'sort_order' => $position,
                'source_profile_line_id' => $position === 2 ? null : $this->rows[$position],
            ]);
        }
        $this->template = AgreementTemplate::create([
            'name' => 'Example template', 'contract_type' => 'breakfix', 'kind' => 'agreement',
            'body' => '<h1>Example template body</h1>{{lines_table}}', 'is_active' => true,
            'requires_countersign' => false, 'signing_steps' => 1, 'apply_billing_on_sign' => true,
        ]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
    }

    private function billing(): BillingApplyOnSign
    {
        return app(BillingApplyOnSign::class);
    }

    private function recipient(): array
    {
        return ['name' => 'Alex Example', 'email' => 'alex@example.test'];
    }

    /** What send() records, without the mail. */
    private function markSent(SignableDocument $document, array $with = []): void
    {
        DB::table('signable_documents')->where('id', $document->id)->update($with + ['status' => 'sent', 'sent_at' => now()]);
        ContractActivity::create([
            'contract_id' => $document->contract_id, 'action' => BillingApplyOnSign::SENT,
            'changes' => ['document_id' => $document->id, 'client_id' => $this->contract->client_id], 'created_at' => now(),
        ]);
    }

    /** The agreement, signed by the client. Signing applies its billing when the template says so. */
    private function agreement(): SignableDocument
    {
        $service = app(SigningService::class);
        $document = $service->generate($this->contract, $this->template, $this->recipient());
        $token = Str::random(48);
        $this->markSent($document, ['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);
        $service->sign($token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Example');

        return $document->fresh();
    }

    /** The same, signed while the template did not apply billing: final, and with no billing record. */
    private function agreementNotApplied(): SignableDocument
    {
        $this->template->update(['apply_billing_on_sign' => false]);
        $document = $this->agreement();
        $this->template->update(['apply_billing_on_sign' => true]);

        return $document;
    }

    /** Put these lines in a document as its frozen lines, with their hash. */
    private function freeze(SignableDocument $document, array $lines): void
    {
        $json = json_encode($lines, JSON_THROW_ON_ERROR);
        DB::table('signable_documents')->where('id', $document->id)->update(['rendered_lines' => $json, 'rendered_lines_sha256' => hash('sha256', $json)]);
    }

    /** Copy the newest contract lines to the next version, changing those named by position. Null removes a line. */
    private function nextLines(array $changes): void
    {
        $version = (int) $this->contract->lines()->max('version');
        foreach ($this->contract->lines()->where('version', $version)->orderBy('sort_order')->get() as $line) {
            $change = array_key_exists($line->sort_order, $changes) ? $changes[$line->sort_order] : [];
            if ($change !== null) {
                $line->replicate()->fill(['version' => $version + 1] + $change)->save();
            }
            unset($changes[$line->sort_order]);
        }
        foreach ($changes as $position => $line) {
            $this->contract->lines()->create($line + [
                'version' => $version + 1, 'source' => 'staff', 'sort_order' => $position, 'quantity_type' => 'fixed',
                'fixed_quantity' => '1.00', 'unit_price' => '5.00', 'is_taxable' => false,
            ]);
        }
    }

    /** A final change order made from the newest final document, its billing not applied yet. */
    private function finalChangeOrder(array $changes): SignableDocument
    {
        $this->nextLines($changes);
        $document = app(SigningService::class)->generateChangeOrder($this->contract, $this->recipient());
        $this->markSent($document, ['status' => 'signed']);

        return $document->fresh();
    }

    private function profileLines(): array
    {
        return DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function profileLine(int $position): array
    {
        return (array) DB::table('recurring_invoice_profile_lines')->where('id', $this->rows[$position])->first();
    }

    /** A hand edit of one profile line. */
    private function editProfile(int $position, array $values): void
    {
        DB::table('recurring_invoice_profile_lines')->where('id', $this->rows[$position])->update($values);
    }
}
