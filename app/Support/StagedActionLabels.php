<?php

namespace App\Support;

/**
 * The SINGLE source of operator-facing labels for staged/held action types
 * (psa-2f0bg UX review psa-90ix3).
 *
 * A raw action_type like `cipp_stage_reset_user_password` is implementation
 * language; an operator scanning a phone notification or a cockpit card needs
 * "CIPP password reset". This map is that translation, and it lives in ONE place
 * on purpose: the cockpit badge (resources/views/cockpit/index.blade.php) and the
 * staged-action notification job both consume it, so the operator sees the same
 * name in both surfaces and neither can drift. Adding a second label list — the
 * thing the review explicitly warned against — is exactly the N-lists-that-must-
 * agree failure this codebase keeps paying for (the #306 badge map that rendered a
 * password reset as "Reply").
 *
 * An unknown type falls back to a de-slugged, title-cased form rather than the raw
 * slug, so a newly added action is at least readable before it earns a curated
 * label. StagedActionLabelsTest asserts every currently-stageable type has a
 * curated (non-fallback) entry, so "readable but ugly" can never quietly ship.
 */
class StagedActionLabels
{
    /**
     * @var array<string, string> action_type => operator-facing label.
     *
     * These MIRROR the cockpit badge labels exactly (the cockpit consumes this same
     * map via $badgeFor), so the operator sees one consistent name across the cockpit
     * card and the notification. StagedActionLabelsTest asserts the cockpit blade and
     * this map cannot drift.
     */
    private const LABELS = [
        // PSA-native
        'propose_close' => 'Proposed close',
        'propose_merge' => 'Proposed merge',
        'merge_ticket' => 'Ticket merge',
        'propose_asset_merge' => 'Proposed asset merge',
        'merge_asset' => 'Asset merge',
        'propose_resolution' => 'Proposed resolution',
        'stage_email' => 'Staged email',
        'send_email' => 'Staged email',
        'stage_public_note' => 'Staged public note',
        'write_public_note' => 'Staged public note',
        // psa-d9ayt: the staged close records a propose_close run, so its operator-facing
        // label matches propose_close ("Proposed close"). The alias needs its own curated
        // entry so StagedActionLabelsTest's every-stageable-type guard passes.
        'stage_close_ticket' => 'Proposed close',
        'stage_resolve_email_item' => 'Resolve email sender backlog',
        'stage_resolve_phone_call' => 'Resolve phone call identity',
        'stage_set_call_billable' => 'Call billability change',
        'stage_move_time_entry_contract' => 'Time entry contract move',
        'stage_set_billable_time' => 'Billable time change',
        'stage_block_caller' => 'Block caller',
        'stage_allow_caller' => 'Allow caller',
        'direct_close' => 'Closed directly',

        // Tactical
        'tactical_stage_script' => 'Tactical script',
        'tactical_stage_command' => 'Tactical command',
        'tactical_stage_reboot' => 'Tactical reboot',
        'tactical_stage_shutdown' => 'Tactical shutdown',
        'tactical_stage_recover_mesh' => 'Tactical recovery',
        'tactical_stage_maintenance' => 'Tactical maintenance',
        'tactical_stage_open_remote_control' => 'Tactical remote control',
        'tactical_stage_start_service' => 'Tactical start service',
        'tactical_stage_stop_service' => 'Tactical stop service',
        'tactical_stage_restart_service' => 'Tactical restart service',
        'tactical_stage_install_approved_patches' => 'Tactical patch install',
        'tactical_stage_reset_patch_policies' => 'Tactical policy reset',
        'tactical_stage_run_policy_task_all' => 'Tactical policy task',
        'tactical_stage_remove_agent' => 'Tactical agent removal',
        'tactical_stage_set_client_custom_field' => 'Tactical client field',

        // CIPP / Microsoft 365
        'cipp_stage_reset_user_password' => 'CIPP password reset',
        'cipp_stage_disable_user_sign_in' => 'CIPP disable sign-in',
        'cipp_stage_enable_user_sign_in' => 'CIPP enable sign-in',
        'cipp_stage_revoke_user_sessions' => 'CIPP revoke sessions',
        'cipp_stage_remove_user_mfa_methods' => 'CIPP remove MFA',
        'cipp_stage_set_legacy_per_user_mfa' => 'CIPP legacy MFA',
        'cipp_stage_assign_user_license' => 'CIPP assign license',
        'cipp_stage_assign_tenant_user_license' => 'CIPP assign license (tenant user)',
        'cipp_stage_remove_user_license' => 'CIPP remove license',
        'cipp_stage_convert_mailbox' => 'CIPP mailbox convert',
        'cipp_stage_set_mailbox_forwarding' => 'CIPP mailbox forwarding',
        'cipp_stage_set_mailbox_gal_visibility' => 'CIPP GAL visibility',
        'cipp_stage_set_mailbox_out_of_office' => 'CIPP out of office',
        'cipp_stage_set_mailbox_delegate' => 'CIPP mailbox delegate',
        'cipp_stage_remove_directory_role' => 'CIPP directory role removal',
        'cipp_stage_add_directory_role' => 'CIPP JIT role queue (unverified)',
        'cipp_stage_remove_mailbox_rule' => 'CIPP mailbox rule removal',
        'cipp_stage_release_quarantine_message' => 'CIPP quarantine release',
        'cipp_stage_add_tenant_allow_entry' => 'CIPP tenant allow-list',
        'cipp_stage_wipe_device' => 'CIPP device wipe',
        'cipp_stage_reassign_onedrive' => 'CIPP OneDrive handover',
        'cipp_stage_offboard_user' => 'CIPP offboarding admission',
        'cipp_stage_create_user' => 'CIPP create user',
        'cipp_stage_edit_user' => 'CIPP edit user',
        'cipp_stage_set_group_membership' => 'CIPP group membership',

        // Calendar & scheduling (psa-lulgh)
        'calendar_stage_create_event' => 'Calendar event create',
        'calendar_stage_update_event' => 'Calendar event update',
        'calendar_stage_cancel_event' => 'Calendar event cancel',
        'calendar_stage_respond_event' => 'Calendar event response',

        // Huntress SOC
        'huntress_stage_resolve_escalation' => 'Huntress escalation resolve',
        'huntress_stage_create_unwanted_access_rule' => 'Huntress access rule create',
        'huntress_stage_update_unwanted_access_rule' => 'Huntress access rule update',
        'huntress_stage_delete_unwanted_access_rule' => 'Huntress access rule delete',
        'huntress_stage_request' => 'Huntress API request',

        // Mesh Email Security
        'mesh_stage_add_allow_rule' => 'Mesh allow rule',
        'mesh_stage_remove_allow_rule' => 'Mesh allow rule removal',
        'mesh_stage_edit_allow_rule' => 'Mesh allow rule expiry edit',
        'mesh_stage_add_block_rule' => 'Mesh block rule',
        'mesh_stage_remove_block_rule' => 'Mesh block rule removal',

        // Control D client onboarding (B4)
        'controld_stage_onboard_client' => 'Control D client onboarding',

        // Billing (staged prepaid-block invoice)
        'billing_stage_prepay_invoice' => 'Prepaid-block invoice (create and push)',
    ];

    /**
     * action_type prefixes for staged actions that side-effect an OUTSIDE system
     * (an RMM device, an M365 tenant, a Graph calendar) and therefore surface in
     * the cockpit "actions" lane behind an approval card. PSA-native staged
     * actions (proposed close/merge, staged email/note) are laned separately and
     * are deliberately NOT here.
     *
     * This lives in the one place both the cockpit query (CockpitQuery::
     * isEndpointOrAccountAction) and the cockpit blade ($isAccountAction) already
     * consume, so the two lanes cannot drift. Registering a family's label above
     * without adding its prefix here is exactly the drift that left
     * calendar_stage_* with labels and badges but no card and no Approve — a
     * staged cancellation the operator could never see (psa-lulgh review). A new
     * side-effecting family is one line here, once.
     *
     * @var array<int, string>
     */
    private const VENDOR_SIDE_EFFECT_PREFIXES = ['tactical_stage_', 'cipp_stage_', 'calendar_stage_', 'huntress_stage_', 'mesh_stage_', 'controld_stage_', 'billing_stage_'];

    /**
     * Whether a staged action_type is an externally side-effecting vendor write —
     * the cockpit "actions" (endpoint/account) lane that must render an approval
     * card. Single source for both the query and the blade.
     */
    public static function isVendorSideEffectAction(string $actionType): bool
    {
        foreach (self::VENDOR_SIDE_EFFECT_PREFIXES as $prefix) {
            if (str_starts_with($actionType, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Operator-facing label for a staged/held action type. Never returns a raw slug. */
    public static function humanLabel(string $actionType): string
    {
        return self::LABELS[$actionType] ?? self::deslug($actionType);
    }

    /** Whether this type has a curated label (vs the de-slug fallback). */
    public static function hasCuratedLabel(string $actionType): bool
    {
        return array_key_exists($actionType, self::LABELS);
    }

    private static function deslug(string $actionType): string
    {
        // cipp_stage_foo_bar -> "Foo bar" (strip vendor/stage prefixes, title-case first word).
        $slug = preg_replace('/^(cipp|tactical)_(stage_)?/', '', $actionType) ?? $actionType;
        $words = str_replace('_', ' ', (string) $slug);

        return ucfirst(trim($words)) ?: $actionType;
    }
}
