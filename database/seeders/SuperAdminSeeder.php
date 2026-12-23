<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Creates only the Super Admin, from the environment. Safe for every environment and safe to run again. */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        ['email' => $email, 'name' => $name, 'password' => $password] = config('nexis.superadmin');
        $email = strtolower(trim((string) $email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Set SUPERADMIN_EMAIL to a real address: sign-in emails a one-time code to it.');
        }

        if ($existing = User::where('email', $email)->first()) {
            // Never promote another account or overwrite a password.
            if ($existing->role !== 'super_admin') {
                throw new RuntimeException("$email already belongs to a {$existing->role} account.");
            }
            $this->command?->info("Super Admin $email already exists. Nothing changed.");

            return;
        }

        if (strlen((string) $password) < 12) {
            throw new RuntimeException('Set SUPERADMIN_PASSWORD (min 12 characters).');
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->role = 'super_admin';
        $user->email_verified_at = now();
        $user->save();

        $this->command?->info("Super Admin $email created.");
    }
}
