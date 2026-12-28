<?php

namespace App\Console\Commands;

use App\Services\Wiki\WikiMaintainService;
use App\Support\WikiBudget;
use App\Support\WikiConfig;
use Illuminate\Console\Command;

class WikiMaintainCommand extends Command
{
    protected $signature = 'wiki:maintain';

    protected $description = 'Nightly wiki maintenance: staleness, contradictions, link lint, stale-open tickets, stale-only overview regen.';

    public function handle(WikiMaintainService $service): int
    {
        if (! WikiConfig::maintenanceEnabled()) {
            $this->info('Wiki maintenance disabled — skipping.');

            return self::SUCCESS;
        }

        if (WikiBudget::dailyLimitReached()) {
            $this->warn('Daily wiki token budget already reached — sweeps run, regen will skip.');
        }

        $r = $service->run('cron');

        $this->line(sprintf(
            'maintain: %d stale · %d disputes filed · %d dead links · %d orphans · %d open-ticket flags · %d overviews regenerated · %d overviews failed',
            $r['stale']['total'],
            $r['contradictions']['filed'],
            $r['lint']['dead_links'],
            $r['lint']['orphan_pages'],
            $r['open_tickets']['flagged'],
            $r['regen']['composed'],
            $r['regen']['failed'],
        ));

        if (isset($r['regen']['stopped'])) {
            $this->error("Overview rebuild stopped for this run: {$r['regen']['stopped']}.");

            return self::FAILURE;
        }

        if (isset($r['regen']['skipped'])) {
            $this->warn('Overview rebuild did not cover every client: daily wiki token budget reached.');
        }

        return self::SUCCESS;
    }
}
