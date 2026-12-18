<?php

use App\Jobs\Maintenance\CheckAzureCertificateJob;
use App\Jobs\Maintenance\CheckSslCertificateJob;
use App\Jobs\Maintenance\CleanImageFoldersJob;
use App\Jobs\Maintenance\GarbageCollectionJob;
use App\Jobs\Maintenance\NightlyBackupJob;
use Illuminate\Support\Facades\Schedule;

/*
|-------------------------------------------------------------------------------
| Maintenance commands run throughout the day
|-------------------------------------------------------------------------------
*/

Schedule::command('telescope:prune')->daily();
Schedule::command('horizon:snapshot')->everyFifteenMinutes();
Schedule::command('auth:clear-resets')->everyFifteenMinutes();
Schedule::command('auth:clear-validation-codes')->everyFifteenMinutes();
Schedule::command('certificates:check-expiration')->daily()->withoutOverlapping();
Schedule::command('certificates:plan-renewals')->daily()->withoutOverlapping();
Schedule::command('certificates:start-renewals')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('certificates:remind-dns-renewals')->daily()->withoutOverlapping();
Schedule::command('certificates:process-http-renewals')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('certificates:reconcile-deployments')->everyFiveMinutes()->withoutOverlapping();

/*
|-------------------------------------------------------------------------------
| Daily Maintenance Jobs
|-------------------------------------------------------------------------------
*/
// Schedule::job(new CheckSslCertificateJob)->daily();
// Schedule::job(new CheckAzureCertificateJob)->daily();
// Schedule::job(new NightlyBackupJob)->daily();
// Schedule::job(new GarbageCollectionJob)->daily();

/*
|-------------------------------------------------------------------------------
| Weekly or Monthly Maintenance Jobs
|-------------------------------------------------------------------------------
*/
// Schedule::job(new CleanImageFoldersJob)->monthly();
