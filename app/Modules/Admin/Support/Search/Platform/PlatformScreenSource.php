<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Navigation\PlatformNav;
use App\Modules\Admin\Support\Search\ListedHits;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * The console screens («Màn») of the menu the operator already has (PlatformNav: each screen's own
 * platform permission, a screen with no route left out), plus their notifications and their account,
 * which every operator opens. Matched as the board does: the whole text typed inside the screen's
 * name, accents and case aside. No query past the menu's own.
 */
final readonly class PlatformScreenSource implements PlatformSource
{
    public const string KEY = 'screens';

    public function __construct(private PlatformNav $nav) {}

    public function groups(SearchQuery $q, User $user, int $rows, bool $count): array
    {
        $matches = $this->matches($q, $user);

        return $matches === [] ? [] : [ListedHits::group(self::KEY, self::label(), $matches, null, $rows, $count)];
    }

    public function more(SearchQuery $q, User $user, string $key, ?string $after, int $rows): ?SearchGroup
    {
        return $key === self::KEY ? ListedHits::group(self::KEY, self::label(), $this->matches($q, $user), $after, $rows, true) : null;
    }

    private static function label(): string
    {
        return Cast::string(__('admin.search_screens'));
    }

    /**
     * @return list<array{key: string, hit: SearchHit}>
     */
    private function matches(SearchQuery $q, User $user): array
    {
        $kind = self::label();
        $out = [];
        $add = static function (string $key, string $title, ?string $url) use ($q, $kind, &$out): void {
            if ($url !== null && $q->inLabel($title)) {
                $out[] = ['key' => $key, 'hit' => new SearchHit($title, $url, $kind)];
            }
        };
        foreach ($this->nav->sections($user, null) as $section) {
            foreach ($section->items as $item) {
                $add($item->key, $item->label, $item->url);
            }
        }
        $add('notifications', Cast::string(__('admin.notifications')), route('platform.notifications'));
        $add('account', Cast::string(__('admin.account')), route('platform.account'));

        return $out;
    }
}
