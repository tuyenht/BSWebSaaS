<?php

namespace App\Modules\Admin\Support;

use Closure;
use Illuminate\Support\Js;

/**
 * The row menus of a long list (a row's ⋮, its status menu), sent once per list instead of once per
 * row. A menu is a panel and a run of parts (its items); each kind of part is drawn once, with a
 * placeholder where a row's own words go (its name, its address, a reason), and a row carries only
 * which parts it has and those words. The browser builds a row's menu on its first opening
 * (window.bsListMenu, resources/js/admin-list-menu.js) into exactly the markup the row would have
 * drawn itself, so what a member sees, hears and can do in a menu is unchanged.
 *
 * Which parts a row has is decided here, on the server, from the row's own rights; the browser
 * only copies them. A part's markup depends on nothing but its kind and the placeholders, so the
 * same kind always draws the same part.
 *
 * A placeholder is U+E000, the word's number, a mark, U+E001. The mark tells how the word was
 * written where it stands: "/" as text or in an attribute; "\/" inside a JavaScript string
 * (Js::from); "\\\/" inside the JSON text of a JSON.parse('…') (Js::from of an array). A word is
 * put back written the same way (see fill()).
 */
final class ListMenuKit
{
    public const string OPEN = "\u{E000}";

    public const string CLOSE = "\u{E001}";

    /** Where a panel's parts go. */
    public const string MARK = '<!--lm-->';

    /** @var array<string, string> part id => markup with placeholders */
    private array $parts = [];

    /** @var array<string, string> part kind => part id */
    private array $ids = [];

    /** @var array<string, list<int>> part id => the words it holds */
    private array $words = [];

    /** @var array<string, true> part ids used by this draw */
    private array $used = [];

    /**
     * @param  string  $name  the kit's name in the page (one per list)
     * @param  list<string>  $names  the words a row may carry, in a fixed order
     * @param  Closure(string, array<string, string>): string  $draw  draws one kind of part from placeholders
     */
    public function __construct(
        private readonly string $name,
        private readonly array $names,
        private readonly Closure $draw,
    ) {}

    public static function slot(int $i): string
    {
        return self::OPEN.$i.'/'.self::CLOSE;
    }

    /**
     * A row's menu: its panel and parts (kinds), and its words. Null when it has no part (no menu).
     *
     * @param  list<string>  $kinds
     * @param  array<string, string|null>  $values  by name
     * @return array{holds: string, key: string, data: string}|null
     */
    public function menu(string $panel, array $kinds, array $values): ?array
    {
        if ($kinds === []) {
            return null;
        }
        $panelId = $this->part($panel);
        $ids = array_map(fn (string $kind): string => $this->part($kind), $kinds);
        $words = [];
        foreach ([$panelId, ...$ids] as $id) {
            foreach ($this->words[$id] as $i) {
                $words[$i] = (string) ($values[$this->names[$i]] ?? '');
            }
        }
        ksort($words);
        $data = json_encode([$this->name, $panelId, $ids, (object) $words],
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $items = implode('', array_map(fn (string $id): string => $this->parts[$id], $ids));

        return ['holds' => self::holds($items), 'key' => 'lm-'.md5($data), 'data' => $data];
    }

    /**
     * The parts this draw used, once each, for the browser to copy from. Keyed by its content, so a
     * redraw that changes a part replaces the whole kit (Livewire does not look inside a template).
     */
    public function html(): string
    {
        if ($this->used === []) {
            return '';
        }
        $inner = '';
        foreach (array_keys($this->used) as $id) {
            $inner .= '<template data-lmp="'.$id.'">'.$this->parts[$id].'</template>';
        }

        return '<template data-lm-kit="'.e($this->name).'" wire:key="lmk-'.md5($inner).'">'.$inner.'</template>';
    }

    /**
     * What a ⋮ menu holds, for the stylesheet that hides a ⋮ whose every item the row already shows
     * as a button: `plain` for an item always in the menu, the data-xm marks of the others, `allxv`
     * when no item lacks the xv mark.
     */
    public static function holds(string $items): string
    {
        $holds = [];
        $allXv = true;
        $found = preg_match_all('/<(?:a|button)\b(?:[^>"\']|"[^"]*+"|\'[^\']*+\')*+>/', $items, $tags);
        foreach ($found === false ? [] : $tags[0] as $tag) {
            if (preg_match('/\sclass="(?:[^"]*\s)?list-mi(?:\s[^"]*)?"/', $tag) !== 1) {
                continue;
            }
            $marks = preg_match('/\sdata-xm="([^"]*)"/', $tag, $xm) === 1 ? (preg_split('/\s+/', trim($xm[1]), -1, PREG_SPLIT_NO_EMPTY) ?: []) : null;
            foreach ($marks ?? ['plain'] as $mark) {
                $holds[$mark] = true;
            }
            $allXv = $allXv && $marks !== null && in_array('xv', $marks, true);
        }

        return implode(' ', [...array_keys($holds), ...($allXv ? ['allxv'] : [])]);
    }

    /**
     * Puts a row's words into markup with placeholders, each written as where it stands: the
     * server's copy of what the browser does (tests compare it with the row's own drawing).
     *
     * @param  array<int|string, string>  $words  by number
     */
    public static function fill(string $html, array $words): string
    {
        return (string) preg_replace_callback('/\x{E000}(\d+)(\/|\\\\\/|\\\\\\\\\\\\\/)\x{E001}/u', function (array $m) use ($words): string {
            $word = (string) ($words[$m[1]] ?? '');

            return match ($m[2]) {
                '/' => e($word),
                '\/' => self::js($word),
                default => self::js(self::js($word)),
            };
        }, $html);
    }

    /** A word as Js::from() writes it inside a JavaScript string, without the quotes. */
    public static function js(string $word): string
    {
        return substr((string) Js::from($word), 1, -1);
    }

    private function part(string $kind): string
    {
        if (! isset($this->ids[$kind])) {
            $slots = [];
            foreach ($this->names as $i => $name) {
                $slots[$name] = self::slot($i);
            }
            $html = ($this->draw)($kind, $slots);
            $id = substr(md5($kind."\n".$html), 0, 10);
            preg_match_all('/\x{E000}(\d+)(?:\/|\\\\\/|\\\\\\\\\\\\\/)\x{E001}/u', $html, $found);
            $this->ids[$kind] = $id;
            $this->parts[$id] = $html;
            $this->words[$id] = array_values(array_unique(array_map('intval', $found[1])));
        }
        $id = $this->ids[$kind];
        $this->used[$id] = true;

        return $id;
    }
}
