<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Shared\Support\Cast;

/**
 * The screens («Màn») of the menu the member already has (AdminNav: the site's modules, the member's
 * rights and each content type's own view right), plus their notifications and their account, which
 * every member opens. Matched as the board does: the whole text typed inside the screen's name, accents
 * and case aside. No query past the menu's own.
 */
final readonly class ScreenSource implements SearchSource
{
    public const string KEY = 'screens';

    public function __construct(private AdminNav $nav) {}

    public function groups(SearchContext $ctx, int $rows, bool $count): array
    {
        $matches = $this->matches($ctx);

        return $matches === [] ? [] : [ListedHits::group(self::KEY, self::label(), $matches, null, $rows, $count)];
    }

    public function more(SearchContext $ctx, string $key, ?string $after, int $rows): ?SearchGroup
    {
        return $key === self::KEY ? ListedHits::group(self::KEY, self::label(), $this->matches($ctx), $after, $rows, true) : null;
    }

    private static function label(): string
    {
        return Cast::string(__('admin.search_screens'));
    }

    /**
     * @return list<array{key: string, hit: SearchHit}>
     */
    private function matches(SearchContext $ctx): array
    {
        $kind = self::label();
        $out = [];
        $add = static function (string $key, string $title, ?string $url) use ($ctx, $kind, &$out): void {
            if ($url !== null && $ctx->q->inLabel($title)) {
                $out[] = ['key' => $key, 'hit' => new SearchHit($title, $url, $kind)];
            }
        };
        foreach ($this->nav->items($ctx->user) as $item) {
            if ($item->hasChildren()) {
                foreach ($item->children as $child) {
                    $add($child->key, $item->label.' · '.$child->label, $child->url);
                }
            } else {
                $add($item->key, $item->label, $item->url);
            }
        }
        $add('notifications', Cast::string(__('admin.notifications')), route('admin.notifications'));
        $add('account', Cast::string(__('admin.account')), route('admin.account'));

        return $out;
    }
}
