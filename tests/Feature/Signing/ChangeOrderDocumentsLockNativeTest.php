<?php

namespace Tests\Feature\Signing;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\RecurringInvoiceProfile;
use App\Models\SignableDocument;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The two locks a change order takes, on a real MariaDB (the "MariaDB 10.11 lock
 * order" CI job). SQLite compiles lockForUpdate() to nothing, so only these
 * tests see them.
 *
 * The lock on the contract's documents, in ChangeOrderChain::locked():
 * sign(), countersign() and void() lock the document and not the contract, so
 * the contract lock does not make a generate wait for them. This lock does: the
 * chain is read after they commit. send() locks the document too, and then the
 * contract's row through the foreign key of the record it writes. A generate that
 * already holds the contract and waits here for that document can then deadlock
 * with it. No test here covers send().
 *
 * The lock on the contract, in SigningService::generateChangeOrder(): applying
 * billing locks the contract and then the document. A generate must start at the
 * contract too, or each could hold what the other needs.
 *
 * Fixtures must be committed for the other connection to see them, so this
 * class truncates instead of wrapping a transaction, and only on mariadb.
 */
class ChangeOrderDocumentsLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const RECIPIENT = ['name' => 'Alex Example', 'email' => 'alex@example.test'];

    protected function truncateDatabaseTables(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            return;
        }
        $this->truncateNativeTables();
        // Leave nothing committed behind for the tests that run after this one.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    /**
     * The client is signing a second agreement while someone generates a change
     * order on the first. The generate must wait for the signature, then see two
     * signed agreements and refuse. Without the lock it reads the second one as
     * still unsigned and makes a draft.
     */
    public function test_a_generate_waits_for_a_signature_and_then_sees_it_native_mariadb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Two connections with FOR UPDATE; runs only on a mariadb connection.');
        }
        $this->prepare();
        $service = app(SigningService::class);
        $contract = $this->contract();
        $line = ['source' => 'backfill', 'description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00', 'is_taxable' => false, 'sort_order' => 0];
        $contract->lines()->create($line + ['version' => 1, 'unit_price' => '45.00']);
        $template = $this->template();
        $first = $service->generate($contract, $template, self::RECIPIENT);
        $service->sign($this->token($first), 'Alex Example', $first->pdf_sha256, '127.0.0.1', 'Example');
        $second = $service->generate($contract, $template, self::RECIPIENT);
        $token = $this->token($second);
        $contract->lines()->create($line + ['version' => 2, 'unit_price' => '48.00']);

        // Neither process may use a connection the other also holds.
        DB::disconnect();
        [$socket, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($socket);
            // Signed but not committed: say so, and commit two seconds later.
            DB::listen(function ($query) use ($childEnd): void {
                if (str_starts_with($query->sql, 'update `signable_documents`')) {
                    fwrite($childEnd, "signing\n");
                    usleep(2_000_000);
                }
            });
            try {
                $service->sign($token, 'Alex Example', $second->pdf_sha256, '127.0.0.1', 'Example');
                $result = 'signed';
            } catch (\Throwable $error) {
                $result = 'threw: '.$error->getMessage();
            }
            fwrite($childEnd, str_replace("\n", ' ', $result)."\n");
            // SIGKILL, so no shutdown code touches what the child shares with the parent.
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($socket, 20);
        $this->assertSame("signing\n", fgets($socket), 'The signature must be under way before the generate starts');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $started = microtime(true);
        try {
            $generate = 'draft v'.$service->generateChangeOrder($contract, self::RECIPIENT)->version;
        } catch (\Throwable $error) {
            $generate = 'threw: '.$error->getMessage();
        }
        $waited = microtime(true) - $started;
        $sign = trim((string) fgets($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);

        $this->assertSame(['sign' => 'signed', 'generate' => 'threw: chain_second_final_agreement'], ['sign' => $sign, 'generate' => $generate]);
        $this->assertGreaterThan(1.0, $waited, 'The generate must have waited for the signature');
        $this->assertSame(0, SignableDocument::where('kind', 'change_order')->count());
    }

    /**
     * An agreement's billing is being applied while someone generates a change
     * order on it. The generate must wait at the contract, holding nothing the
     * apply needs, and then make its draft. Without the contract lock it takes
     * the agreement first, the two wait for each other and the database ends one
     * of them as a deadlock.
     */
    public function test_a_generate_waits_for_a_billing_apply_and_then_makes_its_draft_native_mariadb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Two connections with FOR UPDATE; runs only on a mariadb connection.');
        }
        $this->prepare();
        $service = app(SigningService::class);
        $contract = $this->contract();
        $line = ['description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00', 'is_taxable' => false, 'sort_order' => 0];
        $profile = RecurringInvoiceProfile::create([
            'contract_id' => $contract->id, 'name' => 'Example profile', 'is_active' => true, 'next_run_date' => now()->addMonth()->toDateString(),
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
        ]);
        $row = $profile->lines()->create($line + ['unit_price' => '40.00']);
        $contract->lines()->create($line + ['version' => 1, 'source' => 'backfill', 'unit_price' => '45.00', 'source_profile_line_id' => $row->id]);
        $template = $this->template();
        $agreement = $service->generate($contract, $template, self::RECIPIENT);
        $service->sign($this->token($agreement), 'Alex Example', $agreement->pdf_sha256, '127.0.0.1', 'Example');
        $agreement->refresh();
        // What send() records, without the mail; and the switch, which was off so that signing did not apply already.
        ContractActivity::create(['contract_id' => $contract->id, 'action' => BillingApplyOnSign::SENT, 'changes' => ['document_id' => $agreement->id, 'client_id' => $contract->client_id], 'created_at' => now()]);
        $template->update(['apply_billing_on_sign' => true]);
        $contract->lines()->create($line + ['version' => 2, 'source' => 'backfill', 'unit_price' => '48.00', 'source_profile_line_id' => $row->id]);

        // Neither process may use a connection the other also holds.
        DB::disconnect();
        [$socket, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($socket);
            // The contract is locked and the document is not yet: say so, and go on two seconds later.
            $paused = false;
            DB::listen(function ($query) use ($childEnd, &$paused): void {
                if (! $paused && str_starts_with($query->sql, 'select * from `contracts`')) {
                    $paused = true;
                    fwrite($childEnd, "holding\n");
                    usleep(2_000_000);
                }
            });
            // afterFinal() does not throw; a deadlock comes back as refused:apply_error.
            fwrite($childEnd, app(BillingApplyOnSign::class)->afterFinal($agreement, null)."\n");
            // SIGKILL, so no shutdown code touches what the child shares with the parent.
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($socket, 20);
        $this->assertSame("holding\n", fgets($socket), 'The apply must hold the contract before the generate starts');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $started = microtime(true);
        try {
            $generate = 'draft v'.$service->generateChangeOrder($contract, self::RECIPIENT)->version;
        } catch (\Throwable $error) {
            $generate = 'threw: '.$error->getMessage();
        }
        $waited = microtime(true) - $started;
        $apply = trim((string) fgets($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);

        $this->assertSame(['apply' => 'applied', 'generate' => 'draft v1'], ['apply' => $apply, 'generate' => $generate]);
        $this->assertGreaterThan(1.0, $waited, 'The generate must have waited for the apply');
        $this->assertSame($agreement->id, SignableDocument::where('kind', 'change_order')->sole()->parent_document_id);
        $this->assertSame('45.00', $row->fresh()->unit_price);
    }

    private function prepare(): void
    {
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        Http::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['signing.enabled' => true]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
    }

    private function contract(): Contract
    {
        return Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
    }

    private function template(): AgreementTemplate
    {
        return AgreementTemplate::create([
            'name' => 'Example template', 'contract_type' => 'breakfix', 'kind' => 'agreement', 'body' => '{{lines_table}}',
            'is_active' => true, 'requires_countersign' => false, 'signing_steps' => 1, 'apply_billing_on_sign' => false,
        ]);
    }

    private function token(SignableDocument $document): string
    {
        $token = Str::random(48);
        $document->update(['status' => 'sent', 'sent_at' => now(), 'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);

        return $token;
    }
}
