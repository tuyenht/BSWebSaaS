<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Security\AccountSecurity;
use App\Modules\Identity\Security\SecurityTask;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;

/**
 * The account menu's quiet reminder (board 01, prop «secTodo»): a dot on the avatar, one row
 * «Bảo mật tài khoản» naming the next thing to do, and the account button saying so. It never
 * blocks anything: no banner, no card on the dashboard, no popup.
 *
 * The tasks come from AccountSecurity, safest first; the view shows the first one. Whether the
 * browser makes passkeys is known only in the browser, so a passkey task is listed here and the
 * menu skips it on a browser without passkeys. The dot is amber while the account leans on the
 * emailed code or runs out of recovery codes, blue when only the passkey is left.
 *
 * Nothing while staff are signed in as the member (support session): the reminder is the
 * member's, and staff cannot act on it anyway. Outside one the shell always gets the state, an empty
 * task list included, so the account page can redraw it in place after a sign-in factor changes
 * (Account `account-security-changed`).
 */
final readonly class SecurityReminder
{
    public function __construct(private AccountSecurity $security) {}

    /**
     * Null only in a support session; no task left = an empty list. $hasPasskey: whether they hold a passkey on
     * this address, from a caller that has read it already.
     *
     * @return array{warn: bool, tasks: list<array{key: string, label: string, href: string}>}|null
     */
    public function forShell(User $user, ?bool $hasPasskey = null): ?array
    {
        if (app(SupportSession::class)->active()) {
            return null;
        }

        $check = $this->security->check($user, request()->getHost(), $hasPasskey);
        $todo = $check->todo();
        if ($todo === []) {
            return ['warn' => false, 'tasks' => []];
        }

        $account = AdminPlane::route('account', ['tab' => 'security']);
        $tasks = [];
        foreach ($todo as $task) {
            $tasks[] = [
                'key' => $task->value,
                'label' => match ($task) {
                    SecurityTask::Passkey => Cast::string(__('admin.sec_todo_passkey')),
                    SecurityTask::AuthenticatorApp => Cast::string(__('admin.sec_todo_app')),
                    SecurityTask::RecoveryCodes => Cast::string(__('admin.sec_todo_codes', ['count' => $check->codesLeft])),
                },
                // the card that does it: passkeys, or two-step verification (where new codes are made)
                'href' => $account.($task === SecurityTask::Passkey ? '#ac-h-pk' : '#ac-h-tfa'),
            ];
        }

        return ['warn' => $check->warns(), 'tasks' => $tasks];
    }
}
