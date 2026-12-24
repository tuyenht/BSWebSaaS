<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Notifications\Contracts\ToSiteDatabase;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * A website has used 80 % or 95 % of its plan's room. Bell and mail by each person's choice, with the
 * same sentence. The figures are kept in bytes and worded when read (NoticeWords), in the reader's
 * language. A website with no room left reads its own sentence, and the mail says uploads stop only
 * where they do ($refused).
 */
final class StorageNearLimitNotification extends Notification implements ShouldQueue, ToSiteDatabase
{
    use Queueable;
    use QueuesTenantMail;

    public const string KIND = 'system.storage_near_limit';

    public int $tries = 3;

    public function __construct(
        public readonly int $mark,
        public readonly int $usedBytes,
        public readonly int $limitBytes,
        public readonly bool $refused,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    /** A mail that failed for good is logged in the website's «Thư gần đây» (the bell's job logs nothing). */
    public function failed(Throwable $e): void
    {
        $this->recordMailFailure($e);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return [];
        }

        $channels = [];

        if (NotificationPreferences::wants($notifiable, self::KIND, 'in_app')) {
            $channels[] = SiteDatabaseChannel::class;
        }

        if (NotificationPreferences::wants($notifiable, self::KIND, 'mail')) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toSiteDatabase(object $notifiable): array
    {
        return ['kind' => self::KIND, 'data' => $this->facts()];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyTenantMailer();

        $full = $this->isFull();

        return (new MailMessage)
            ->subject(__($full ? 'notifications.mail.storage_full_subject' : 'notifications.mail.storage_near_limit_subject'))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line((new SiteNotification($this->toSiteDatabase($notifiable)))->summary())
            ->line(__('notifications.mail.storage_near_limit_keep'))
            ->lineIf($this->refused, __('notifications.mail.storage_near_limit_stop'))
            ->line(__('notifications.mail.storage_near_limit_action'));
    }

    /**
     * The figures of the sentence; `sentence` names the one to read when no room is left
     * (SiteNotification::summary()).
     *
     * @return array{sentence: 'full', limit_bytes: int}|array{mark: int, left_bytes: int, limit_bytes: int}
     */
    private function facts(): array
    {
        return $this->isFull()
            ? ['sentence' => 'full', 'limit_bytes' => $this->limitBytes]
            : ['mark' => $this->mark, 'left_bytes' => max(0, $this->limitBytes - $this->usedBytes), 'limit_bytes' => $this->limitBytes];
    }

    private function isFull(): bool
    {
        return MediaStorage::share($this->usedBytes, $this->limitBytes)['over'];
    }
}
