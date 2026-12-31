<?php

namespace App\Jobs;

use App\Enums\TechnicianRunState;
use App\Models\TacticalScript;
use App\Models\TechnicianRun;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\Actions\RunScriptAction;
use App\Services\Tactical\Actions\VisibleCodes;
use App\Services\Technician\Notify\OperatorNotifier;
use App\Support\StagedActionLabels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tell the operator an action is waiting for them (Tier-1, psa-2f0bg).
 *
 * Dispatched by TechnicianRunObserver on the transition into AwaitingApproval, with
 * ->afterCommit() — so this never runs inside the staging transaction and never runs
 * at all for a stage that rolls back (CO-21).
 *
 * THE CONTENT BAR IS THE POINT. This email must be DECIDE-FROM-LOCKSCREEN. "A staged
 * action awaits — tap to view" merely moves the friction: the operator still has to
 * open the cockpit, which is the owner-dependency this exists to remove. So the body
 * carries the client, the ticket, the action type, and the ACTUAL proposed content.
 * The cockpit link is the fallback for the full view, not the decision surface.
 *
 * A held script run is the exception: this text goes to Teams and to email, so it names
 * the script and does not print the arguments; they are on the cockpit card. It says whether
 * there are any, or nothing about them when the stored run has no readable arguments field.
 * The agent's reason goes through the hiding rules for script arguments. What those rules do
 * not recognise is sent as written, also when it repeats an argument. When they throw, the
 * notice says that the reason could not be shown.
 *
 * A held command is sent from its stored text, in code spans. When that text does not have the
 * form with marked lines, the notice says that the command could not be shown. The email keeps
 * the lines and their marks. Teams gets the lines without those marks, on one line and with the
 * line breaks as codes: it reads the text as Markdown, where a single line break need not start
 * a new line.
 *
 * WHAT IT MUST NEVER CARRY: a credential. proposed_meta holds the encrypted execution
 * payload, so this deliberately projects named fields rather than dumping meta — and a
 * test asserts a staged password reset's notification contains no payload blob. A
 * staged reset has no password yet (one is minted only on approval, and surfaces only
 * in the cockpit), and this notification must never become the thing that leaks one.
 */
class NotifyStagedActionAwaitingApproval implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(public readonly int $runId) {}

    public function handle(OperatorNotifier $notifier): void
    {
        $run = TechnicianRun::with(['ticket.client'])->find($this->runId);

        // The job runs LATER, on a worker, so the run may have moved on since it was
        // staged. Two ways it can be gone, both a no-op rather than a failure — a stale
        // notification is worse than none:
        //   - deleted entirely (null), or
        //   - approved / denied / superseded, i.e. no longer AwaitingApproval.
        // The second was the arch+security REVISE (psa-xm8c2 / psa-3pq0f): emailing the
        // proposed content of an action that has ALREADY been decided both misinforms
        // the operator and leaks content for an action that never happened. Re-check the
        // persisted state here — it is the source of truth for the approval wait.
        if ($run === null || ! $this->isAwaitingApproval($run)) {
            return;
        }

        $ticket = $run->ticket;
        $client = $ticket?->client;
        $clientName = $client?->name ?? 'Unknown client';
        $subjectLine = $ticket?->subject ?? '(no subject)';
        $actionLabel = StagedActionLabels::humanLabel($run->action_type);

        // In the notice of a held command only the lines of the command carry the mark.
        $beside = fn (?string $text): ?string => $text !== null && $this->isCommandRun($run) ? RunCommandAction::withoutLineMark($this->withoutEntities($text)) : $text;

        $subject = $beside("{$actionLabel} approval: {$clientName} ticket #{$run->ticket_id}");

        $body = fn (string $does): string => implode("\n", array_filter([
            $beside("{$clientName} — ticket #{$run->ticket_id}: {$subjectLine}"),
            "Awaiting your approval: {$actionLabel}",
            '',
            'What it will do:',
            $does,
            '',
            $beside($this->reasonLine($run)),
            '',
            'Approve or deny: '.rtrim(config('app.url'), '/').'/cockpit',
        ], fn (?string $line) => $line !== null));

        if ($this->isCommandRun($run)) {
            $notifier->notify($subject, $body($this->commandText($run, oneLine: false)), $body($this->commandText($run, oneLine: true)));

            return;
        }

        $notifier->notify($subject, $body($this->whatItWillDo($run)));
    }

    private function isAwaitingApproval(TechnicianRun $run): bool
    {
        $state = $run->state;

        return $state instanceof TechnicianRunState
            ? $state === TechnicianRunState::AwaitingApproval
            : $state === TechnicianRunState::AwaitingApproval->value;
    }

    private function isScriptRun(TechnicianRun $run): bool
    {
        return $run->action_type === 'tactical_stage_script';
    }

    private function isCommandRun(TechnicianRun $run): bool
    {
        return $run->action_type === 'tactical_stage_command';
    }

    /**
     * The stored text of a held command without its reason. Both channels read Markdown, so
     * the command stands in code spans. A stored text that the pattern does not match is not sent.
     */
    private function commandText(TechnicianRun $run, bool $oneLine): string
    {
        $mark = RunCommandAction::LINE_MARK;
        if (preg_match("~\\A([^\n]*: \\[[a-z]+\\] [0-9]+ lines?)(?: \\(([^\n]*)\\))?\n((?:{$mark} [^\n]*+\n)++)Reason: ~", (string) $run->proposed_content, $found) !== 1) {
            return 'Run command: the command could not be shown';
        }
        $lines = array_map(fn (string $line): string => substr($line, strlen($mark.' ')), explode("\n", rtrim($found[3], "\n")));

        // A code span on the same line would end at a backtick, and a tag could start a new line.
        $asText = fn (string $text): string => strtr($this->withoutEntities($text), ['`' => '\u{60}', '<' => '\u{3C}']);
        $head = $asText($found[1]);
        $command = $oneLine
            ? ': `'.$asText(implode('\n', $lines)).'`'
            : "\n\n".implode("\n", array_map(fn (string $line): string => "> {$mark} ".$this->codeSpan($line), $lines));

        $words = array_filter([$found[2]]);
        if (! str_contains($found[2], VisibleCodes::SHOWN) && ($head !== $found[1] || ($oneLine && str_contains($command, '\\')))) {
            $words[] = VisibleCodes::SHOWN;
        }

        return $head.($words !== [] ? ' ('.implode('; ', $words).')' : '').$command;
    }

    /**
     * The & as its code when a # stands behind it, or a run of letters and digits that ends
     * in a ;. Otherwise a reader could be shown the character that an HTML entity names. In
     * raw HTML the ; behind a number can be missing, so the # alone is enough. The whole run
     * is looked at, not whether it is a known name: the & of &notit; is coded too. When no ;
     * stands right behind the run, the & is left as it is. HTML knows some names without a ;,
     * but none of them names the mark.
     */
    private function withoutEntities(string $text): string
    {
        return (string) preg_replace('~&(?=#|[A-Za-z0-9]+;)~', '\u{26}', $text);
    }

    /** Its delimiter is one backtick longer than the longest row of backticks in the text. An empty text gets no code span. */
    private function codeSpan(string $text): string
    {
        if ($text === '') {
            return '';
        }
        preg_match_all('~`+~', $text, $rows);
        $delimiter = str_repeat('`', max([0, ...array_map('strlen', $rows[0])]) + 1);

        return "{$delimiter} {$text} {$delimiter}";
    }

    private function whatItWillDo(TechnicianRun $run): string
    {
        if (! $this->isScriptRun($run)) {
            return trim((string) $run->proposed_content) !== '' ? trim((string) $run->proposed_content) : '(no proposed content recorded)';
        }

        // Not proposed_content: that holds the arguments and the reason as written. The script's name is read now, so it can be newer than the one on the card.
        $meta = is_array($run->proposed_meta) ? $run->proposed_meta : [];
        $params = is_array($meta['redacted_params'] ?? null) ? $meta['redacted_params'] : [];
        $name = TacticalScript::query()->where('tactical_script_id', $params['tactical_script_id'] ?? null)->value('name');
        $redactor = app(ActionRedactor::class);
        $hostname = trim((string) ($meta['asset_hostname'] ?? ''));

        return ($hostname !== '' ? $redactor->redactString('Run script on '.$hostname) : 'Run script')
            .': '.(new RunScriptAction($redactor, $name))->summaryWithoutArguments($params);
    }

    /**
     * The stage-time `reason` is what the agent recorded as the ask. This job does NOT
     * summarise or rewrite it (no AI step); making that first line decision-grade is the
     * agent's job, not the notifier's. For a held script run it goes through the hiding
     * rules for script arguments, because the reason can repeat one.
     */
    private function reasonLine(TechnicianRun $run): ?string
    {
        $meta = is_array($run->proposed_meta) ? $run->proposed_meta : [];
        $reasons = $meta['reasons'] ?? null;

        if (! is_array($reasons) || $reasons === []) {
            return null;
        }

        $first = $reasons[0] ?? null;

        if (! is_string($first) || trim($first) === '') {
            return null;
        }

        return 'Why: '.($this->isScriptRun($run) ? $this->hidden(trim($first)) : trim($first));
    }

    private function hidden(string $reason): string
    {
        try {
            return app(ActionRedactor::class)->redactParams(['args' => $reason])['args'];
        } catch (\Throwable) {
            return 'the reason could not be shown';
        }
    }
}
