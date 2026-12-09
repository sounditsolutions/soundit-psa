<?php

namespace App\Console\Commands;

use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Console\Command;

/**
 * Staff entry point for S3a restore: puts a profile's lines back to the
 * before-rows of one document's billing_applied_on_sign record. --user names
 * the admin recorded as the actor on the restore row; it must be an admin's
 * id, but it is typed, not authenticated. Shell access is the gate.
 */
class SigningRestoreBilling extends Command
{
    protected $signature = 'signing:restore-billing {document : signable document id} {--user= : id of the admin recorded as the actor (must be an admin)}';

    protected $description = 'Restore recurring profile lines from an apply-on-sign record. --user names the admin recorded as actor; shell access is the gate';

    public function handle(BillingApplyOnSign $service): int
    {
        $user = preg_match('/^[1-9][0-9]*$/D', (string) $this->option('user')) ? User::find((int) $this->option('user')) : null;
        if (! $user || ! $user->isAdmin()) {
            $this->error('status=refused reason=restore_forbidden');

            return self::FAILURE;
        }
        $document = preg_match('/^[1-9][0-9]*$/D', (string) $this->argument('document')) ? SignableDocument::find((int) $this->argument('document')) : null;
        if (! $document) {
            $this->error('status=refused reason=document_missing');

            return self::FAILURE;
        }
        $result = $service->restore($document, $user);
        if ($result !== 'restored') {
            $this->error('status=refused reason='.substr($result, strlen('refused:')));
            if (in_array($result, ['refused:restore_line_gone', 'refused:restore_line_changed'], true)) {
                $this->line('The profile changed after the apply. The before-rows are in the billing_applied_on_sign record on this contract; put them back by hand.');
            }

            return self::FAILURE;
        }
        $this->info('status=restored');

        return self::SUCCESS;
    }
}
