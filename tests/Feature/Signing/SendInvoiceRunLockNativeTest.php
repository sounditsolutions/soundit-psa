<?php

namespace Tests\Feature\Signing;

use App\Models\Email;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfile;
use App\Services\BillingService;
use App\Services\EmailService;
use App\Services\Signing\SigningService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A signing send against an invoice run, on two connections on a real MariaDB. RunsTwoConnections says how. */
class SendInvoiceRunLockNativeTest extends TestCase
{
    use BuildsChangeOrders;
    use RunsTwoConnections;

    private function runInvoice(RecurringInvoiceProfile $profile): string
    {
        $result = app(BillingService::class)->generateInvoice($profile);

        return $result['reason'] ?? $result['status'];
    }

    public function test_a_send_waits_for_a_run_and_both_succeed_native_mariadb(): void
    {
        $draft = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $profile = RecurringInvoiceProfile::where('contract_id', $this->contract->id)->sole();
        $this->mock(EmailService::class)->shouldReceive('sendNew')->once();
        $pid = $this->startChild(function (callable $pause) use ($profile): string {
            $this->pauseAfterContractRead($pause);

            return $this->runInvoice($profile);
        });
        $contractReads = [];
        DB::listen(function ($query) use (&$contractReads): void {
            if (str_contains($query->sql, 'from `contracts`')) {
                $contractReads[] = [$query->sql, $query->bindings];
            }
        });
        [$send, $waited] = $this->timed(function () use ($draft): string {
            app(SigningService::class)->send($draft);

            return 'sent';
        });
        $run = $this->childResult($pid);

        $this->assertSame(['run' => 'created', 'send' => 'sent', 'status' => 'sent'], ['run' => $run, 'send' => $send, 'status' => $draft->fresh()->status]);
        $this->assertGreaterThan(1.0, $waited, 'The send must have waited for the run');
        // The wait alone would also be there with a shared lock, or with a lock on another contract.
        $this->assertSame(['select * from `contracts` where `contracts`.`id` = ? limit 1 for update', [$this->contract->id]], $contractReads[0]);
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_run_waits_for_a_send_and_both_succeed_native_mariadb(): void
    {
        $draft = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $profile = RecurringInvoiceProfile::where('contract_id', $this->contract->id)->sole();
        $pid = $this->startChild(function (callable $pause) use ($draft): string {
            // The child is killed before Mockery could check a count, so it reports its own.
            $mails = 0;
            $this->mock(EmailService::class)->shouldReceive('sendNew')->andReturnUsing(function () use (&$mails): Email {
                $mails++;

                return new Email;
            });
            $this->pauseAfterContractRead($pause);
            app(SigningService::class)->send($draft);

            return 'sent, mails: '.$mails;
        });
        [$run, $waited] = $this->timed(fn (): string => $this->runInvoice($profile));
        $send = $this->childResult($pid);

        $this->assertSame(['run' => 'created', 'send' => 'sent, mails: 1', 'status' => 'sent'], ['run' => $run, 'send' => $send, 'status' => $draft->fresh()->status]);
        $this->assertGreaterThan(1.0, $waited, 'The run must have waited for the send');
        $this->assertSame(1, Invoice::count());
    }
}
