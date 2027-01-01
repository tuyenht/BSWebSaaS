<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Console;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Support\NewPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Genesis: create (or promote) the first Bảo Sơn operator as a platform super_admin.
 * The password is typed into the operator's terminal (secret prompt) — never passed
 * as an argument or pasted into a chat — and held to the rule of every new password. An account of a website or a customer is refused:
 * nobody is on the platform's staff and on websites at once (PlatformStaffRoster). Someone who
 * is a super_admin already stays one.
 */
final class BootstrapSuperAdmin extends Command
{
    #[\Override]
    protected $signature = 'rbac:bootstrap-super-admin {--email=} {--name=}';

    #[\Override]
    protected $description = 'Create or promote a platform super_admin operator.';

    public function handle(PlatformStaffRoster $roster): int
    {
        $this->call('rbac:sync');

        $email = $this->resolveInput('email', 'Operator email');
        $name = $this->resolveInput('name', 'Operator name', 'Operator');
        $password = null;

        if (User::query()->where('email', $email)->exists()) {
            $this->info("Operator {$email} already exists — promoting.");
        } else {
            $secret = $this->secret('Password');
            $password = is_string($secret) ? $secret : '';
            $confirm = $this->secret('Confirm password');
            if ($password === '' || $password !== (is_string($confirm) ? $confirm : '')) {
                $this->error('Passwords are empty or do not match.');

                return self::FAILURE;
            }
            $refusal = NewPassword::refusal($password);
            if ($refusal !== null) {
                $this->error($refusal);

                return self::FAILURE;
            }
        }

        // under the staff lock and the person's, like every change to the staff
        $granted = $roster->alone(function () use ($roster, $email, $name, $password): bool {
            $user = $password === null
                ? User::query()->where('email', $email)->firstOrFail()
                : User::query()->firstWhere('email', $email) ?? $this->create($name, $email, $password);

            return $roster->makeAdministrator($user);
        });
        if (! $granted) {
            $this->error("{$email} belongs to a website or a customer, and staff sign in on the console only: nothing changed. Use another email for the operator.");

            return self::FAILURE;
        }

        $this->info('Granted super_admin (platform scope).');

        return self::SUCCESS;
    }

    private function create(string $name, string $email, #[SensitiveParameter] string $password): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ])->save();
        $this->info("Created operator {$email}.");

        return $user;
    }

    private function resolveInput(string $option, string $question, ?string $default = null): string
    {
        $value = $this->option($option);
        if (is_string($value) && $value !== '') {
            return $value;
        }

        $answer = $this->ask($question, $default);

        return is_string($answer) ? $answer : (string) $default;
    }
}
