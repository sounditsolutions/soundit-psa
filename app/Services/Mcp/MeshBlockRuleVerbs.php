<?php

namespace App\Services\Mcp;

use App\Enums\TechnicianRunState;
use App\Models\Client;
use App\Models\MeshAllowRule;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Services\Mesh\MeshClientException;
use App\Services\Mesh\MeshWriteClient;
use App\Services\Mesh\MeshWriteRejectedException;
use Illuminate\Support\Facades\Crypt;

/**
 * The Mesh BLOCK-rule verbs of StaffMeshAdminToolExecutor:
 * `mesh_add_block_rule`, `mesh_remove_block_rule` (both staged only) and the
 * read `mesh_list_block_rules`, plus the allow/block conflict check both verb
 * families run.
 *
 * Kept in a trait so the block lane reads as one unit beside the allow lane.
 * It shares the executor's private helpers (ticket resolution, audit rows,
 * run slots, expiry grammar) and adds these guards of its own:
 *
 *  - SCOPE. The tenant is the client's `mesh_customer_id`, nothing else.
 *    MeshWriteClient::createBlockRule() is the only method that sends a block
 *    `ab`, and it never sends `customers[]` or binds the global route.
 *  - PINNED CARD. Every value the approval card shows is carried in the
 *    encrypted payload and compared against live state at approval; any
 *    difference declines with nothing created and closes the card.
 *  - ONE RULE PER APPROVAL. A run that already produced a create (a ledger
 *    row or an audit row carrying its id) never creates again, however the
 *    approval is replayed.
 *  - CONFLICT. Neither verb creates its rule while a rule of the other kind
 *    has an overlapping sender (sendersOverlap()): checked against the PSA
 *    ledger and the rules Mesh lists for this customer (listCustomerRules():
 *    rows whose customer is this tenant) at staging and again at approval,
 *    for both verbs. listCustomerRules() reads every page of Mesh's rule
 *    list and drops each row not tied to this tenant unchecked.
 *    Partner-wide and global rules are not checked, so this is not a
 *    guarantee about every rule in Mesh.
 *  - LEDGER KIND. The block verbs write, answer for and remove only rows of
 *    kind block; the allow verbs only rows of kind allow. The one deliberate
 *    cross-read is the conflict check, which reads the OTHER kind's open
 *    rows to refuse an overlap.
 */
trait MeshBlockRuleVerbs
{
    /**
     * Does a rule on $ruleSender apply to mail from $sender (or the reverse)?
     *
     * A rule on an address covers that address. A rule on a domain covers the
     * domain, every address at it and, per Mesh's documentation ("Creating a
     * Block Rule": a domain entry blocks "a domain AND all subdomains"), its
     * subdomains. Two rules overlap when either covers the other, so a block
     * on a domain conflicts with an allow on one address at it, and the
     * reverse.
     */
    private static function senderCovers(string $ruleSender, string $sender): bool
    {
        $ruleSender = mb_strtolower(trim($ruleSender));
        $sender = mb_strtolower(trim($sender));
        if ($ruleSender === '' || $sender === '') {
            return false;
        }
        if ($ruleSender === $sender) {
            return true;
        }
        if (str_contains($ruleSender, '@')) {
            return false;
        }

        $domain = str_contains($sender, '@') ? substr($sender, strrpos($sender, '@') + 1) : $sender;

        return $domain === $ruleSender || str_ends_with($domain, '.'.$ruleSender);
    }

    private static function sendersOverlap(string $a, string $b): bool
    {
        return self::senderCovers($a, $b) || self::senderCovers($b, $a);
    }

    /**
     * The refusal for an allow/block conflict on this sender, or null.
     *
     * $kind is the kind being CREATED; a conflict is any rule of the other
     * kind whose sender overlaps this one, in either of two places:
     *  1. the PSA ledger: an open record (OPEN_STATES) of the other kind for
     *     this client or on this tenant;
     *  2. the rules Mesh lists for this customer
     *     (MeshWriteClient::listCustomerRules()), which also sees rules made
     *     in the portal for this customer. Every page of Mesh's list is read
     *     and rows not tied to this tenant are dropped unchecked;
     *     partner-wide and global rules are not checked. A row whose `ab` is
     *     not a boolean does not say which kind it is, so
     *     an overlapping one is a refusal too. A list that cannot be read is
     *     a refusal: the check was not made, so it did not pass.
     *
     * The refusal names the existing rule (PSA record id, or Mesh rule id),
     * its kind and its sender. At approval its last sentence says what was
     * and was not sent: the ledger arm runs before any Mesh call; the list
     * arms run after the list read was attempted, and no create follows.
     */
    private function ruleConflict(string $kind, int $clientId, string $tenant, string $sender, bool $atApproval): ?string
    {
        $other = $kind === MeshAllowRule::KIND_BLOCK ? MeshAllowRule::KIND_ALLOW : MeshAllowRule::KIND_BLOCK;
        $verb = $kind === MeshAllowRule::KIND_BLOCK ? 'block' : 'allow';
        $otherArticle = $other === MeshAllowRule::KIND_ALLOW ? 'an' : 'a';
        $verbArticle = $verb === 'allow' ? 'an' : 'a';
        // What was sent, per arm (G-14). At staging no proposal is written on
        // any arm. At approval the ledger arm is reached before any Mesh
        // call; the list arms only after listCustomerRules() was called.
        $ledgerTail = $atApproval ? ' No upstream call was made.' : ' No proposal was staged.';
        $listReadTail = $atApproval ? " Mesh's rule list was read; no create was sent." : ' No proposal was staged.';
        $listFailedTail = $atApproval ? ' No create was sent.' : ' No proposal was staged.';
        // True on every arm that uses it (G-14): the ledger arm (an open
        // record, of this client or on this tenant), the list arm (a row
        // Mesh lists for this tenant, whatever its `active`), and either
        // direction of sendersOverlap(). What clears the refusal differs per
        // arm, so each arm adds its own instruction ($clearOwn and the rest).
        $refuses = "This verb does not create {$verbArticle} {$verb} rule while {$otherArticle} {$other} rule for an overlapping sender (the same sender, a domain that covers it, or, when this sender is a domain, any address or subdomain it covers) is open in the PSA ledger for this client or its Mesh tenant, or is listed in Mesh for this customer, even if Mesh marks it inactive";
        // The removal verbs close only a record of the client they are staged
        // for (removeBlockRuleTarget() and removeAllowRuleTarget() look the
        // record up by that client's id and the rule id given). A record on
        // no client or on another client stays open whatever is removed for
        // this client, so that instruction names Mesh and a hand clear, never
        // a PSA verb. This client's own record is not always closed by a
        // removal either: both verbs read the rule from Mesh's list for the
        // client's CURRENT tenant and match the record by its recorded rule
        // id, so a record with no rule id, one whose rule Mesh lists only on
        // an earlier tenant (a remap), or one whose rule is gone from Mesh is
        // not closed by them.
        // So the own-record instruction names the removal verb for the other
        // kind, those two conditions, and the hand clear otherwise. The list
        // arm re-reads Mesh's live list, so removing the row from Mesh clears
        // it; the instruction does not say which tool does that.
        $removeTool = $other === MeshAllowRule::KIND_ALLOW ? 'mesh_remove_allow_rule' : 'mesh_remove_block_rule';
        $clearOwn = "; that record is on this client: {$removeTool} closes it only if the record carries a Mesh rule id and Mesh still lists that rule for this client's current Mesh tenant; otherwise remove the {$other} rule from Mesh if it is still there, and have staff clear the PSA record by hand.";
        $clearNotOwn = fn (string $whose): string => "; that record is {$whose}, so no removal staged for this client closes it: remove the {$other} rule from Mesh if it is still there, and have staff clear the PSA record by hand.";
        $clearList = "; remove that {$other} rule from Mesh first.";

        $records = MeshAllowRule::query()
            ->where('kind', $other)
            ->whereIn('state', self::OPEN_STATES)
            ->where(fn ($q) => $q->where('client_id', $clientId)->orWhere('mesh_customer_id', $tenant))
            ->orderByDesc('id')
            ->get();

        foreach ($records as $record) {
            if (self::sendersOverlap((string) $record->sender, $sender)) {
                // The query matches this client OR this tenant, so the row
                // may belong to another PSA client (a remap) or to none.
                [$owner, $clear] = match (true) {
                    $record->client_id !== null && (int) $record->client_id === $clientId => ['on this client', $clearOwn],
                    $record->client_id === null => ["stored against this client's Mesh tenant, on no PSA client", $clearNotOwn('on no PSA client')],
                    default => ["stored against this client's Mesh tenant, on another PSA client (#{$record->client_id})", $clearNotOwn('on another PSA client')],
                };

                return "Refused: '{$sender}' cannot be given {$verbArticle} {$verb} rule because PSA record #{$record->id} records {$otherArticle} {$other} rule for '{$record->sender}' {$owner}"
                    .($record->mesh_rule_id ? " (Mesh rule '{$record->mesh_rule_id}')" : '')
                    ." in state '{$record->state}'. {$refuses}{$clear}{$ledgerTail}";
            }
        }

        try {
            $rows = $this->client->listCustomerRules($tenant);
        } catch (MeshClientException $e) {
            return "Refused: this client's Mesh rules could not be read, so the check for {$otherArticle} {$other} rule on '{$sender}' was not made: "
                .rtrim($e->statusPhrase('the rule list read'), '.').'.'.$listFailedTail;
        }

        $otherAb = $other === MeshAllowRule::KIND_ALLOW ? MeshWriteClient::ALLOW_RULE : MeshWriteClient::BLOCK_RULE;
        foreach ($rows as $row) {
            $rowSender = is_scalar($row['sender'] ?? null) ? mb_strtolower(trim((string) $row['sender'])) : '';
            if (! self::sendersOverlap($rowSender, $sender)) {
                continue;
            }
            $rowId = is_scalar($row['id'] ?? null) ? trim((string) $row['id']) : '';
            $ab = $row['ab'] ?? null;
            if (! is_bool($ab)) {
                return "Refused: Mesh holds rule '{$rowId}' for '{$rowSender}' on this client's tenant and does not state whether it is an allow or a block rule, so {$verbArticle} {$verb} rule for '{$sender}' cannot be shown not to conflict with it.{$listReadTail}";
            }
            if ($ab === $otherAb) {
                return "Refused: '{$sender}' cannot be given {$verbArticle} {$verb} rule because Mesh already holds {$otherArticle} {$other} rule '{$rowId}' for '{$rowSender}' on this client's tenant"
                    .(($row['active'] ?? null) === false ? ' (marked inactive in Mesh)' : '')
                    .". {$refuses}{$clearList}{$listReadTail}";
            }
        }

        return null;
    }

    /**
     * Resolve and validate a block rule's target from LIVE state: the client,
     * its Mesh tenant (mesh_customer_id, nothing else), the sender and the
     * typed domain confirmation. Called at staging and again at approval.
     *
     * confirm_domain is REQUIRED for a whole-domain block, because that stops
     * every sender at the domain. For a single address it is optional, and
     * when it is given it must match.
     *
     * @return array{sender?: string, domain?: string, whole_domain?: bool, mesh_customer_id?: string, client_name?: string, error?: string}
     */
    private function blockRuleTarget(array $arguments, int $clientId): array
    {
        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $tenant = trim((string) ($client->mesh_customer_id ?? ''));
        if ($tenant === '') {
            return ['error' => "{$client->name} has no Mesh customer mapping; link the client to its Mesh tenant before creating block rules."];
        }
        if (mb_strlen($tenant) > 64) {
            return ['error' => "{$client->name}'s Mesh customer mapping is not a usable Mesh tenant id (longer than 64 characters); fix the mapping before creating block rules."];
        }

        $sender = $this->requiredString($arguments, 'sender');
        if ($sender === null) {
            return ['error' => 'sender is required'];
        }
        $sender = mb_strtolower($sender);

        $domain = $this->senderDomain($sender);
        if ($domain === null) {
            return ['error' => 'sender must be a single email address or a single domain. Wildcards, lists and partial domains are refused.'];
        }
        if (mb_strlen($sender) > 255) {
            return ['error' => 'sender is too long to record against this rule (max 255 characters); no block rule was created.'];
        }

        $wholeDomain = $sender === $domain;
        $confirm = $this->requiredString($arguments, 'confirm_domain');
        if ($wholeDomain && ($confirm === null || mb_strtolower($confirm) !== $domain)) {
            return ['error' => "A whole-domain block needs confirm_domain, and it must exactly match the domain ('{$domain}'). No block rule was created."];
        }
        if (! $wholeDomain && $confirm !== null && mb_strtolower($confirm) !== $domain) {
            return ['error' => "confirm_domain was given but does not match the sender's domain ('{$domain}'). No block rule was created."];
        }

        return [
            'sender' => $sender,
            'domain' => $domain,
            'whole_domain' => $wholeDomain,
            'mesh_customer_id' => $tenant,
            'client_name' => (string) $client->name,
        ];
    }

    /** This client's open BLOCK records for $sender (OPEN_STATES). */
    private function openBlockRecord(int $clientId, string $sender): ?MeshAllowRule
    {
        return MeshAllowRule::query()
            ->where('kind', MeshAllowRule::KIND_BLOCK)
            ->where('client_id', $clientId)
            ->where('sender', $sender)
            ->whereIn('state', self::OPEN_STATES)
            ->latest('id')
            ->first();
    }

    /** The approval-card sentence for what approving does, in plain words. */
    private static function blockEffectLine(string $sender, string $domain, bool $wholeDomain, string $clientName, ?\Illuminate\Support\Carbon $expiresAt): string
    {
        $who = $wholeDomain
            ? "mail from EVERY address at '{$domain}' (and at its subdomains) to {$clientName}"
            : "mail from the single address '{$sender}' to {$clientName}";
        $until = $expiresAt === null
            ? 'PERMANENTLY: the rule has NO EXPIRY, so nothing removes it automatically; it stays until someone removes it (mesh_remove_block_rule)'
            : 'until the PSA removes the rule on '.$expiresAt->toDayDateTimeString().' UTC';

        return "Approving BLOCKS {$who} in Mesh Email Security, {$until}.";
    }

    /** What the vendor documents for blocked mail; read on docs.emailsecurity.app ("Creating a Block Rule", "Email Statuses"). */
    private const BLOCK_VENDOR_NOTE = 'Mesh\'s own documentation says a block rule deletes matching mail, and that a rule matches the header-from or the envelope-from address.';

    /** The customer read gives no domain list, so a block of the client's own domain cannot be refused mechanically. */
    private const OWN_DOMAIN_WARNING = 'WARNING: the PSA cannot read this client\'s own mail domains from Mesh, so it has NOT checked that this sender is not one of them. Do not approve a block on the client\'s own domain or its own addresses.';

    private const BLOCK_COMMENT_PREFIX = 'PSA block';

    private function generateBlockComment(): string
    {
        $token = preg_replace('/[^A-Za-z0-9]/', '', \Illuminate\Support\Str::random(self::COMMENT_TOKEN_LENGTH * 2)) ?? '';
        $token = mb_substr($token.'0000000000', 0, self::COMMENT_TOKEN_LENGTH);

        return self::BLOCK_COMMENT_PREFIX.' '.strtoupper($token);
    }

    /**
     * The approval card for a block, built from pinned values only. Built at
     * staging, and REBUILT at approval from live state: any difference
     * between the two is a change after staging, and the approval declines.
     *
     * @param  array{sender: string, domain: string, whole_domain: bool, client_name: string}  $target
     */
    private static function blockCardText(array $target, ?\Illuminate\Support\Carbon $expiresAt, string $comment, string $attribution, string $reason): string
    {
        return self::blockEffectLine($target['sender'], $target['domain'], $target['whole_domain'], $target['client_name'], $expiresAt)."\n"
            .($target['whole_domain']
                ? "Scope: EVERY sender at '{$target['domain']}' — a whole-domain block, wider than a single address.\n"
                : "Scope: this one address only; other senders at '{$target['domain']}' are unaffected.\n")
            .self::BLOCK_VENDOR_NOTE."\n"
            .self::OWN_DOMAIN_WARNING."\n"
            .'Mesh will record the rule as created by '.$attribution.", not by the approving technician; the PSA audit row records the approver and this ticket.\n"
            ."Mesh comment: {$comment}\n"
            .'Reason: '.$reason;
    }

    /**
     * Stage a block rule for cockpit approval. There is no immediate lane.
     *
     * @return array<string, mixed>
     */
    private function stageBlockRule(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'mesh_stage_add_block_rule';

        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $this->contentHash($tool, $clientId, 'guard', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $target = $this->blockRuleTarget($arguments, $clientId);
        $baseHash = $this->contentHash($tool, $clientId, 'block-rule-'.($target['sender'] ?? 'unresolved'), [
            'mesh_customer_id' => $target['mesh_customer_id'] ?? null,
        ]);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $baseHash, $target['error'], $actorLabel);

            return ['error' => $target['error']];
        }

        $expiry = $this->requestedExpiry($arguments);
        if (isset($expiry['error'])) {
            $message = str_replace('an allow rule cannot be created already expired', 'a block rule cannot be created already expired', $expiry['error']);
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $baseHash, $message, $actorLabel);

            return ['error' => $message];
        }
        $expiresAt = $expiry['expires_at'];

        $existing = $this->openBlockRecord($clientId, $target['sender']);
        if ($existing !== null) {
            $message = "A block rule for '{$target['sender']}' is already recorded for this client as PSA record #{$existing->id} (state '{$existing->state}', "
                .self::expiryPhrase($existing->expires_at).'); no proposal was staged.';
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $baseHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $conflict = $this->ruleConflict(MeshAllowRule::KIND_BLOCK, $clientId, $target['mesh_customer_id'], $target['sender'], false);
        if ($conflict !== null) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $baseHash, $conflict, $actorLabel);

            return ['error' => $conflict];
        }

        $contentHash = $this->contentHash($tool, $clientId, 'block-rule-'.$target['sender'], [
            'mesh_customer_id' => $target['mesh_customer_id'],
            'expires_at' => self::expiryValue($expiresAt),
        ]);

        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $awaitingForSender = $this->awaitingRunForSender($ticket->id, $tool, $target['sender']);
        if ($awaitingForSender !== null) {
            $message = "A proposal to block '{$target['sender']}' for this client is already awaiting approval on this ticket with a different lifetime; approve or deny run #{$awaitingForSender->id} before staging another for this sender. No proposal was staged.";
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $contentHash, $message, $actorLabel, $awaitingForSender->id);

            return ['error' => $message];
        }

        $comment = $this->generateBlockComment();
        $attribution = $this->upstreamIdentityLabel();
        $proposedContent = self::blockCardText($target, $expiresAt, $comment, $attribution, $guard['reason']);

        $meta = [
            'drafted_by' => $actorLabel,
            'drafted_by_token' => $tokenLabel,
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => [
                'sender' => $target['sender'],
                'client' => $target['client_name'],
                'scope' => $target['whole_domain'] ? 'whole domain' : 'single address',
                'expires_at' => self::expiryValue($expiresAt),
                'expiry_note' => self::expiryPhrase($expiresAt),
                'comment' => $comment,
                'upstream_attribution' => $attribution,
                'own_domain_check' => 'not made: the customer read gives no domain list',
            ],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    'sender' => $target['sender'],
                    'confirm_domain' => $target['domain'],
                    'comment' => $comment,
                    'expires_at' => self::expiryValue($expiresAt),
                    'reason' => $guard['reason'],
                    // The pins: every value the card shows. Approval rebuilds
                    // the card from LIVE state with these and declines on any
                    // difference.
                    'pinned' => [
                        'mesh_customer_id' => $target['mesh_customer_id'],
                        'client_name' => $target['client_name'],
                        'whole_domain' => $target['whole_domain'],
                        'attribution' => $attribution,
                        'card_sha256' => hash('sha256', $proposedContent),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        $slot = $this->stagedRunSlot($ticket->id, $tool, $contentHash);
        if (isset($slot['error'])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $contentHash, $slot['error'], $actorLabel);

            return ['error' => $slot['error']];
        }
        $contentHash = $slot['content_hash'];

        $run = TechnicianRun::firstOrCreate(
            ['ticket_id' => $ticket->id, 'action_type' => $tool, 'content_hash' => $contentHash],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state !== TechnicianRunState::AwaitingApproval) {
                $message = 'Another proposal for this block is already in flight on this ticket; no proposal was staged.';
                $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $contentHash, $message, $actorLabel, $run->id);

                return ['error' => $message];
            }

            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $run->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $ticket, $contentHash, "MCP staged Mesh block rule for '{$target['sender']}': ".self::expiryPhrase($expiresAt).'.', $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'sender' => $target['sender'],
            'scope' => $target['whole_domain'] ? 'domain' : 'address',
            'expires_at' => self::expiryValue($expiresAt),
            'message' => 'Staged for cockpit approval ('.self::expiryPhrase($expiresAt).').',
        ];
    }

    /**
     * One rule per approval: has THIS run already produced a create? A ledger
     * row carrying the run, or an audit row of the create verb for the run
     * that says the create was attempted to an end (executed, or executed
     * with a fault). Asked before anything else at approval, so a replayed
     * approval (a run put back in the queue, an undo, a double submit that
     * got past the claim) never sends a second create.
     */
    private function runAlreadyCreated(string $tool, ?TechnicianRun $run): bool
    {
        if ($run === null) {
            return false;
        }

        if (MeshAllowRule::query()->where('technician_run_id', $run->id)->exists()) {
            return true;
        }

        return TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('run_id', $run->id)
            ->whereIn('result_status', ['executed', 'executed_with_fault'])
            ->exists();
    }

    /**
     * The values on the card that differ from live state now, or [] when
     * every pinned value still holds.
     *
     * @param  array<string, mixed>  $pinned
     * @param  array<string, mixed>  $live
     * @return list<string>
     */
    private static function pinDrift(array $pinned, array $live): array
    {
        $drift = [];
        foreach ($pinned as $key => $value) {
            if (! array_key_exists($key, $live) || $live[$key] !== $value) {
                $drift[] = (string) $key;
            }
        }

        return $drift;
    }

    /**
     * Execute an approved block rule. Only reachable through
     * approveStagedRun().
     *
     * @return array<string, mixed>
     */
    private function executeBlockRule(array $arguments, int $clientId, string $actorLabel, ?TechnicianRun $run = null, ?int $approverId = null): array
    {
        $tool = 'mesh_add_block_rule';
        $sender = is_scalar($arguments['sender'] ?? null) ? mb_strtolower(trim((string) $arguments['sender'])) : 'unresolved';
        $contentHash = $this->contentHash('mesh_stage_add_block_rule', $clientId, 'block-rule-'.$sender, [
            'mesh_customer_id' => is_array($arguments['pinned'] ?? null) ? ($arguments['pinned']['mesh_customer_id'] ?? null) : null,
        ]);

        $decline = function (string $message, bool $close = false) use ($tool, $clientId, $contentHash, $actorLabel, $run, $approverId): array {
            if ($close) {
                $message .= ' '.$this->closeSpentCard($run);
            }
            $this->auditAttempt($tool, 'blocked', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return $close ? ['error' => $message, 'close_card' => true] : ['error' => $message];
        };

        // ONE RULE PER APPROVAL.
        if ($this->runAlreadyCreated($tool, $run)) {
            return $decline("This card already sent its create for '{$sender}'; a card creates at most one rule, so nothing was sent this time.", true);
        }

        $pinned = is_array($arguments['pinned'] ?? null) ? $arguments['pinned'] : null;
        if ($pinned === null || ! array_key_exists('expires_at', $arguments) || ! is_string($arguments['comment'] ?? null)) {
            return $decline('The approved proposal does not carry the values its card showed; nothing was created. Stage a new proposal.', true);
        }

        $target = $this->blockRuleTarget($arguments, $clientId);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $contentHash, $target['error'].' (re-checked at approval; nothing was created)', $actorLabel, $run?->id, $approverId);

            return ['error' => $target['error'].' (re-checked at approval; nothing was created)'];
        }

        $expiry = $this->requestedExpiry($arguments);
        if (isset($expiry['error'])) {
            $message = str_replace('an allow rule cannot be created already expired', 'a block rule cannot be created already expired', $expiry['error'])
                .' No upstream call was made; stage a new proposal with a valid expiry.';
            $this->auditAttempt($tool, 'rejected', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }
        $expiresAt = $expiry['expires_at'];
        $comment = (string) $arguments['comment'];

        // EVERY VALUE ON THE CARD IS PINNED. The card is rebuilt from live
        // state and compared with what the approver read; a tenant remap, a
        // renamed client, a changed attribution or any other difference
        // declines with nothing created, and the card is closed.
        $reason = is_scalar($arguments['reason'] ?? null) ? (string) $arguments['reason'] : '';
        $attribution = $this->upstreamIdentityLabel();
        $live = [
            'mesh_customer_id' => $target['mesh_customer_id'],
            'client_name' => $target['client_name'],
            'whole_domain' => $target['whole_domain'],
            'attribution' => $attribution,
            'card_sha256' => hash('sha256', self::blockCardText($target, $expiresAt, $comment, $attribution, $reason)),
        ];
        $drift = self::pinDrift($pinned, $live);
        if ($drift !== []) {
            return $decline('What this card showed has changed since it was staged ('.implode(', ', $drift).'), so it was not approved against what is true now and no rule was created. No upstream call was made. Stage a new proposal if the block is still needed.', true);
        }

        $existing = $this->openBlockRecord($clientId, $target['sender']);
        if ($existing !== null) {
            return $decline("A block rule for '{$target['sender']}' is already recorded for this client as PSA record #{$existing->id} (state '{$existing->state}'); no upstream call was made.", true);
        }

        // CONFLICT, again, at approval: the ledger and the live tenant list.
        $conflict = $this->ruleConflict(MeshAllowRule::KIND_BLOCK, $clientId, $target['mesh_customer_id'], $target['sender'], true);
        if ($conflict !== null) {
            return $decline($conflict);
        }

        try {
            $created = $this->client->createBlockRule($target['mesh_customer_id'], $target['sender'], $comment, $expiresAt?->toIso8601String());
        } catch (MeshWriteRejectedException $e) {
            $message = 'Mesh refused the block rule: '.$e->statusPhrase('the create');
            $this->auditAttempt($tool, 'rejected', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        } catch (MeshClientException $e) {
            if (! $this->createMayHaveCommitted($e)) {
                $message = 'The block rule was not created: '.$e->statusPhrase('the create');
                $this->auditAttempt($tool, 'rejected', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

                return ['error' => $message];
            }

            return $this->recordBlockOutcome($target, $comment, $expiresAt, $clientId, $contentHash, $actorLabel, $run, $approverId, null, 'Mesh did not acknowledge the create ('.$e->statusPhrase('the create').')');
        }

        return $this->recordBlockOutcome($target, $comment, $expiresAt, $clientId, $contentHash, $actorLabel, $run, $approverId, $created, null);
    }

    /**
     * Record what a block create did, as the allow create does: a ledger row
     * of kind block is written for every create that did (or may have)
     * reach Mesh, BEFORE any verdict, because that row is the only thing that
     * will ever remove the rule. Scope is proved only by the 201's
     * `added_for`; with no 201 ($created null) it is unproved by definition.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>|null  $created
     * @return array<string, mixed>
     */
    private function recordBlockOutcome(array $target, string $comment, ?\Illuminate\Support\Carbon $expiresAt, int $clientId, string $contentHash, string $actorLabel, ?TechnicianRun $run, ?int $approverId, ?array $created, ?string $unacknowledged): array
    {
        $tool = 'mesh_add_block_rule';

        $addedFor = $created !== null && is_array($created['added_for'] ?? null)
            ? array_values(array_filter(array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $created['added_for']), static fn (string $v): bool => $v !== ''))
            : [];
        $scopeProved = $created !== null && $addedFor === [$target['mesh_customer_id']];
        $attestedTenant = $addedFor === [] || in_array($target['mesh_customer_id'], $addedFor, true)
            ? $target['mesh_customer_id']
            : mb_substr($addedFor[0], 0, 64);

        $match = null;
        $rereadError = null;
        try {
            $match = $this->client->findRuleByComment($attestedTenant, $target['sender'], $comment);
        } catch (MeshClientException $e) {
            $rereadError = $e->statusPhrase('the rule list read');
        }
        $ruleId = is_scalar($match['id'] ?? null) && (string) $match['id'] !== '' ? (string) $match['id'] : null;
        // The re-read must find a BLOCK rule. A matching row that says it is
        // an allow (or does not say) is not this create's rule.
        if ($match !== null && ($match['ab'] ?? null) !== MeshWriteClient::BLOCK_RULE) {
            $ruleId = null;
            $rereadError = 'the rule found by its comment is not marked as a block rule';
        }
        $settled = $scopeProved && $ruleId !== null;

        $record = $this->recordCreatedRule([
            'client_id' => $clientId,
            'kind' => MeshAllowRule::KIND_BLOCK,
            'ticket_id' => $run?->ticket_id,
            'technician_run_id' => $run?->id,
            'mesh_customer_id' => $attestedTenant,
            'sender' => $target['sender'],
            'comment' => $comment,
            'mesh_rule_id' => $ruleId,
            'expires_at' => $expiresAt,
            'state' => $settled ? MeshAllowRule::STATE_ACTIVE : MeshAllowRule::STATE_UNRESOLVED,
            'scope_proved' => $scopeProved,
            'created_by_actor' => $actorLabel,
            'approver_user_id' => $approverId,
            'upstream_created_by' => is_scalar($match['created_by'] ?? null) ? (string) $match['created_by'] : null,
        ]);

        if ($record === null) {
            $message = ($unacknowledged ?? "Mesh created the block rule for '{$target['sender']}'")
                .", but the PSA record that would track it could not be written, so nothing will remove it. Look for a rule with the comment {$comment} on this client's Mesh tenant and remove it by hand if it is there.";
            $this->auditAttempt($tool, 'executed_with_fault', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['success' => false, 'fault' => 'record_unwritable', 'sender' => $target['sender'], 'message' => $message];
        }

        if ($settled) {
            $summary = "Created Mesh block rule for '{$target['sender']}' scoped to this client; "
                .($expiresAt === null ? 'PERMANENT — no automatic expiry; it stays until someone removes it (mesh_remove_block_rule).' : 'the PSA removes it on '.$expiresAt->toDateString().'.');
            $this->auditAttempt($tool, 'executed', $clientId, null, $contentHash, $summary.' Mesh rule id '.$ruleId.'.', $actorLabel, $run?->id, $approverId);

            return [
                'success' => true,
                'sender' => $target['sender'],
                'mesh_rule_id' => $ruleId,
                'psa_record_id' => $record->id,
                'expires_at' => self::expiryValue($expiresAt),
                'scope_confirmed' => true,
                'message' => $summary,
            ];
        }

        $why = match (true) {
            $unacknowledged !== null => $unacknowledged.', so its scope was never confirmed',
            ! $scopeProved => 'Mesh did not confirm the rule was scoped to this client only',
            default => 'its Mesh rule id could not be recovered by re-read',
        };
        $message = "Block rule for '{$target['sender']}': {$why}"
            .($rereadError !== null ? " (re-read: {$rereadError})" : '')
            .". It is recorded unresolved (PSA record #{$record->id}); check it in the Mesh portal.";
        $record->forceFill(['last_error' => $message])->save();
        $this->auditAttempt($tool, 'executed_with_fault', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

        return [
            'success' => false,
            'fault' => $unacknowledged !== null ? 'create_unacknowledged' : (! $scopeProved ? 'scope_unconfirmed' : 'rule_id_unresolved'),
            'sender' => $target['sender'],
            'psa_record_id' => $record->id,
            'expires_at' => self::expiryValue($expiresAt),
            'message' => $message,
        ];
    }

    /**
     * Resolve a BLOCK removal: PSA-created block rules only. The rule must be
     * a ledger row of kind block that belongs to THIS client, still open,
     * and Mesh must hold it on this client's tenant as a block rule whose
     * sender is the one typed back. Called at staging and at approval.
     *
     * @return array{rule_id?: string, sender?: string, mesh_customer_id?: string, client_name?: string, record?: MeshAllowRule, error?: string}
     */
    private function removeBlockRuleTarget(array $arguments, int $clientId): array
    {
        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $tenant = trim((string) ($client->mesh_customer_id ?? ''));
        if ($tenant === '') {
            return ['error' => "{$client->name} has no Mesh customer mapping; link the client to its Mesh tenant before removing block rules."];
        }

        $ruleId = $this->requiredString($arguments, 'rule_id');
        if ($ruleId === null) {
            return ['error' => 'rule_id is required'];
        }
        if (mb_strlen($ruleId) > 255) {
            return ['error' => 'rule_id is not a Mesh rule id (longer than 255 characters); nothing was removed.'];
        }

        // The KIND scope: a ledger row of kind block, for this client.
        $record = MeshAllowRule::query()
            ->where('kind', MeshAllowRule::KIND_BLOCK)
            ->where('client_id', $clientId)
            ->where('mesh_rule_id', $ruleId)
            ->latest('id')
            ->first();

        if ($record === null) {
            return ['error' => "Rule '{$ruleId}' is not a block rule the PSA created for {$client->name}: this client holds no PSA block record under that id. "
                .'This verb removes only PSA-created block rules; an allow rule is removed with mesh_remove_allow_rule, and a rule made outside the PSA is managed in the Mesh portal. Nothing was removed.'];
        }
        if (! in_array($record->state, self::OPEN_STATES, true)) {
            return ['error' => "The PSA block record for rule '{$ruleId}' (#{$record->id}) is already closed ({$record->state}). Nothing was removed."];
        }

        try {
            $row = $this->client->findRuleById($tenant, $ruleId);
        } catch (MeshClientException $e) {
            return ['error' => "The rule could not be read from Mesh, so its scope could not be checked and nothing was removed: {$e->statusPhrase('the rule list read')}"];
        }
        if ($row === null) {
            return ['error' => "No rule with id '{$ruleId}' belongs to {$client->name}'s Mesh tenant. Nothing was removed."];
        }

        $ab = $row['ab'] ?? null;
        if (! is_bool($ab)) {
            return ['error' => "Mesh did not state whether rule '{$ruleId}' is an allow rule or a block rule, so it was not removed. This verb only ever removes rules Mesh confirms are BLOCK rules."];
        }
        if ($ab !== MeshWriteClient::BLOCK_RULE) {
            return ['error' => "Mesh holds rule '{$ruleId}' as an ALLOW rule, not a block rule, so this verb does not remove it. Nothing was removed."];
        }

        $sender = is_scalar($row['sender'] ?? null) ? mb_strtolower(trim((string) $row['sender'])) : '';
        if ($sender === '' || $sender !== mb_strtolower(trim((string) $record->sender))) {
            return ['error' => "Mesh's sender for rule '{$ruleId}' does not match PSA record #{$record->id}, so nothing was removed. Check the rule in the Mesh portal."];
        }

        $confirm = $this->requiredString($arguments, 'confirm_sender');
        if ($confirm === null || mb_strtolower(trim($confirm)) !== $sender) {
            return ['error' => "confirm_sender must exactly match the sender on rule '{$ruleId}' to remove it. Read the rule first and type its sender back."];
        }

        return [
            'rule_id' => $ruleId,
            'sender' => $sender,
            'mesh_customer_id' => $tenant,
            'client_name' => (string) $client->name,
            'record' => $record,
        ];
    }

    /** @param  array{rule_id: string, sender: string, client_name: string, record: MeshAllowRule}  $target */
    private static function removeBlockCardText(array $target, string $reason): string
    {
        $record = $target['record'];
        $who = str_contains($target['sender'], '@')
            ? "mail from the single address '{$target['sender']}'"
            : "mail from every address at '{$target['sender']}' (and at its subdomains)";

        return "Remove the Mesh Email Security BLOCK rule '{$target['rule_id']}' for {$target['client_name']}.\n"
            ."Approving removes this one rule, which blocks {$who} to {$target['client_name']}. Any other rule that covers this sender still applies after it is removed (another block rule, for example a block on its domain, or any rule made in the Mesh portal); this card does not check for them.\n"
            ."This rule is PSA-created (record #{$record->id}, ".self::expiryPhrase($record->expires_at)."); removing it closes that record.\n"
            ."Removal is immediate and is proved by re-reading the rule: if it is still readable afterwards the removal is reported as a fault, never as done.\n"
            .'Reason: '.$reason;
    }

    /**
     * Stage a block removal for cockpit approval. There is no immediate lane.
     *
     * @return array<string, mixed>
     */
    private function stageRemoveBlockRule(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'mesh_stage_remove_block_rule';

        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $this->contentHash($tool, $clientId, 'guard', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $ruleIdForHash = is_scalar($arguments['rule_id'] ?? null) ? trim((string) $arguments['rule_id']) : 'unresolved';
        $contentHash = $this->contentHash($tool, $clientId, 'remove-block-rule-'.$ruleIdForHash, []);

        $target = $this->removeBlockRuleTarget($arguments, $clientId);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $contentHash, $target['error'], $actorLabel);

            return ['error' => $target['error']];
        }

        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $proposedContent = self::removeBlockCardText($target, $guard['reason']);
        $meta = [
            'drafted_by' => $actorLabel,
            'drafted_by_token' => $tokenLabel,
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => [
                'rule_id' => $target['rule_id'],
                'sender' => $target['sender'],
                'client' => $target['client_name'],
                'psa_record_id' => $target['record']->id,
            ],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    'rule_id' => $target['rule_id'],
                    'confirm_sender' => $target['sender'],
                    'reason' => $guard['reason'],
                    'pinned' => [
                        'mesh_customer_id' => $target['mesh_customer_id'],
                        'psa_record_id' => $target['record']->id,
                        'card_sha256' => hash('sha256', $proposedContent),
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        $slot = $this->stagedRunSlot($ticket->id, $tool, $contentHash);
        if (isset($slot['error'])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $contentHash, $slot['error'], $actorLabel);

            return ['error' => $slot['error']];
        }
        $contentHash = $slot['content_hash'];

        $run = TechnicianRun::firstOrCreate(
            ['ticket_id' => $ticket->id, 'action_type' => $tool, 'content_hash' => $contentHash],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state !== TechnicianRunState::AwaitingApproval) {
                $message = 'Another proposal for this removal is already in flight on this ticket; no proposal was staged.';
                $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $contentHash, $message, $actorLabel, $run->id);

                return ['error' => $message];
            }

            return ['success' => true, 'idempotent' => true, 'ticket_id' => $ticket->id, 'ticket_display_id' => $ticket->display_id, 'run_id' => $run->id, 'message' => 'Already staged; awaiting approval.'];
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $ticket, $contentHash, "MCP staged removal of Mesh block rule '{$target['rule_id']}' (sender '{$target['sender']}').", $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'rule_id' => $target['rule_id'],
            'sender' => $target['sender'],
            'psa_record_id' => $target['record']->id,
            'message' => 'Staged for cockpit approval.',
        ];
    }

    /**
     * Execute an approved block removal. Only reachable through
     * approveStagedRun(). Success is the post-condition (a 404 on the detail
     * read), exactly as on the allow removal.
     *
     * @return array<string, mixed>
     */
    private function executeRemoveBlockRule(array $arguments, int $clientId, string $actorLabel, ?TechnicianRun $run = null, ?int $approverId = null): array
    {
        $tool = 'mesh_remove_block_rule';
        $ruleIdForHash = is_scalar($arguments['rule_id'] ?? null) ? trim((string) $arguments['rule_id']) : 'unresolved';
        $contentHash = $this->contentHash('mesh_stage_remove_block_rule', $clientId, 'remove-block-rule-'.$ruleIdForHash, []);

        // One delete per approval, however often the approval is replayed.
        if ($run !== null && TechnicianActionLog::query()->where('action_type', $tool)->where('run_id', $run->id)
            ->whereIn('result_status', ['executed', 'executed_with_fault'])->exists()) {
            $message = "This card already ran its removal of rule '{$ruleIdForHash}'; nothing was sent this time. ".$this->closeSpentCard($run);
            $this->auditAttempt($tool, 'blocked', $clientId, null, $contentHash, $message, $actorLabel, $run->id, $approverId);

            return ['error' => $message, 'close_card' => true];
        }

        $target = $this->removeBlockRuleTarget($arguments, $clientId);
        if (isset($target['error'])) {
            $message = $target['error'].' (re-checked at approval; nothing was removed)';
            $this->auditAttempt($tool, 'rejected', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        $pinned = is_array($arguments['pinned'] ?? null) ? $arguments['pinned'] : null;
        $reason = is_scalar($arguments['reason'] ?? null) ? (string) $arguments['reason'] : '';
        // No pins at all is not drift: nothing is known to have changed, the
        // payload just does not carry what the card showed. Worded as the
        // create lane words it (executeBlockRule()). removeBlockRuleTarget()
        // above has already read Mesh's rule list, so the read is said.
        if ($pinned === null) {
            $message = 'The approved proposal does not carry the values its card showed, so nothing was removed. Mesh\'s rule list was read; no DELETE was sent. Stage a new proposal. '.$this->closeSpentCard($run);
            $this->auditAttempt($tool, 'blocked', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message, 'close_card' => true];
        }
        $drift = self::pinDrift($pinned, [
            'mesh_customer_id' => $target['mesh_customer_id'],
            'psa_record_id' => $target['record']->id,
            'card_sha256' => hash('sha256', self::removeBlockCardText($target, $reason)),
        ]);
        if ($drift !== []) {
            $message = 'What this card showed has changed since it was staged ('.implode(', ', $drift).'), so nothing was removed. Mesh\'s rule list was read; no DELETE was sent. '.$this->closeSpentCard($run);
            $this->auditAttempt($tool, 'blocked', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message, 'close_card' => true];
        }

        $record = $target['record'];
        $deleteError = null;
        try {
            $this->client->deleteRule($target['rule_id']);
        } catch (MeshClientException $e) {
            $deleteError = $e->statusPhrase('the DELETE');
        }

        $absent = $this->client->ruleAbsent($target['rule_id']);

        if ($absent === true) {
            $record->forceFill(['state' => MeshAllowRule::STATE_REMOVED, 'removed_at' => now(), 'last_error' => null])->save();
            $summary = "Removed Mesh block rule '{$target['rule_id']}' (sender '{$target['sender']}') for this client; absence proved by detail read. PSA record #{$record->id} closed."
                .($deleteError !== null ? ' The DELETE call itself did not answer cleanly ('.$deleteError.'), but the rule is gone.' : '');
            $this->auditAttempt($tool, 'executed', $clientId, null, $contentHash, $summary, $actorLabel, $run?->id, $approverId);

            return ['success' => true, 'rule_id' => $target['rule_id'], 'sender' => $target['sender'], 'psa_record_id' => $record->id, 'removal_proved' => true, 'message' => $summary];
        }

        $message = ($absent === false
            ? "Mesh still returns block rule '{$target['rule_id']}' (sender '{$target['sender']}') after the delete, so it was NOT removed and that sender's mail is still blocked."
            : "Whether block rule '{$target['rule_id']}' (sender '{$target['sender']}') was removed could NOT be measured; treat the block as still in place until it is checked.")
            .($deleteError !== null ? ' The DELETE call reported: '.$deleteError.'.' : '')
            ." PSA record #{$record->id} stays open; check it in the Mesh portal.";
        $record->forceFill(['state' => MeshAllowRule::STATE_REAP_FAILED, 'last_error' => $message])->save();
        $this->auditAttempt($tool, 'executed_with_fault', $clientId, null, $contentHash, $message, $actorLabel, $run?->id, $approverId);

        return ['success' => false, 'fault' => $absent === false ? 'removal_unproved' : 'removal_unmeasurable', 'rule_id' => $target['rule_id'], 'psa_record_id' => $record->id, 'removal_proved' => false, 'message' => $message];
    }

    /**
     * READ: one client's Mesh BLOCK rules. Every row carries `action: block`;
     * mesh_list_allow_rules is unchanged and still lists no block rows.
     *
     * @return array<string, mixed>
     */
    private function listBlockRules(array $arguments, ?int $clientId): array
    {
        if ($refused = $this->refusedArgumentKeys(self::BLOCK_LIST_TOOL, $arguments)) {
            return ['error' => 'These parameters are not accepted by '.self::BLOCK_LIST_TOOL.': '.implode('; ', $refused).'. Nothing was read.'];
        }

        $client = $clientId !== null && $clientId > 0 ? Client::find($clientId) : null;
        if (! $client) {
            return ['error' => 'Client not found'];
        }
        $tenant = trim((string) ($client->mesh_customer_id ?? ''));
        if ($tenant === '') {
            return ['error' => "{$client->name} has no Mesh customer mapping; link the client to its Mesh tenant before listing its block rules. Nothing was read."];
        }

        $filter = null;
        if (array_key_exists('sender', $arguments)) {
            $filter = $this->senderFilter($arguments['sender']);
            if (isset($filter['error'])) {
                return ['error' => $filter['error']];
            }
        }

        try {
            $rows = $this->client->listCustomerRules($tenant);
        } catch (MeshClientException $e) {
            return ['error' => "{$client->name}'s Mesh block rules could not be read: ".$e->statusPhrase('the rule list read').'. This is not an empty list; retry, and report it if it persists.'];
        }

        $records = MeshAllowRule::query()
            ->where('kind', MeshAllowRule::KIND_BLOCK)
            ->where('client_id', $client->id)
            ->whereNotNull('mesh_rule_id')
            ->get()
            ->keyBy(fn (MeshAllowRule $r): string => (string) $r->mesh_rule_id);

        $rules = [];
        $unlabelled = 0;
        foreach ($rows as $row) {
            $ab = $row['ab'] ?? null;
            if ($ab === MeshWriteClient::ALLOW_RULE) {
                continue;
            }
            if ($ab !== MeshWriteClient::BLOCK_RULE) {
                $unlabelled++;

                continue;
            }
            $sender = is_scalar($row['sender'] ?? null) ? mb_strtolower(trim((string) $row['sender'])) : '';
            if ($filter !== null && ! $this->senderMatches($sender, $filter)) {
                continue;
            }
            $ruleId = is_scalar($row['id'] ?? null) && trim((string) $row['id']) !== '' ? trim((string) $row['id']) : null;
            $record = $ruleId !== null ? $records->get($ruleId) : null;
            $rules[] = [
                'rule_id' => $ruleId,
                'action' => 'block',
                'sender' => $sender,
                'scope' => $sender === '' ? 'unknown' : (str_contains($sender, '@') ? 'address' : 'domain'),
                'active' => is_bool($row['active'] ?? null) ? $row['active'] : null,
                'comment' => is_scalar($row['comment'] ?? null) ? trim((string) $row['comment']) : '',
                'mesh_displayed_expiry' => is_scalar($row['date_expiry'] ?? null) && trim((string) $row['date_expiry']) !== '' ? trim((string) $row['date_expiry']) : null,
                'psa_created' => $record !== null,
                'psa_record_id' => $record?->id,
                'psa_state' => $record?->state,
                'expires_at' => $record !== null ? self::expiryValue($record->expires_at) : null,
                'removable_with_mesh_remove_block_rule' => $record !== null && in_array($record->state, self::OPEN_STATES, true),
            ];
        }

        return [
            'client_id' => $client->id,
            'client_name' => (string) $client->name,
            'action' => 'block',
            'rule_count' => count($rules),
            'rules' => $rules,
            'rules_of_unstated_kind_not_listed' => $unlabelled,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function blockRuleDefinitions(): array
    {
        $addProps = [
            'sender' => ['type' => 'string', 'description' => 'One email address (blocks that address) or one domain (blocks EVERY sender at that domain and its subdomains). Wildcards, lists and partial domains are refused.'],
            'confirm_domain' => ['type' => 'string', 'description' => 'Typed confirmation of the sender’s domain. REQUIRED for a whole-domain block; optional for a single address, and checked when given.'],
            'reason' => ['type' => 'string', 'description' => 'Specific operational reason for blocking this sender (a repeat sender or domain; a one-off phish that rotates addresses is not what this is for).'],
            'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket this block belongs to. The ticket reference is recorded in the PSA audit row, never in the Mesh comment.'],
            'expires_at' => ['type' => 'string', 'description' => 'Optional, same grammar as mesh_add_allow_rule: an ISO-8601 date or datetime makes the block TEMPORARY and the PSA removes it after that moment; omit it, or give "'.self::EXPIRY_NEVER.'", for a PERMANENT block. Empty, unreadable or past values are refused.'],
        ];
        $addDescription = 'Block mail from one sender (a single address, or a whole domain) in Mesh Email Security for ONE customer tenant, resolved server-side from the PSA client\'s Mesh mapping. '
            .'STAGED ONLY: every call is held as a cockpit approval proposal. A bare grant is held as `mesh_add_block_rule:staged`; an explicit `:immediate` grant is refused. Approval re-checks everything against live state and declines if anything on the card changed. '
            .'Never partner-wide, never global, never connection-level. Refused when an allow rule for an overlapping sender (the same sender, a domain that covers it, or, for a domain block, any address or subdomain it covers) is open in the PSA ledger for this client or its Mesh tenant, or is listed in Mesh for this customer, even if Mesh marks it inactive. '
            .'Of Mesh\'s rules, only those Mesh lists for this customer are checked: the PSA reads every page of Mesh\'s rule list and drops each row not tied to this customer unchecked, and partner-wide and global rules are not checked, so an allow there is not caught. '
            .'Requires reason, ticket_id, and confirm_domain for a whole-domain block.';
        $removeProps = [
            'rule_id' => ['type' => 'string', 'description' => 'The Mesh id of a block rule the PSA created for this client (see mesh_list_block_rules).'],
            'confirm_sender' => ['type' => 'string', 'description' => 'Typed confirmation of the sender this block rule holds. Must match exactly (case-insensitive).'],
            'reason' => ['type' => 'string', 'description' => 'Specific operational reason for removing this block.'],
            'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket this removal belongs to.'],
        ];
        $removeDescription = 'Remove ONE Mesh Email Security BLOCK rule that the PSA created for this client (the undo of mesh_add_block_rule). Only that rule is removed: any other rule covering the sender (another block, a domain block, a rule made in the Mesh portal) still applies, and none is checked. '
            .'STAGED ONLY: every call is held as a cockpit approval proposal. A bare grant is held as `mesh_remove_block_rule:staged`; an explicit `:immediate` grant is refused. '
            .'PSA-CREATED BLOCK RULES ONLY: a rule with no PSA block record for this client, or one Mesh holds as an allow rule, is refused. '
            .'Success is proved by re-reading the rule and requiring a 404. Requires reason, ticket_id and the sender typed back.';

        return [
            self::tool('mesh_add_block_rule', $addDescription, $addProps, ['sender', 'reason', 'ticket_id']),
            self::tool('mesh_stage_add_block_rule', 'Stage a Mesh Email Security block rule for cockpit approval. '.$addDescription, $addProps, ['sender', 'reason', 'ticket_id']),
            self::tool('mesh_remove_block_rule', $removeDescription, $removeProps, ['rule_id', 'confirm_sender', 'reason', 'ticket_id']),
            self::tool('mesh_stage_remove_block_rule', 'Stage the removal of a PSA-created Mesh block rule for cockpit approval. '.$removeDescription, $removeProps, ['rule_id', 'confirm_sender', 'reason', 'ticket_id']),
            self::tool(
                self::BLOCK_LIST_TOOL,
                'Read ONE customer tenant\'s Mesh Email Security BLOCK rules, resolved server-side from the PSA client. READ-ONLY. Every row carries action "block". '
                .'Per rule: rule_id, sender, scope (address or domain), active, comment, the expiry Mesh displays, and whether the PSA created it (psa_created, psa_record_id, psa_state, expires_at), '
                .'and whether mesh_remove_block_rule can remove it. Allow rules are not listed here (mesh_list_allow_rules lists them). A failed Mesh read is an error, never an empty list. Requires an explicit grant.',
                ['sender' => ['type' => 'string', 'description' => 'Optional filter, as on mesh_list_allow_rules: an address matches exactly; a domain matches the domain rule and its addresses.']],
                [],
            ),
        ];
    }
}
