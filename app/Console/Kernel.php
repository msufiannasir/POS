<?php

namespace App\Console;

use Illuminate\Support\Facades\Cookie;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Http\Controllers\BaseController;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
        'App\Console\Commands\DatabaseBackUp',
        'App\Console\Commands\OfflineReplay',
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
       
        $schedule->command('database:backup');

        // Retention: delete credit proof attachments older than 30 days (row + file). Fires only
        // when the scheduler/cron is running; Credit History also purges opportunistically once/day
        // because the Hostinger cron is currently empty.
        $schedule->command('credit:purge-proofs')->daily();

        // Drain the offline spool into the live DB every minute (no-op when empty / DB down).
        // Requires the Laravel scheduler to be running; login also triggers a replay.
        $schedule->command('offline:replay')->everyMinute()->withoutOverlapping();

        // DESKTOP installs only: push locally-captured sales/ops up to the cloud every
        // minute. sync:push itself does a cheap connectivity probe and exits quietly when
        // the cloud is unreachable, so this is also the "connectivity regained" trigger —
        // the first minute the shop is back online, the backlog drains. No-op on the cloud.
        if (config('sync.role') === 'desktop') {
            // MULTI-SITE: push EVERY installed site every minute (sync:all loops each site's
            // own DB + token, not just the active one). Push-only here so the frequent run is
            // cheap; master data is pulled for all sites every 5 minutes.
            $schedule->command('sync:all --no-pull')->everyMinute()->withoutOverlapping()->runInBackground();
            $schedule->command('sync:all')->everyFiveMinutes()->withoutOverlapping()->runInBackground();
        }

    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
