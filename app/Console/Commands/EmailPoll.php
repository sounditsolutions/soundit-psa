<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\EmailService;
use App\Services\IntegrationNotice\IntegrationProbes;
use Illuminate\Console\Command;

class EmailPoll extends Command
{
    protected $signature = 'email:poll {--since= : Import emails received since this date (ISO 8601)}';

    protected $description = 'Poll the shared mailbox for new emails via Microsoft Graph API';

    public function handle(EmailService $emailService): int
    {
        $since = $this->option('since');

        $this->info('Polling mailbox for new emails...');
        if ($since) {
            $this->info("Since: {$since}");
        }

        $result = $emailService->pollMailbox($since);

        // The mailbox was read, so the poll works, whatever a single message in it did.
        // graph_last_poll_at cannot say this: it is a message time, not a poll time.
        $unread = array_filter($result->errorMessages, fn (string $error): bool => str_starts_with($error, 'Graph API error:')
            || str_starts_with($error, 'No mailbox configured'));
        if ($unread === []) {
            Setting::setValue(IntegrationProbes::MAIL_POLL_OK_AT, now()->toIso8601String());
        }

        $this->info("Result: {$result->summary()}");

        if ($result->errors > 0) {
            foreach ($result->errorMessages as $error) {
                $this->error("  - {$error}");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
