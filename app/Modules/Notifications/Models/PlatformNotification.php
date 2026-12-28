<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * GLOBAL table (D6, no site_id, no RLS): one notice for one member of the platform's staff, shown in the
 * console's bell. Nothing in the database keeps a reader to their own rows, so the table is read only
 * through PlatformNotificationFeed and written only by PlatformNotify and the daily clean-up
 * (tests/Arch/PlatformNotificationChokepointTest.php).
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $kind
 * @property array<string, mixed> $data
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable $created_at
 */
final class PlatformNotification extends Model
{
    use HasUlidColumn;
    use ReadsAsSentence;

    public const UPDATED_AT = null;

    #[\Override]
    protected $guarded = [];

    /**
     * `starts_at` is stored as an instant and read as a day, on the console's clock.
     *
     * @return array<string, string>
     */
    protected function sentenceFacts(): array
    {
        $at = $this->data['starts_at'] ?? null;
        if (! is_string($at) || $at === '') {
            return [];
        }
        try {
            return ['starts' => app(SiteTime::class)->day(CarbonImmutable::parse($at), app()->getLocale())];
        } catch (Throwable) {
            return [];
        }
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
