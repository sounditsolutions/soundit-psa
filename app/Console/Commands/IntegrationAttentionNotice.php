<?php

namespace App\Console\Commands;

use App\Services\IntegrationNotice\IntegrationNotice;
use Illuminate\Console\Command;

class IntegrationAttentionNotice extends Command
{
    protected $signature = 'integrations:attention-notice
        {--test : Send one message marked as a test on each channel, and check nothing}';

    protected $description = 'Tell the operator by mail and Teams when an integration needs attention';

    public function handle(IntegrationNotice $notice): int
    {
        if ($this->option('test')) {
            if (IntegrationNotice::isQuietHour()) {
                $this->error('Nothing was sent: it is between 23:00 and 08:00 Pacific.');

                return self::FAILURE;
            }

            $delivered = $notice->sendTest();
        } else {
            $result = $notice->check();
            $this->info('Open problems: '.(implode(', ', $result['open']) ?: 'none'));
            if ($result['quiet']) {
                $this->info('Nothing is sent between 23:00 and 08:00 Pacific.');
            }
            $delivered = $result['delivered'];
        }

        foreach ($delivered as $channel => $ok) {
            $this->line("{$channel}: ".($ok ? 'delivered' : 'not delivered'));
        }

        return in_array(false, $delivered, true) ? self::FAILURE : self::SUCCESS;
    }
}
