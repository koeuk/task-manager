<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The admin account. Set ADMIN_EMAIL / ADMIN_PASSWORD in .env to choose the login.
 *
 * Safe to run repeatedly: an existing account with that email is left untouched.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('services.admin.email') ?: 'admin@example.com';
        $password = config('services.admin.password');

        if (User::where('email', $email)->exists()) {
            return;
        }

        if (! $password && app()->isProduction()) {
            throw new RuntimeException('Set ADMIN_PASSWORD before seeding the admin in production.');
        }

        User::create([
            // No factory: faker may not be installed in production.
            'name' => 'Admin',
            'email' => $email,
            'password' => Hash::make($password ?: 'password123'),
            'role' => 'admin',
        ]);
    }
}
