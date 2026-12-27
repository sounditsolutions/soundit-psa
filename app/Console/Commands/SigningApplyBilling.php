<?php

namespace App\Console\Commands;

use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\ChangeOrderDiff;
use App\Services\Signing\ProfileValues;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * An admin's re-run of billing for a final agreement or change order whose
 * billing is not applied. Before it writes anything it prints the full list of
 * changes, and it writes only with the code that list was printed with. --user is
 * typed, not authenticated; shell access is the gate, and the person named runs it.
 * With --quiet the command prints nothing, neither the list nor a refusal. Exit
 * code 1 is a refusal or an unexpected error; without the dev packages, as in
 * production, the text of such an error is printed even then. Exit code 0 is a
 * printed list, an apply, or billing that was already applied, where nothing is
 * written.
 */
class SigningApplyBilling extends Command
{
    /** Which hand edits the re-run overwrites, the values ProfileValues::of() names, and which it keeps. */
    private const OVERWRITES = 'It overwrites changes made by hand to the rate, rate bands, pricing mode and taxable setting of any line, to the quantity of a fixed line, and to the description of a line that is linked to its signed line. A line without that link must already have the signed description, or it refuses. '
        .'It keeps, and does not list, the cost override, prepaid override, position, licence types and overage settings of a line, and the quantity of a counted line.';

    protected $signature = 'signing:apply-billing {document : signable document id}
        {--user= : id of the admin running this, recorded as the actor (must be an admin)}
        {--apply-as-printed= : the code printed with the list. It is a check that the list was printed, not a secret}';

    protected $description = 'Apply a final signed document to its recurring profile. Prints every change and writes nothing until it is run again with the printed code. '
        .self::OVERWRITES;

    public function handle(BillingApplyOnSign $service): int
    {
        $user = preg_match('/^[1-9][0-9]*$/D', (string) $this->option('user')) ? User::find((int) $this->option('user')) : null;
        if (! $user || ! $user->isAdmin()) {
            return $this->refused('rerun_forbidden');
        }
        $document = preg_match('/^[1-9][0-9]*$/D', (string) $this->argument('document')) ? SignableDocument::find((int) $this->argument('document')) : null;
        if (! $document) {
            return $this->refused('document_missing');
        }
        $result = $service->rerun($document, $user);
        if ($result['status'] === 'printed') {
            $this->printPlan($result['plan']);
            $code = $this->option('apply-as-printed');
            if ($code === null) {
                $this->line('Nothing was written. To write exactly these changes, run this again with --apply-as-printed='.$result['plan']['code']);

                return self::SUCCESS;
            }
            $result = $service->rerun($document, $user, (string) $code);
        }
        if (str_starts_with($result['status'], 'refused:')) {
            return $this->refused(substr($result['status'], strlen('refused:')));
        }
        $this->info('status='.$result['status']);
        if ($result['status'] === 'replayed') {
            $this->line('Billing for this document is already applied. Nothing was written.');
        }

        return self::SUCCESS;
    }

    private function printPlan(array $plan): void
    {
        $this->line('Last billing run: '.($plan['last_run_date'] ?? 'never').'. Document sent: '.$plan['sent_date'].'.');
        if ($plan['run_since_sent']) {
            $this->line('A billing run on '.$plan['last_run_date'].' came on or after the day this document was sent ('.$plan['sent_date'].').');
        }
        $this->line('This brings every line of the recurring profile to its signed values, except what it keeps. '.self::OVERWRITES);
        if ($plan['changes'] === []) {
            $this->line('The profile already holds every signed value, so no value would change. Billing would be recorded as applied.');
        }
        foreach ($plan['changes'] as $change) {
            // Raw, so no part of a description is read as console styling. OutputFormatter::escape() misses doubled brackets.
            $this->output->writeln(self::oneLine('Line '.$change['line_id'].' "'.$change['line'].'", '.ChangeOrderDiff::staffName($change['field'])
                .': '.ProfileValues::text($change['field'], $change['was']).' -> '.ProfileValues::text($change['field'], $change['becomes'])), OutputInterface::OUTPUT_RAW);
        }
    }

    /**
     * Stored text for one printed line: each control character, Unicode format
     * character, and line or paragraph separator is printed as its code, such as
     * \u{000A}. So stored text can neither start a line of its own nor send the
     * terminal a command, and a change of only such a character can be seen. A
     * backslash in front of u{ is printed as a code too, so stored text that
     * spells a code does not print like the character. For printing only; the
     * code an admin types is not made from the printed text.
     */
    private static function oneLine(string $text): string
    {
        return preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]|\\\\(?=u\{)/u', fn (array $found): string => sprintf('\u{%04X}', mb_ord($found[0], 'UTF-8')), $text);
    }

    private function refused(string $reason): int
    {
        $this->error('status=refused reason='.$reason);
        $this->line('Nothing was written.');
        if ($reason === 'rerun_code_does_not_match') {
            $this->line('That is not the code for this document\'s list of changes as it is now. Run this again without --apply-as-printed, read the list, and use the code printed with it.');
        }

        return self::FAILURE;
    }
}
