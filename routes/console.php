<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// The lock expires after 5 minutes: if a run is killed (e.g. on deploy), the next
// runs aren't blocked for the default 24 hours.
Schedule::command('pixelforge:sync')->everyMinute()->withoutOverlapping(5);

Artisan::command('app:make-admin {email}', function (string $email) {
    $updated = User::query()->where('email', $email)->update(['is_admin' => true]);

    $updated ? $this->info("{$email} can now open /admin/report.") : $this->error("No user with email {$email}.");
})->purpose('Give a user access to the admin report');
