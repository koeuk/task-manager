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
        $email = env('ADMIN_EMAIL') ?: 'admin@example.com';
        $password = env('ADMIN_PASSWORD');

        if (User::where('email', $email)->exists()) {
            return;
        }

        if (! $password && app()->isProduction()) {
            throw new RuntimeException('Set ADMIN_PASSWORD before seeding the admin in production.');
        }

        User::factory()->create([
            'name' => 'Admin',
            'email' => $email,
            'password' => Hash::make($password ?: 'password123'),
            'role' => 'admin',
        ]);
    }
}
