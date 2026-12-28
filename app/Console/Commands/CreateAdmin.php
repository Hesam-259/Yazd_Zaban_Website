<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateAdmin extends Command
{
    protected $signature = 'admin:create {phone : Mobile number in 09xxxxxxxxx format} {--name= : Administrator name} {--force : Update the role to admin if the phone already exists}';

    protected $description = 'Create the first administrator account securely (phone + OTP login, no default password)';

    public function handle(): int
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $this->argument('phone'));
        if (! preg_match('/^09\d{9}$/', $phone)) {
            $this->error('Phone must be in 09xxxxxxxxx format.');

            return self::FAILURE;
        }

        $existing = User::query()->where('phone', $phone)->first();
        if ($existing) {
            if ($existing->role === 'admin' && $existing->is_active) {
                $this->info('This phone is already an active administrator.');

                return self::SUCCESS;
            }
            if (! $this->option('force')) {
                $this->error('A user with this phone exists but is not an active administrator. Use --force to promote it.');

                return self::FAILURE;
            }
            $existing->update(['role' => 'admin', 'is_active' => true]);
            $this->info('Promoted the existing account to administrator.');

            return self::SUCCESS;
        }

        User::create([
            'name' => $this->option('name') ?: 'Administrator',
            'phone' => $phone,
            'role' => 'admin',
            'locale' => 'fa',
            'theme' => 'system',
            'is_active' => true,
            'referral_code' => Str::upper(Str::random(8)),
        ]);
        $this->info('Administrator created. Log in with this phone number and the OTP sent by SMS.');

        return self::SUCCESS;
    }
}
