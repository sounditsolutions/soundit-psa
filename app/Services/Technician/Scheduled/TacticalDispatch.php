<?php

namespace App\Services\Technician\Scheduled;

use App\Models\Asset;
use App\Models\User;
use App\Services\Tactical\MatchingSendLock;
use App\Services\Tactical\TacticalActionConfirmToken;
use App\Services\Tactical\TacticalActionService;
use Illuminate\Support\Facades\DB;

final class TacticalDispatch
{
    public function __construct(private ScheduledCoordinator $coordinator, private TacticalEvidence $evidence, private TacticalActionService $bus) {}

    public function run(int $id): void
    {
        $row = DB::table('scheduled_authorizations')->find($id);
        if (! $row || ! TacticalPlan::supports($row->action_type)) {
            return;
        }
        $nonce = $this->coordinator->claim($id);
        if ($nonce === null || ! $this->coordinator->intent($id, $nonce, $this->evidence)) {
            return;
        }
        // Only the intent winner sends. Neither transport uncertainty nor process death retries.
        // Uncertainty starts at the send: a failure before it provably left nothing behind.
        $outcome = 'failed';
        $failureReason = 'no_vendor_request';
        $action = null;
        try {
            $row = DB::table('scheduled_authorizations')->find($id);
            $sealed = ApprovalEnvelope::open($row->ciphertext, $row->digest);
            $plan = $sealed['binding']['payload'];
            $asset = Asset::with('tacticalAsset')->findOrFail($plan['asset_id']);
            if ($asset->tacticalAsset?->agent_id !== $plan['agent_id'] || (int) $asset->client_id !== (int) $row->client_id) {
                throw new \RuntimeException('dispatch_target_changed');
            }
            $action = new TacticalScheduledAction($plan['type'], $id, $nonce);
            // A token-approved row (immediate lane) has NO approver: approver_user_id is
            // NULL and findOrFail would throw, silently settling every such row 'failed'.
            // The bus already accepts a null actor carrying the 'scheduled:<id>' label
            // below, and the confirm token already accepts a null actor id, so the absence
            // is passed through rather than filled with a stand-in user — which would put a
            // real technician's id on an action they never authorised.
            $user = $row->approver_user_id === null ? null : User::findOrFail($row->approver_user_id);
            $confirm = $action->isDestructive() ? TacticalActionConfirmToken::issue(
                $action->key(), $plan['agent_id'], $user?->id, $action->payloadHash($plan['params']),
            ) : null;
            if (! $this->coordinator->beforeSend($id, $nonce)) {
                return;
            }
            $outcome = 'uncertain';
            $result = $this->bus->dispatch($action, $asset, $user, $plan['params'], $confirm, 'scheduled:'.$id, $row->ticket_id);
            if ($action->receiptHandled || $result->message === 'scheduled_no_send') {
                return;
            }
            if ($result->isOk() && in_array($result->stdout, ['completed', 'submitted', 'uncertain'], true)) {
                $outcome = $result->stdout;
            } elseif (in_array($result->status, ['denied', 'rejected', 'blocked'], true)) {
                // The bus classifies these before execute(): no request reached the provider.
                $outcome = 'failed';
                $failureReason = match ($result->matchingSend) {
                    MatchingSendLock::BUSY => 'matching_send_in_progress',
                    MatchingSendLock::UNAVAILABLE => 'matching_send_check_failed',
                    default => $failureReason,
                };
            }
        } catch (\Throwable) {
            // No raw vendor/command bytes to logs, flash or scheduled notes.
        }
        // execute() may already have settled this row and recorded its own receipt before
        // a later bus step (the audit write) threw. That throw says nothing about the
        // vendor outcome, so never contradict the settled evidence with a second receipt.
        if ($action?->receiptHandled) {
            return;
        }
        // Every 'failed' above is decided before the send, so this dispatcher — and only
        // this dispatcher — may state that no request reached the provider.
        if (! $this->coordinator->settle($id, $nonce, $outcome, $outcome === 'failed' ? $failureReason : null)) {
            // These synchronous endpoints have no stable vendor operation ID.
            $this->coordinator->lateReceipt($id, $nonce, 'tactical', null, $outcome);

            return;
        }
    }
}
