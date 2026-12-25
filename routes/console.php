<?php

declare(strict_types=1);

use App\Services\PostgresSequences;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Synchronize PostgreSQL sequences with the current maximum ID values in their respective tables
Artisan::command('db:sync-sequences {--dry-run}', function (PostgresSequences $sequences) {
    $dryRun = $this->option('dry-run');
    ['changes' => $changes, 'cached' => $cached] = $sequences->sync($dryRun);

    foreach ($changes as $table => $max) {
        $this->line("$table: max(id) = $max");
    }

    $this->info(($dryRun ? 'Stale sequences: ' : 'Updated sequences: ') . count($changes));

    foreach ($cached as $sequence => $size) {
        $this->warn("Skipped $sequence (CACHE $size)");
    }

    if ($cached !== []) {
        $this->error('Maintenance required: pause writes and reconnect all sessions using these sequences '
            . 'to clear cached IDs. Set CACHE 1 before rerunning synchronization.');

        return 1;
    }

    return 0;
})->purpose('Advance stale PostgreSQL ID sequences after a data import');

Artisan::command('first-run', function () {
    if (app()->isLocal() && (blank(config('ehealth.test.client_id')) || blank(config('ehealth.test.client_secret')))) {
        throw new RuntimeException('Test eHealth client ID and secret must be configured before first-run.');
    }

    if ($this->call('install', ['--clear' => true, '--wipe' => true, '--key' => true]) !== 0) {
        throw new RuntimeException('Installation failed; database seeding was skipped.');
    }

    if ($this->call('db:seed', ['--class' => 'DatabaseSeeder']) !== 0) {
        throw new RuntimeException('Database seeding failed.');
    }
})->purpose('Completes the first run of the application');
