<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Support\BackupEngine;

/**
 * Runs the automatic daily backup (desktop shops on Max/Pro). Invoked by the scheduler,
 * by the opportunistic once-per-day hook in EnsureDesktopDb, or manually.
 */
class DailyBackup extends Command
{
    protected $signature = 'backup:daily';
    protected $description = 'Daily DB backup to the PC (+ OneDrive cloud copy) per the shop plan policy';

    public function handle(): int
    {
        $result = BackupEngine::run();
        $this->line(json_encode($result));
        return self::SUCCESS;
    }
}
