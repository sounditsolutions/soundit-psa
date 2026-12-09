<?php

namespace App\Console\Commands;

use App\Models\SignableDocument;
use App\Models\User;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Console\Command;

/**
 * Staff entry point for S3a restore: puts a profile's lines back to the
 * before-rows of one document's billing_applied_on_sign record. Admin only:
 * --user must name an admin, who is recorded on the restore row.
 */
class SigningRestoreBilling extends Command
{
    protected $signature = 'signing:restore-billing {document : signable document id} {--user= : id of the admin doing the restore}';

    protected $description = 'Restore recurring profile lines from an apply-on-sign record (admin only)';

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
