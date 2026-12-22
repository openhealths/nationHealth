<?php

declare(strict_types=1);

namespace App\Console;

use App\Jobs\ConfigurationMetadataSync;
use App\Jobs\UpdateDictionaryCache;
use App\Jobs\UpdateICD10TableJob;
use App\Jobs\VaccineLotSync;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\DiagnoseGroupDictionary;
use App\Services\Dictionary\Dictionaries\ForbiddenGroupDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->job(new UpdateICD10TableJob())->daily();

        // Cached dictionaries that need no user token are refreshed daily instead of waiting for a visitor
        foreach ([
            BasicDictionary::KEY,
            MedicalProgramDictionary::KEY,
            ServiceDictionary::KEY,
            DiagnoseGroupDictionary::KEY,
            ForbiddenGroupDictionary::KEY,
        ] as $dictionaryKey) {
            $schedule->job(new UpdateDictionaryCache($dictionaryKey))->daily();
        }

        $schedule->job(new ConfigurationMetadataSync())->twiceDaily()->withoutOverlapping();
        $schedule->job(new VaccineLotSync())->hourly()->withoutOverlapping();
        // Prune old queue batches older than a week
        $schedule->command('queue:prune-batches --hours=168')->daily();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
