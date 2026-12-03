<?php

use App\Console\Commands\DatabaseQueueWorkCommand;
use App\Console\Commands\ReleaseInstallCommand;
use App\Console\Commands\SendNotificationsCommand;
use App\Services\Database\DatabaseQueue;
use App\Services\Release\ReleaseInstallState;
use App\Utils\Date\DateHelper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;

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

Artisan::command('fz:hash', function (): void {
    $this->line(Hash::make($this->secret('Password to be hashed')));
})->purpose('Make password hash');

Schedule::command(SendNotificationsCommand::SIGNATURE)->everyMinute();

if (Config::get('app.db.dump_at')) {
    Schedule::call(DatabaseQueue::pushNightlyDump(...))
        ->name('nightly database dump')
        ->timezone(DateHelper::getUserTimezone())
        ->dailyAt(Config::string('app.db.dump_at'));
}

// The worker of the dumps and restores, started only when there is something to do. After the nightly dump,
// so that it starts the same minute.
Schedule::command(DatabaseQueueWorkCommand::SIGNATURE)
    ->everyMinute()
    ->when(DatabaseQueue::hasJobs(...))
    ->runInBackground();

// The install of a release asked for in the app, which cannot do it itself, see ReleaseInstallState.
Schedule::command(ReleaseInstallCommand::SIGNATURE . ' --requested')
    ->everyMinute()
    ->when(ReleaseInstallState::isRequested(...))
    ->runInBackground();
