<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('pixelforge:sync')->everyMinute()->withoutOverlapping();

Artisan::command('app:make-admin {email}', function (string $email) {
    $updated = User::query()->where('email', $email)->update(['is_admin' => true]);

    $updated ? $this->info("{$email} can now open /admin/report.") : $this->error("No user with email {$email}.");
})->purpose('Give a user access to the admin report');
