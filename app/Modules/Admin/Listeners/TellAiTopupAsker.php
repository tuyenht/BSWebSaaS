<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\AiTopupDoneNotification;
use App\Modules\Billing\Events\AiTopupClosed;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Tenancy\Context\Tenancy;
use Throwable;

/**
 * Tells whoever asked for more AI words or images what came of it: the bell of the website they asked on, and
 * a mail, each as they chose (NotificationPreferences). Only while they still have a role on that website, and
 * nobody once their account is gone. The request is closed by now, so what cannot be sent is reported and
 * never answers the staff with an error; a bell that fails does not hold the mail back.
 */
final readonly class TellAiTopupAsker
{
    /** The notice's kind (NotificationKinds). */
    public const string KIND = 'system.ai_topup_done';

    public function __construct(private Tenancy $tenancy) {}

    public function handle(AiTopupClosed $event): void
    {
        try {
            $asker = $event->askerId === null ? null : User::query()->find($event->askerId);
            if (! $asker instanceof User || ! MembershipLock::holdsRoleOn($asker, $event->siteId)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);

            return;
        }

        try {
            // the staff work on the console: the notice is the website's row, written in its own context
            $this->tenancy->enter($event->siteId, static fn () => $asker->notify(new SiteNotice(self::KIND, self::facts($event->request, $event->code, $event->kind, $event->result))));
        } catch (Throwable $e) {
            report($e);
        }

        if (! $asker->hasNoAddress()) {
            (new AiTopupDoneNotification($event->siteId, $event->code, $event->kind, $event->result))->tellAfterCommit($asker);
        }
    }

    /**
     * What the notice keeps; the sentence is built when it is read, in the reader's language.
     *
     * @return array<string, string>
     */
    public static function facts(string $request, string $code, AiTopupKind $kind, string $result): array
    {
        return ['request' => $request, 'code' => $code, 'result' => $result, ...($kind === AiTopupKind::Images ? ['sentence' => 'images'] : [])];
    }
}
