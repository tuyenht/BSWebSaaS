<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Services\SiteCounters;

/**
 * How much the current website stores, against what its plan allows (design board 12 «Dung lượng đã
 * dùng»; board 02 reads the same figure): its media library, counted here, plus its content (pages,
 * posts, products, leads with their files), counted by the modules that own it (ContentBytes). The
 * library's two running totals in site_counters:
 *
 *  - `media.bytes`: the master file's size (media.size) of every row the website keeps, its Trash
 *    included (a file in the Trash still takes room until it is deleted for good). A file uploaded
 *    twice is one row, counted once. The image sizes the system makes from a master are not counted.
 *  - `media.trash_bytes`: the part of it sitting in the Trash, so the library can say how much
 *    emptying the Trash frees without counting it live.
 *
 * Changed only by explicit calls in the actions that change the rows, in their transaction, as
 * their last write: a new row (UploadMedia, RegisterMediaUpload, EnsureMediaFromKey), the Trash and
 * back (TrashMedia), deleting for good (PurgeMedia), a new file in an old one's place (ReplaceMedia). `counters:reconcile` recounts both nightly
 * (MediaStorageReconciler).
 *
 * Only a new file is ever refused for want of room: content takes its part of the plan first, and the
 * library may fill what is left (room()). Saving a text, or receiving a visitor's form with its files,
 * never asks: it counts, and may take a website past its plan.
 *
 * The plan's ceiling is the `media.storage_mb` limit (a website's own override wins). Refusing an
 * upload that would pass it is behind the platform switch `media.storage_enforce`, OFF until the
 * plans' numbers are settled: while it is off every upload is counted and none is refused, and a
 * website may hold more than its plan says — except a website on the free trial, whose 300 MB are
 * settled (billing-pricing-spec §12.9): it is refused past its ceiling whatever the switch says
 * (refuses(), TrialRules::isTrial()). Nothing is ever deleted to make room.
 */
final readonly class MediaStorage
{
    public const string BYTES = 'media.bytes';

    public const string TRASH = 'media.trash_bytes';

    /** The plan limit that caps the library and the content together, in megabytes. */
    public const string FEATURE = 'media.storage_mb';

    /** The share of the plan from which the meters warn, in percent. */
    public const int WARN_AT = 80;

    /** The second mark a website is told at (markReached()), in percent. */
    public const int NEARLY_FULL_AT = 95;

    private const int MB = 1048576;

    public function __construct(
        private SiteCounters $counters,
        private Entitlement $entitlement,
        private TrialRules $trial,
    ) {}

    /** Whether an upload past the plan's ceiling is refused on every website (the platform switch; off by default). */
    public static function enforcing(): bool
    {
        return config('media.storage_enforce', false) === true;
    }

    /** Whether an upload past the plan's ceiling is refused on the current website: the switch, or the free trial (one query while the switch is off). */
    public function refuses(): bool
    {
        return self::enforcing() || $this->trial->isTrial();
    }

    /** Count a row just created, refusing it (storage_full) when enforcing and it does not fit. */
    public function charge(Media $media): void
    {
        $size = max(0, $media->size);
        if (! $this->refuses()) {
            $this->counters->add(self::BYTES, $size);

            return;
        }
        if (! $this->counters->tryAdd(self::BYTES, $size, $this->room())) {
            throw $this->refusal($size);
        }
    }

    /** Count a row just created that is never refused (a seed or a backfill, not an upload). */
    public function added(Media $media): void
    {
        $this->counters->add(self::BYTES, max(0, $media->size));
    }

    /**
     * A row's file of $old bytes became one of $new bytes: the total moves by the difference. When
     * enforcing, refuses (storage_full) a difference that does not fit; a file no larger than the
     * old one is always taken, even on a website past its ceiling.
     */
    public function replaced(int $old, int $new): void
    {
        $more = max(0, $new) - max(0, $old);
        if ($more === 0) {
            return;
        }
        if ($more < 0 || ! $this->refuses()) {
            $this->counters->add(self::BYTES, $more);

            return;
        }
        if (! $this->counters->tryAdd(self::BYTES, $more, $this->room())) {
            throw $this->refusal($new);
        }
    }

    /** Whether $bytes more would still fit, for the early answer before an upload (always true while not refusing). */
    public function fits(int $bytes): bool
    {
        if ($bytes <= 0) {
            return true; // a replacement no larger than the file it takes the place of
        }
        if (! $this->refuses()) {
            return true;
        }
        $usage = $this->usage();

        return $usage['limit'] >= $usage['used'] + $bytes;
    }

    /**
     * The refusal of a file of $size bytes for want of room (storage_full): while the website still
     * has some space, its sentence names the file's size and the space left, the size rounded up and
     * the space down, so two close numbers never read the same. Less than one kilobyte left counts as
     * used up; so does room freed since the refusal, which two numbers would contradict.
     */
    public function refusal(int $size): MediaRejectedException
    {
        $usage = $this->usage();
        $left = $usage['limit'] - $usage['used'];

        return new MediaRejectedException('storage_full', $left >= 1024 && $left < $size
            ? ['size' => Bytes::size(self::shown($size, up: true)), 'left' => Bytes::size(self::shown($left, up: false))]
            : []);
    }

    /** $bytes moved to a step Bytes::size() writes: a tenth of a megabyte, or a kilobyte below one. */
    private static function shown(int $bytes, bool $up): int
    {
        $step = $bytes >= 1048576 ? 104857.6 : 1024.0;

        return (int) round(($up ? ceil($bytes / $step) : floor($bytes / $step)) * $step);
    }

    /** $bytes went into the Trash. */
    public function trashed(int $bytes): void
    {
        $this->counters->add(self::TRASH, $bytes);
    }

    /** $bytes came back out of the Trash. */
    public function restored(int $bytes): void
    {
        $this->counters->add(self::TRASH, -$bytes);
    }

    /** $bytes in the Trash were deleted for good. */
    public function purged(int $bytes): void
    {
        $this->counters->addMany([self::BYTES => -$bytes, self::TRASH => -$bytes]);
    }

    /**
     * What the current website uses and the plan's ceiling, in bytes, in one statement: `used` is
     * everything, the library (`media`, its Trash included) and the content (`content`) together;
     * `trash` is the part of the library emptying its Trash frees.
     *
     * @return array{used: int, media: int, content: int, trash: int, limit: int}
     */
    public function usage(): array
    {
        $read = $this->counters->read([self::BYTES, self::TRASH, ...ContentBytes::METRICS], $this->entitlement->featureValueExpression(self::FEATURE));
        $media = $read['values'][self::BYTES];
        $content = self::content($read['values']);

        return [
            'used' => $media + $content,
            'media' => $media,
            'content' => $content,
            'trash' => $read['values'][self::TRASH],
            'limit' => $this->limitFrom($read['also']),
        ];
    }

    /**
     * The share of the plan $usedBytes takes, the one way every meter reads it (the library's
     * «Dung lượng đã dùng» and the card of the same name on "Tổng quan"): both figures to a tenth
     * of a megabyte, so a meter never reads 80 while it does not warn, nor 100 before the room is used
     * up. `over` once the used figure reaches the plan's (a plan with no
     * room is always over); `pct` rounded down, at most 100; `warn` from WARN_AT percent, or over.
     *
     * @return array{pct: int, over: bool, warn: bool}
     */
    public static function share(int $usedBytes, int $limitBytes): array
    {
        $usedTenths = self::tenths($usedBytes);
        $limitTenths = self::tenths($limitBytes);
        $over = $usedTenths >= $limitTenths;

        return [
            'pct' => $over ? 100 : intdiv($usedTenths * 100, $limitTenths),
            'over' => $over,
            'warn' => $over || $usedTenths * 100 >= $limitTenths * self::WARN_AT,
        ];
    }

    /**
     * The mark the used room has reached: NEARLY_FULL_AT (also once over), WARN_AT, or 0, read from
     * the same figures as share(). The library's warning and the notice both say it.
     */
    public static function markReached(int $usedBytes, int $limitBytes): int
    {
        $usedTenths = self::tenths($usedBytes);
        $limitTenths = self::tenths($limitBytes);

        return match (true) {
            $usedTenths * 100 >= $limitTenths * self::NEARLY_FULL_AT => self::NEARLY_FULL_AT,
            $usedTenths * 100 >= $limitTenths * self::WARN_AT => self::WARN_AT,
            default => 0,
        };
    }

    /**
     * The room of a plan as people read it: share() and every size in words, the one source of the
     * library's «Dung lượng đã dùng» and both cards of "Tổng quan" (the plan's room, a trial's), so no
     * two of them say different sizes.
     *
     * @return array{pct: int, over: bool, warn: bool, used: string, limit: string, left: string}
     */
    public static function figures(int $usedBytes, int $limitBytes, ?string $locale = null): array
    {
        $used = max(0, $usedBytes);
        $limit = max(0, $limitBytes);

        return self::share($used, $limit) + [
            'used' => Bytes::ofPlan($used, $limit, $locale),
            'limit' => Bytes::ofPlan($limit, $limit, $locale),
            'left' => Bytes::ofPlan(max(0, $limit - $used), $limit, $locale),
        ];
    }

    /** Bytes in tenths of a megabyte. */
    private static function tenths(int $bytes): int
    {
        return (int) round(max(0, $bytes) * 10 / self::MB);
    }

    /** The most the library may hold: the plan's ceiling less what the content takes, at least 0. One statement. */
    private function room(): int
    {
        $read = $this->counters->read(ContentBytes::METRICS, $this->entitlement->featureValueExpression(self::FEATURE));

        return max(0, $this->limitFrom($read['also']) - self::content($read['values']));
    }

    /** @param  array<string, int>  $totals  metric => bytes */
    private static function content(array $totals): int
    {
        return array_sum(array_intersect_key($totals, array_flip(ContentBytes::METRICS)));
    }

    /** The plan's ceiling in bytes, from the value featureValueExpression() read. */
    private function limitFrom(mixed $value): int
    {
        return max(0, Cast::int($this->entitlement->valueFrom($value, self::FEATURE))) * self::MB;
    }
}
