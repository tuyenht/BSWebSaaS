<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\AiTopupDoneNotification;
use App\Modules\Billing\Actions\RequestAiTopup;
use App\Modules\Billing\Events\AiTopupClosed;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Tells whoever asked for more AI words or images what came of it: the bell of the website they asked on, and
 * a mail, each as they chose (NotificationPreferences). Once they may not open «Gói & mức dùng» or no longer
 * handle the billing there (the rights AiTopupRequests asks for), or have no account, the website's people who
 * do both are told instead, by the bell alone, in a sentence that does not call the request theirs. The request is closed by now, so what cannot be sent is reported and never
 * answers the staff with an error; a bell that fails does not hold the mail back.
 */
final readonly class TellAiTopupAsker
{
    /** The notice's kind (NotificationKinds). */
    public const string KIND = 'system.ai_topup_done';

    public function handle(AiTopupClosed $event): void
    {
        // taken here, not in a constructor: under Octane a listener is built by the application that
        // booted, whose current website is never this request's
        $tenancy = app(Tenancy::class);

        try {
            $asker = $event->askerId === null ? null : User::query()->find($event->askerId);
            if ($asker instanceof User && ! $tenancy->enter($event->siteId, static fn (): bool => self::mayRead($asker, $event->siteId))) {
                $asker = null;
            }
        } catch (Throwable $e) {
            report($e);

            return;
        }

        try {
            // the staff work on the console: the notice is the website's row, written in its own context
            $tenancy->enter($event->siteId, static function () use ($asker, $event): void {
                $facts = self::facts($event->request, $event->code, $event->kind, $event->result, $asker instanceof User);
                if ($asker instanceof User) {
                    $asker->notify(new SiteNotice(self::KIND, $facts));
                } else {
                    // both rights in the one statement that finds them, not asked person by person
                    Notify::holdersOf(RequestAiTopup::PERMISSION, self::KIND, $facts, among: static function (Builder $holders): void {
                        $holders->holdingPermission(CustomerBillingPolicy::PERMISSION);
                    });
                }
            });
        } catch (Throwable $e) {
            report($e);
        }

        if ($asker instanceof User && ! $asker->hasNoAddress()) {
            (new AiTopupDoneNotification($event->siteId, $event->code, $event->kind, $event->result))->tellAfterCommit($asker);
        }
    }

    /**
     * May $asker still read the answer: a role on the website, the right to open «Gói & mức dùng», and its billing
     * (CustomerBillingPolicy). Called in the website's context. Asked of a copy: roles read here must not travel
     * with $asker into the queued mail.
     */
    public static function mayRead(User $asker, int $siteId): bool
    {
        if (! MembershipLock::holdsRoleOn($asker, $siteId)) {
            return false;
        }
        $gate = Gate::forUser($asker->withoutRelations());

        return $gate->allows(RequestAiTopup::PERMISSION) && $gate->allows('view', CustomerBilling::class);
    }

    /**
     * What the notice keeps; the sentence is built when it is read, in the reader's language. $own: the reader
     * sent the request.
     *
     * @return array<string, string>
     */
    public static function facts(string $request, string $code, AiTopupKind $kind, string $result, bool $own = true): array
    {
        $sentence = match (true) {
            $own => $kind === AiTopupKind::Images ? 'images' : null,
            default => $kind === AiTopupKind::Images ? 'website_images' : 'website',
        };

        return ['request' => $request, 'code' => $code, 'result' => $result, ...($sentence === null ? [] : ['sentence' => $sentence])];
    }
}
