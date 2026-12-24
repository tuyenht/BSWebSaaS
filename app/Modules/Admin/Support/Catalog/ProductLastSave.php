<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Who last saved a language of a product in the editor, kept in the cache for a day: products have no history.
 * It keeps the print of what that save stored, so the person is named only for values that are still theirs;
 * a change made another way since then (the list, AI, a sale) is nobody's. A courtesy: when the cache cannot
 * be reached the save stands and nobody is named.
 */
final readonly class ProductLastSave
{
    private const int KEPT_SECONDS = 86400;

    public function __construct(private CurrentSite $site) {}

    /** @param  array<string, string>  $print  ProductVersion::print of what was stored */
    public function remember(string $ulid, string $locale, int $userId, array $print): void
    {
        try {
            Cache::put($this->key($ulid, $locale), ['by' => $userId, 'at' => CarbonImmutable::now()->utc()->toIso8601String(), 'print' => $print], self::KEPT_SECONDS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The save that stored these values after $since: when, and its person as this website names people
     * (SitePersonName); no name for the viewer's own save in another tab. Null when no such save is known.
     *
     * @param  list<string>  $names  the values asked about
     * @param  array<string, string>  $stored  the print of what is stored now
     * @return array{name: string|null, at: CarbonImmutable}|null
     */
    public function of(string $ulid, string $locale, array $names, array $stored, ?string $since, User $viewer): ?array
    {
        try {
            $kept = Cache::get($this->key($ulid, $locale));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! is_array($kept) || ! is_int($kept['by'] ?? null) || ! is_string($kept['at'] ?? null) || ! is_array($kept['print'] ?? null)) {
            return null;
        }
        $print = [];
        foreach ($kept['print'] as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $print[$name] = $value;
            }
        }
        $at = CarbonImmutable::parse($kept['at']);
        if (! ProductVersion::same($names, $stored, $print) || ($since !== null && $at->lt(CarbonImmutable::parse($since)))) {
            return null;
        }

        return ['name' => $kept['by'] === $viewer->id ? null : $this->nameOf($kept['by']), 'at' => $at];
    }

    private function nameOf(int $userId): ?string
    {
        return SitePersonName::of(User::query()->whereKey($userId)->select(['users.id', 'users.name'])
            ->selectSub(SitePersonName::standing('users.id', $this->site->id()), SitePersonName::STANDING)
            ->first());
    }

    private function key(string $ulid, string $locale): string
    {
        return "product-last-save:v1:{$this->site->id()}:{$ulid}:{$locale}";
    }
}
