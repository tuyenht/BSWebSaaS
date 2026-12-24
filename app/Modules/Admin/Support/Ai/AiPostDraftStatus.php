<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/** Where a draft stands (`ai_post_drafts.status`). */
enum AiPostDraftStatus: string
{
    case OutlineQueued = 'outline_queued';
    case Outlining = 'outlining';
    case Outlined = 'outlined';
    case Queued = 'queued';
    case Writing = 'writing';
    case Stopped = 'stopped';
    case Failed = 'failed';
    case Done = 'done';

    /** Whether a step waits or runs. */
    public function isActive(): bool
    {
        return $this->isRunning() || $this === self::OutlineQueued || $this === self::Queued;
    }

    /** Whether the AI is being asked right now. */
    public function isRunning(): bool
    {
        return $this === self::Outlining || $this === self::Writing;
    }

    /** @return list<self> */
    public static function active(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->isActive()));
    }
}
