<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Operator tool: give a sign-in address again to an account that was left without one when it was
 * taken back after an email change (EmailChangeReversals), once support knows who asks.
 *
 *   account:give-address old@example.com person@example.com --by="Nguyễn Văn A" --reason="Đã đối chiếu giấy tờ"
 *
 * It runs on the server and needs nobody signed in, so it also serves when the account is the only
 * one that could open the console. That is why --by takes any name: a staff account's address is
 * recorded as that account, anything else as the text typed.
 *
 * The account is named by its code (ulid) or by an address it had around the change; one that cannot
 * be found this way is picked from the list the command prints. It asks before changing anything (--yes
 * skips the question) and refuses an account that has an address and an address another account holds.
 */
final class GiveAccountAddress extends Command
{
    private const int TEXT_MAX = 250;

    private const int LISTED = 20;

    #[\Override]
    protected $signature = 'account:give-address
        {account : The account: its code (ulid) or an address it had before it lost it}
        {email : The address it signs in with from now on}
        {--by= : Who runs this: your staff account email, or your name (required, recorded)}
        {--reason= : How you know who asks (required, written to the audit log)}
        {--yes : Do not ask before changing}';

    #[\Override]
    protected $description = 'Give a sign-in address to an account that was left without one (reason required, audited).';

    public function handle(EmailChangeReversals $reversals): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $by = trim((string) $this->option('by'));
        $reason = trim((string) $this->option('reason'));

        foreach (['by' => $by, 'reason' => $reason] as $option => $text) {
            if ($text === '' || mb_strlen($text) > self::TEXT_MAX) {
                $this->error("Fill in --{$option}=\"…\" (at most ".self::TEXT_MAX.' characters): it goes to the audit log.');

                return self::FAILURE;
            }
        }
        if (validator(['email' => $email], ['email' => 'required|email|max:255'])->fails() || User::isUnreachable($email)) {
            $this->error("'{$email}' is not an address mail can reach.");

            return self::FAILURE;
        }

        $found = $this->accounts(trim((string) $this->argument('account')));
        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'No account without an address matches that.' : 'More than one account matches that. Name it by its code.');
            $this->list($found);

            return self::FAILURE;
        }
        $account = $found->firstOrFail();

        if (User::query()->where('email', $email)->exists()) {
            return $this->inUse($email);
        }

        $this->table(['', ''], [
            ['Account', $account->name.' ('.$account->ulid.')'],
            ['New sign-in address', $email],
            ['Platform staff', $this->isStaff($account) ? 'yes: opens every website' : 'no'],
            ['Reason', $reason],
        ]);
        if (! $this->option('yes') && ! $this->confirm("Give this account the address {$email}?", false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        $operator = User::query()->where('email', $by)->first();
        $operator = $operator instanceof User && $this->isStaff($operator) ? $operator : null;
        $outcome = $reversals->giveAddress($account, $email, [
            'actor_id' => $operator?->id,
            'actor_label' => $operator->email ?? $by,
            'auditable_type' => $account::class,
            'auditable_id' => $account->id,
            'meta' => ['email' => $email, 'reason' => $reason, 'via' => 'console'],
        ]);

        if ($outcome === EmailChangeReversals::IN_USE) {
            return $this->inUse($email);
        }
        if ($outcome === EmailChangeReversals::HAS_ADDRESS) {
            $this->error('The account got an address meanwhile. Nothing changed.');

            return self::FAILURE;
        }

        $this->info("The account signs in with {$email} from now on. It is in the audit log.");
        $this->line('Tell the person to open the sign-in page and set a new password with «Quên mật khẩu».');

        return self::SUCCESS;
    }

    /**
     * The accounts without an address that $named stands for.
     *
     * @return Collection<int, User>
     */
    private function accounts(string $named): Collection
    {
        return User::query()->withoutAddress()
            ->where(static fn (Builder $account): Builder => $account
                ->whereRaw('lower(ulid) = ?', [Str::lower($named)])
                ->orWhere('email', $named)
                ->orWhereIn('id', EmailChangeReversal::query()->select('user_id')
                    ->where(static fn (Builder $change): Builder => $change->where('old_email', $named)->orWhere('new_email', $named))))
            ->orderBy('id')
            ->limit(self::LISTED)
            ->get();
    }

    /** @param  Collection<int, User>  $found the accounts to choose from; every one without an address when none was found */
    private function list(Collection $found): void
    {
        $accounts = $found->isEmpty()
            ? User::query()->withoutAddress()->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LISTED)->get()
            : $found;
        if ($accounts->isNotEmpty()) {
            $this->line('Accounts without an address (at most '.self::LISTED.'):');
            $this->table(['Code', 'Name', 'Last changed'], $accounts->map(static fn (User $user): array => [$user->ulid, $user->name, (string) $user->updated_at])->all());
        }
    }

    private function isStaff(User $user): bool
    {
        return app(PlatformAccess::class)->hasAnyPlatformRole($user, PermissionRegistry::platformRoleNames());
    }

    private function inUse(string $email): int
    {
        $this->error("Another account signs in with '{$email}'. Nothing changed: ask for another address.");

        return self::FAILURE;
    }
}
