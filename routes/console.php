<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ludexora:bootstrap-admin', function () {
    if (! $this->input->isInteractive()) {
        $this->error('Run this command from an interactive terminal.');
        return 1;
    }

    $email = trim((string) $this->ask('Administrator email'));
    if (Validator::make(['email' => $email], ['email' => 'required|email|max:255'])->fails()) {
        $this->error('Enter a valid email address.');
        return 1;
    }

    $existing = User::where('email', $email)->first();
    if ($existing) {
        if (! $existing->is_admin) {
            $this->error('This email belongs to a non-admin user.');
            return 1;
        }
        $this->info('Administrator already exists.');
        return 0;
    }

    $name = trim((string) $this->ask('Administrator name', 'Admin'));
    $password = $this->secret('New administrator password (16 or more characters)', false);
    if ($name === '' || mb_strlen($name) > 255 || ! is_string($password) || strlen($password) < 16 || strlen($password) > 72) {
        $this->error('Enter a valid name and a password of 16 to 72 bytes.');
        return 1;
    }
    if ($password !== $this->secret('Confirm administrator password', false)) {
        $this->error('Passwords do not match.');
        return 1;
    }

    $user = User::firstOrCreate(['email' => $email], [
        'name' => $name,
        'password' => $password,
        'is_admin' => true,
    ]);
    if (! $user->is_admin) {
        $this->error('This email belongs to a non-admin user.');
        return 1;
    }
    $this->info($user->wasRecentlyCreated ? 'Administrator created.' : 'Administrator already exists.');
    return 0;
})->purpose('Create an initial administrator without resetting existing accounts');
