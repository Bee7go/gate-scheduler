<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateUser extends Command
{
    protected $signature = 'app:create-user
                            {name : Display name for the account}
                            {email : Login email, must be unique}
                            {--password= : Password; a strong one is generated when omitted}';

    protected $description = 'Create a user account (for servers where self-registration is disabled)';

    public function handle(): int
    {
        $email = strtolower((string) $this->argument('email'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("[$email] is not a valid email address.");

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("A user with the email [$email] already exists.");

            return self::FAILURE;
        }

        $password = $this->option('password') ?: Str::password(20);

        User::create([
            'name' => $this->argument('name'),
            'email' => $email,
            'password' => $password, // Hashed by the model's cast.
        ]);

        $this->info("User [$email] created.");

        if (! $this->option('password')) {
            $this->line('Generated password (shown once, not stored in plain text):');
            $this->line($password);
        }

        return self::SUCCESS;
    }
}
