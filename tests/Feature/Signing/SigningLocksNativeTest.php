<?php

namespace Tests\Feature\Signing;

use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Services\EmailService;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\SigningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Agreements on two connections at once on a real MariaDB (#8787). RunsTwoConnections says how. */
class SigningLocksNativeTest extends TestCase
{
    use BuildsChangeOrders;
    use RunsTwoConnections;

    private function records(string $action): int
    {
        return ContractActivity::where('action', $action)->count();
    }

    /** An agreement on the contract that is out for signature, and its link token. @return array{0: SignableDocument, 1: string} */
    private function sentAgreement(): array
    {
        $document = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $token = Str::random(48);
        $this->markSent($document, ['token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);

        return [$document, $token];
    }

    public function test_two_applies_at_once_apply_once_native_mariadb(): void
    {
        $agreement = $this->agreementNotApplied();
        $apply = fn (): string => $this->billing()->afterFinal($agreement, null);
        $pid = $this->startChild(function (callable $pause) use ($apply): string {
            $this->pauseAfterContractRead($pause);

            return $apply();
        });
        [$second, $waited] = $this->timed($apply);
        $first = $this->childResult($pid);

        $this->assertSame(['first' => 'applied', 'second' => 'replayed'], ['first' => $first, 'second' => $second]);
        $this->assertGreaterThan(1.0, $waited, 'The second apply must have waited for the first');
        $this->assertSame(1, $this->records(BillingApplyOnSign::APPLIED));
    }

    public function test_an_apply_waits_for_a_second_signature_and_then_refuses_native_mariadb(): void
    {
        $agreement = $this->agreementNotApplied();
        [$other, $token] = $this->sentAgreement();
        $this->editProfile(0, ['unit_price' => '40.00']); // Not the signed price, so an apply would show.
        $before = $this->profileLines();
        $pid = $this->startChild(function (callable $pause) use ($other, $token): string {
            $paused = false;
            DB::listen(function ($query) use (&$paused, $pause): void {
                if (! $paused && str_starts_with($query->sql, 'update `signable_documents`')) {
                    $paused = true;
                    $pause();
                }
            });
            app(SigningService::class)->sign($token, 'Alex Example', $other->pdf_sha256, '127.0.0.1', 'Example');

            return 'signed';
        });
        [$apply, $waited] = $this->timed(fn () => $this->billing()->afterFinal($agreement, null));
        $sign = $this->childResult($pid);

        $this->assertSame(['sign' => 'signed', 'apply' => 'refused:multiple_final_documents'], ['sign' => $sign, 'apply' => $apply]);
        $this->assertGreaterThan(1.0, $waited, 'The apply must have waited for the signature');
        $this->assertSame($before, $this->profileLines());
    }

    public function test_an_apply_waits_for_a_profile_save_and_then_refuses_native_mariadb(): void
    {
        $agreement = $this->agreementNotApplied();
        $this->editProfile(0, ['unit_price' => '40.00']); // Not the signed price, so an apply would show.
        $before = $this->profileLines();
        $pid = $this->startChild(function (callable $pause): string {
            DB::transaction(function () use ($pause): void {
                DB::table('recurring_invoice_profiles')->where('id', $this->profile->id)->update(['is_active' => false]);
                $pause();
            });

            return 'committed';
        });
        [$apply, $waited] = $this->timed(fn () => $this->billing()->afterFinal($agreement, null));
        $save = $this->childResult($pid);

        $this->assertSame(['save' => 'committed', 'apply' => 'refused:profile_inactive'], ['save' => $save, 'apply' => $apply]);
        $this->assertGreaterThan(1.0, $waited, 'The apply must have waited for the save');
        $this->assertSame($before, $this->profileLines());
    }

    public function test_a_restore_waits_for_a_rate_edit_and_then_refuses_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $pid = $this->startChild(function (callable $pause): string {
            DB::transaction(function () use ($pause): void {
                $this->editProfile(0, ['unit_price' => '46.00']);
                $pause();
            });

            return 'committed';
        });
        [$restore, $waited] = $this->timed(fn () => $this->billing()->restore($agreement, $this->admin));
        $edit = $this->childResult($pid);

        $this->assertSame(['edit' => 'committed', 'restore' => 'refused:restore_line_changed'], ['edit' => $edit, 'restore' => $restore]);
        $this->assertGreaterThan(1.0, $waited, 'The restore must have waited for the edit');
        $this->assertSame('46.00', $this->profileLine(0)['unit_price'], 'The edit stands');
    }

    public function test_two_restores_at_once_restore_once_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $restore = fn (): string => $this->billing()->restore($agreement, $this->admin);
        $pid = $this->startChild(function (callable $pause) use ($restore): string {
            $this->pauseAfterContractRead($pause);

            return $restore();
        });
        [$second, $waited] = $this->timed($restore);
        $first = $this->childResult($pid);

        $this->assertSame(['first' => 'restored', 'second' => 'refused:restore_already_done'], ['first' => $first, 'second' => $second]);
        $this->assertGreaterThan(1.0, $waited, 'The second restore must have waited for the first');
        $this->assertSame(1, $this->records(BillingApplyOnSign::RESTORED));
    }

    public function test_a_restore_waits_for_a_profile_move_and_then_refuses_native_mariadb(): void
    {
        $this->editProfile(0, ['unit_price' => '40.00']); // The apply writes 45.00, so a restore would show.
        $agreement = $this->agreement();
        $elsewhere = Contract::withoutEvents(fn () => Contract::create([
            'client_id' => $this->contract->client_id, 'name' => 'Another example contract',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
        $before = $this->profileLines();
        $this->assertSame('45.00', $this->profileLine(0)['unit_price'], 'The apply must have written the signed price');
        $pid = $this->startChild(function (callable $pause) use ($elsewhere): string {
            DB::transaction(function () use ($pause, $elsewhere): void {
                DB::table('recurring_invoice_profiles')->where('id', $this->profile->id)->update(['contract_id' => $elsewhere->id]);
                $pause();
            });

            return 'committed';
        });
        [$restore, $waited] = $this->timed(fn () => $this->billing()->restore($agreement, $this->admin));
        $move = $this->childResult($pid);

        $this->assertSame(['move' => 'committed', 'restore' => 'refused:restore_profile_moved'], ['move' => $move, 'restore' => $restore]);
        $this->assertGreaterThan(1.0, $waited, 'The restore must have waited for the move');
        $this->assertSame($before, $this->profileLines());
    }

    /**
     * Staff send a second agreement while the first one's billing is being applied.
     * The send must wait at the contract, holding nothing the apply needs. If it
     * took its document first, each would wait for the other and the database
     * would end one of them as a deadlock.
     */
    public function test_a_send_waits_for_an_apply_and_both_succeed_native_mariadb(): void
    {
        $agreement = $this->agreementNotApplied();
        $draft = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $this->mock(EmailService::class)->shouldReceive('sendNew')->once();
        $pid = $this->startChild(function (callable $pause) use ($agreement): string {
            $this->pauseAfterContractRead($pause);

            return $this->billing()->afterFinal($agreement, null);
        });
        [$send, $waited] = $this->timed(function () use ($draft): string {
            app(SigningService::class)->send($draft);

            return 'sent';
        });
        $apply = $this->childResult($pid);

        $this->assertSame(['apply' => 'applied', 'send' => 'sent', 'status' => 'sent'], ['apply' => $apply, 'send' => $send, 'status' => $draft->fresh()->status]);
        $this->assertGreaterThan(1.0, $waited, 'The send must have waited for the apply');
    }

    /** The mail step is a stub that waits. Meanwhile another connection writes the contract and the document. */
    public function test_a_contract_edit_does_not_wait_for_the_mail_native_mariadb(): void
    {
        $draft = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $pid = $this->startChild(function (callable $pause) use ($draft): string {
            $this->mock(EmailService::class)->shouldReceive('sendNew')->once()->andReturnUsing(function () use ($pause) {
                $pause();

                return new \App\Models\Email;
            });
            app(SigningService::class)->send($draft);

            return 'sent';
        });
        [, $waited] = $this->timed(function () use ($draft): void {
            DB::table('contracts')->where('id', $this->contract->id)->update(['name' => 'Example contract edited']);
            DB::table('signable_documents')->where('id', $draft->id)->update(['recipient_name' => 'Recipient edited']);
        });

        $this->assertSame('sent', $this->childResult($pid));
        $this->assertLessThan(1.0, $waited, 'The edits must not wait for the mail');
        $this->assertSame(['Example contract edited', 'Recipient edited', 'sent'], [$this->contract->fresh()->name, $draft->fresh()->recipient_name, $draft->fresh()->status]);
    }

    /** The undo after a refused mail takes the contract first, so it waits for an apply holding nothing the apply needs. */
    public function test_an_undo_waits_for_an_apply_and_both_succeed_native_mariadb(): void
    {
        $agreement = $this->agreementNotApplied();
        $draft = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        $pid = null;
        $this->mock(EmailService::class)->shouldReceive('sendNew')->once()->andReturnUsing(function () use ($agreement, &$pid) {
            $pid = $this->startChild(function (callable $pause) use ($agreement): string {
                $paused = false;
                DB::listen(function ($query) use (&$paused, $pause): void {
                    if (! $paused && str_starts_with($query->sql, 'select * from `contract_activities`')) {
                        $paused = true;
                        $pause();
                    }
                });

                return $this->billing()->afterFinal($agreement, null);
            });
            throw new \App\Services\Graph\GraphClientException('synthetic refusal', 403);
        });
        [$send, $waited] = $this->timed(fn () => app(SigningService::class)->send($draft));
        $apply = $this->childResult($pid);

        $this->assertSame(['applied', 'threw: signing_mail_failed', 'draft'], [$apply, $send, $draft->fresh()->status]);
        $this->assertGreaterThan(1.0, $waited, 'The undo must have waited for the apply');
    }
}
