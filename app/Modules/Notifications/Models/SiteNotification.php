<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Modules\Notifications\Contracts\NoticeWording;
use App\Modules\Notifications\Support\NotificationSearchText;
use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One in-app notification for one person on one site. `data` holds the facts; summary() turns
 * them into the sentence in the current (reader's) language.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int $user_id
 * @property string $kind
 * @property array<string, mixed> $data
 * @property string|null $search_text the facts folded for the Notifications page's search (NotificationSearchText; null = not filled yet)
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable $created_at
 */
class SiteNotification extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    public const UPDATED_AT = null;

    #[\Override]
    protected $guarded = [];

    /**
     * search_text follows data: written with the notice and rewritten whenever its data changes
     * (a customer's details cleared, for one), so the search never finds what the notice no longer says.
     */
    #[\Override]
    protected static function booted(): void
    {
        static::saving(function (SiteNotification $notification): void {
            if (! $notification->exists || $notification->isDirty('data')) {
                $notification->search_text = NotificationSearchText::for($notification->data);
            }
        });
    }

    /** The sentence the reader sees, e.g. "Anh Nam giao bài «Bàn giao dây chuyền» cho bạn". */
    public function summary(): string
    {
        $placeholders = [];
        foreach ($this->data as $key => $value) {
            if (is_scalar($value)) {
                $placeholders[$key] = (string) $value;
            }
        }

        // facts stored as codes (a role, a screen) are worded now, in the reader's language
        $placeholders = [...$placeholders, ...app(NoticeWording::class)->words($this->data)];

        // a storage notice stored without its figures still reads as a sentence: the first mark, no amount
        if ($this->kind === 'system.storage_near_limit') {
            $placeholders += ['mark' => '80', 'left' => '—', 'limit' => '—'];
        }

        // A notice about a pending change to a subject (rather than the subject itself) reads its
        // own sentence: "a change to «…»", since the subject stays as it was until approved. A
        // kind with several sentences (a domain failing, lost, back…) names the one it reads.
        $sentence = $this->data['sentence'] ?? null;
        $key = 'notifications.'.$this->kind.match (true) {
            is_string($sentence) && $sentence !== '' => '.'.$sentence,
            ($this->data['change'] ?? false) === true => '.change',
            default => '',
        };
        $line = __($key, $placeholders);

        return is_string($line) ? $line : $key;
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
