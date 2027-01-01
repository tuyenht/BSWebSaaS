<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Support\Facades\DB;

/**
 * Where a menu is shown outside the website's menu areas: the lists beside a home slider, each naming its
 * menu by ulid (`cat_from: menu`, `cat_menu`). Read from the content when asked, in one statement: the bodies of
 * the pages and of the shared blocks, and the blocks put around lists, posts and products. A block hidden from
 * visitors does not count; a page in the Trash does not either, a draft page does.
 *
 * Posts are left out of all(): a website may hold very many, and the menus screen asks at each opening.
 * inPost() looks through them for one menu, and is asked only when that menu is about to be deleted.
 */
final readonly class MenuBlockPlaces
{
    public const string PAGE = 'page';

    public const string SHARED = 'shared';

    public const string SLOT = 'slot';

    /** The menu each slider shown to visitors names, in a body's own list of blocks. */
    private const string IN_BODY = '$.blocks[*] ? '.self::SLIDER;

    /** The same in a map of slots, which holds one list per slot and language. */
    private const string IN_SLOTS = '$.**.blocks[*] ? '.self::SLIDER;

    private const string SLIDER = ' (@.type == "hero_slider" && !(@.disabled == true) && @.props.cat_from == "menu").props.cat_menu';

    public function __construct(private CurrentSite $site, private SiteLocale $locales) {}

    /**
     * The places of every menu a block shows: each place once, a page or a shared block by its name.
     *
     * @return array<string, list<array{kind: string, name: string}>> by the menu's ulid, upper-cased
     */
    public function all(): array
    {
        $site = $this->site->id();
        $rows = DB::select(
            'select distinct kind, place, name, locale, menu #>> \'{}\' as menu from (
                 select \'page\' as kind, e.id as place, t.title::text as name, t.locale::text as locale, jsonb_path_query(t.body, ?::jsonpath) as menu
                   from entries e join entry_translations t on t.entry_id = e.id and t.site_id = e.site_id
                  where e.site_id = ? and e.deleted_at is null and e.type = \'page\'
                 union all
                 select \'shared\', b.id, b.name::text, \'\', jsonb_path_query(t.body, ?::jsonpath)
                   from content_blocks b join content_block_translations t on t.content_block_id = b.id and t.site_id = b.site_id
                  where b.site_id = ?
                 union all
                 select \'slot\', 0, \'\', \'\', jsonb_path_query(x.meta, ?::jsonpath)
                   from taxonomies x where x.site_id = ? and jsonb_exists(x.meta, ?)
                 union all
                 select \'slot\', 0, \'\', \'\', jsonb_path_query(s.value, ?::jsonpath)
                   from site_settings s where s.site_id = ? and s.group_name = ? and s.key = ?
             ) shown where jsonb_typeof(menu) = \'string\' order by kind, place, locale',
            [self::IN_BODY, $site, self::IN_BODY, $site, self::IN_SLOTS, $site, LayoutSlots::META_KEY, self::IN_SLOTS, $site, LayoutSlots::SETTING_GROUP, LayoutSlots::SETTING_KEY],
        );

        $main = $this->locales->default();
        $places = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $menu = strtoupper(Cast::string($row['menu']));
            $key = Cast::string($row['kind']).'|'.Cast::int($row['place']);
            // a page in several languages is one place, named in the website's own language when it has it
            if (! isset($places[$menu][$key]) || $row['locale'] === $main) {
                $places[$menu][$key] = ['kind' => Cast::string($row['kind']), 'name' => Cast::string($row['name'])];
            }
        }

        return array_map(array_values(...), $places);
    }

    /** Whether a post shows this menu: it stops at the first one found. */
    public function inPost(string $ulid): bool
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/D', $ulid) !== 1) {
            return false;
        }

        return DB::selectOne(
            'select 1 as found from entries e join entry_translations t on t.entry_id = e.id and t.site_id = e.site_id
              where e.site_id = ? and e.deleted_at is null and e.type = \'post\'
                and jsonb_path_exists(t.body, ?::jsonpath) limit 1',
            [$this->site->id(), self::IN_BODY.' ? (@ like_regex "^'.$ulid.'$" flag "i")'],
        ) !== null;
    }
}
