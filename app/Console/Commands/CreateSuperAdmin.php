<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/** Creates the platform Super Admin. Credentials come from the operator, never from committed defaults. */
final class CreateSuperAdmin extends Command
{
    protected $signature = 'bikrify:create-super-admin {--email=} {--name=Platform Admin}';
    protected $description = 'Create a Bikrify platform Super Admin (tenant_id NULL).';

    public function handle(): int
    {
        $email = $this->option('email') ?: $this->ask('Super Admin email');
        if (User::where('email', $email)->exists()) {
            $this->error('A user with this email already exists.');
            return self::FAILURE;
        }
        $password = $this->secret('Password (min 12 characters)');
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');
            return self::FAILURE;
        }
        User::create([
            'name' => $this->option('name'), 'email' => $email,
            'password' => Hash::make($password), 'tenant_id' => null,
            'is_platform_admin' => true, 'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->info("Super Admin created: {$email}");
        return self::SUCCESS;
    }
}
