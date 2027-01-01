<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\Entitlement;

/**
 * The settings sections («Cài đặt») the member may open: SettingsMenu's own list (site-wide sections for
 * `settings.manage`, Tên miền for `domains.view`), on a site that carries the settings module (as the
 * main menu's «Cài đặt»). Matched on the section's name, its one-line description and
 * the words kept for it, as the board does.
 */
final readonly class SettingsSource implements SearchSource
{
    public const string KEY = 'settings';

    public function __construct(private Entitlement $entitlement) {}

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
        return Cast::string(__('admin.settings'));
    }

    /**
     * @return list<array{key: string, hit: SearchHit}>
     */
    private function matches(SearchContext $ctx): array
    {
        if (! in_array('settings', $this->entitlement->entitledModuleKeys(), true)) {
            return [];
        }
        $kind = self::label();
        $out = [];
        foreach (SettingsMenu::sections() as $section) {
            if ($ctx->q->inLabel($section['label'], $section['desc'], $section['words'])) {
                $meta = $section['desc'] === '' ? $kind : $kind.' · '.$section['desc'];
                $out[] = ['key' => $section['key'], 'hit' => new SearchHit($section['label'], route($section['route']), $meta)];
            }
        }

        return $out;
    }
}
