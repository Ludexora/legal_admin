<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');
        if (! $email || ! $password) {
            if (app()->environment('production')) {
                throw new \RuntimeException('ADMIN_EMAIL and ADMIN_PASSWORD are required before seeding production.');
            }
            $this->command?->warn('Skipping admin user: ADMIN_EMAIL or ADMIN_PASSWORD is not set.');
            return;
        }
        User::firstOrCreate(
            ['email' => $email],
            [
                'name'     => env('ADMIN_NAME', 'Admin'),
                'password' => $password,
                'is_admin' => true,
            ]
        );
    }
}
