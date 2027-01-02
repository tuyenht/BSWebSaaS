<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Queries\PageAnchors;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\StyleProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What the page editor shows for each block button ("Khi bấm nút", the page builder design): the
 * kind it does, the value of that kind, the page or file it names, the page's anchors, and the
 * plain-language problem with what was typed. Built once per render for every button on the page,
 * with one query per need (the pages named, the older addresses that are pages, the files named,
 * one search per distinct text typed), never one per button. Site-scoped reads (BelongsToSite + RLS).
 */
final class ButtonActions
{
    /** Search results shown under the page search box. */
    public const int RESULTS = 6;

    /** Icon of each kind (Remix names of the shared icon component). */
    public const array ICONS = [
        'page' => 'ri-file-text', 'url' => 'ri-external-link', 'anchor' => 'ri-arrow-down-circle',
        'tel' => 'ri-phone', 'zalo' => 'ri-chat-3', 'mail' => 'ri-mail', 'file' => 'ri-download-2',
    ];

    /** Icon of a library document by its type. */
    public const array DOC_ICONS = [
        'application/pdf' => 'ri-file-pdf-2',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'ri-file-word-2',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'ri-file-excel-2',
    ];

    public function __construct(private readonly PageAnchors $places) {}

    /**
     * Every button link on the page: path in $blocks ("0.props.cta_url", "2.props.items.1.url") =>
     * its label text.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, array<array-key, mixed>>  $schemas
     * @return array<string, string>
     */
    public static function paths(array $blocks, array $schemas): array
    {
        $paths = [];
        foreach ($blocks as $i => $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            $props = is_array($block) && is_array($block['props'] ?? null) ? $block['props'] : [];
            foreach (is_string($type) ? ($schemas[$type] ?? []) : [] as $prop => $spec) {
                $label = ButtonLink::labelProp($spec);
                if ($label !== null) {
                    $paths["{$i}.props.{$prop}"] = Cast::string($props[$label] ?? '');

                    continue;
                }
                $of = is_array($spec) && ($spec['type'] ?? null) === 'list' ? ($spec['of'] ?? null) : null;
                if (! is_array($of) || isset($of['type'])) {
                    continue;
                }
                foreach ($of as $field => $fieldSpec) {
                    $fieldLabel = ButtonLink::labelProp($fieldSpec);
                    if ($fieldLabel === null) {
                        continue;
                    }
                    foreach (is_array($props[$prop] ?? null) ? $props[$prop] : [] as $j => $item) {
                        $paths["{$i}.props.{$prop}.{$j}.{$field}"] = Cast::string(is_array($item) ? ($item[$fieldLabel] ?? '') : '');
                    }
                }
            }
        }

        return $paths;
    }

    /** A path as a key of the panel's state arrays (no dots, so Livewire never reads it as nesting). */
    public static function fid(string $path): string
    {
        return str_replace('.', '-', $path);
    }

    /** The path of a key made by fid(): the name of a prop has no dash. */
    public static function path(string $fid): string
    {
        return str_replace('-', '.', $fid);
    }

    /**
     * Whether $path still names in $now the button it named in $was: the same block stands there and, for a button of an
     * item, neither is the item that stood there found at another place now, nor did the one there now stand at another.
     * An item written in where it stands matches neither; of two alike, the one that stays where it was counts. With an item
     * taken out in the same request nothing tells the two apart: it does not stand.
     *
     * @param  array<array-key, mixed>  $was
     * @param  array<array-key, mixed>  $now
     */
    public static function stands(string $path, array $was, array $now): bool
    {
        [$index, , $prop, $item] = [...explode('.', $path), '', '', '', ''];
        $old = $was[$index] ?? null;
        $new = $now[$index] ?? null;
        if (! is_array($old) || ! is_array($new) || ($old['type'] ?? null) !== ($new['type'] ?? null)
            || (isset($old['id'], $new['id']) && $old['id'] !== $new['id'])) {
            return false;
        }
        if ($item === '') {
            return true;
        }
        $items = Cast::arr(data_get($old, ['props', $prop]));
        $after = Cast::arr(data_get($new, ['props', $prop]));
        if (! isset($items[$item], $after[$item])) {
            return false;
        }
        if ($items[$item] === $after[$item]) {
            return true;
        }
        if (count($after) < count($items)) {
            return false;
        }
        $changed = array_filter(array_keys($items + $after), static fn (int|string $n): bool => ($items[$n] ?? null) !== ($after[$n] ?? null));
        $moved = static fn (int|string $n): bool => ($after[$n] ?? null) === $items[$item] || ($items[$n] ?? null) === $after[$item];

        return ! array_any($changed, $moved);
    }

    /**
     * Whether a kind was chosen for the button at $path, or an older address stands there.
     *
     * @param  array<array-key, mixed>  $blocks
     */
    public static function chosen(array $blocks, string $path): bool
    {
        $do = data_get($blocks, $path.ButtonLink::SUFFIX);

        return (is_array($do) && in_array($do['k'] ?? null, ButtonLink::KINDS, true)) || self::current($blocks, $path)['raw'] !== '';
    }

    /**
     * Whether visitors see what the link at $path stands on without it (a card, a partner's logo, a picture). A button, a tile
     * and a document card are drawn only once they lead somewhere.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, array<array-key, mixed>>  $schemas
     */
    private static function standsAlone(array $blocks, array $schemas, string $path): bool
    {
        if (preg_match('/\A(\d+)\.props\.(\w+)\.(\d+)\.(\w+)\z/', $path, $m) !== 1) {
            return false;
        }
        $type = Cast::string(data_get($blocks, $m[1].'.type'));
        $label = ButtonLink::labelProp(data_get($schemas, [$type, $m[2], 'of', $m[4]]));

        return in_array($label, ['title', 'name', 'alt'], true) || data_get($blocks, "{$m[1]}.props.{$m[2]}.{$m[3]}.kind") === 'image';
    }

    /**
     * The stored value of the button at $path, or the kind an older address sorts into (`auto`).
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array{value: array<string, mixed>, auto: bool, raw: string}
     */
    public static function current(array $blocks, string $path): array
    {
        $do = data_get($blocks, $path.ButtonLink::SUFFIX);
        $raw = data_get($blocks, $path);
        $raw = is_string($raw) ? trim($raw) : '';
        if (is_array($do) && is_string($do['k'] ?? null) && in_array($do['k'], ButtonLink::KINDS, true)) {
            /** @var array<string, mixed> $do */
            return ['value' => $do, 'auto' => false, 'raw' => $raw];
        }

        return ['value' => ButtonLink::sortLegacy($raw), 'auto' => $raw !== '', 'raw' => $raw];
    }

    /**
     * The view of every button.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, array<array-key, mixed>>  $schemas
     * @param  array{open: ?string, editing: ?string, touched: array<string, bool>, searching: array<string, bool>, queries: array<string, string>, results: array<string, array{q: string, rows: list<array{ulid: string, title: string, meta: string, icon: string}>}>}  $state  `results`: a search's rows from an earlier redraw, reused while its text is unchanged
     * @param  \Closure(): string  $sitePhone  read only when a phone or Zalo button is shown
     * @param  AnchorHost|null  $host  what the blocks are drawn in (null: a plain page)
     * @return array<string, array<string, mixed>>
     */
    public function views(array $blocks, array $schemas, array $state, string $locale, \Closure $sitePhone, ?AnchorHost $host = null): array
    {
        $paths = self::paths($blocks, $schemas);
        if ($paths === []) {
            return [];
        }

        $buttons = [];
        $siteText = null;
        $ulids = [];
        $legacyPaths = [];
        $fileUlids = [];
        $places = [];
        foreach (array_keys($paths) as $path) {
            $buttons[$path] = self::current($blocks, $path);
            $value = $buttons[$path]['value'];
            $ulid = $value['k'] === 'page' ? Cast::string($value['page'] ?? '') : '';
            $legacy = $value['k'] === 'page' ? Cast::string($value['path'] ?? '') : '';
            $file = $value['k'] === 'file' ? ButtonLink::fileRef($value) : null;
            if ($ulid !== '') {
                $ulids[] = $ulid;
            } elseif ($legacy !== '') {
                $legacyPaths[] = $legacy;
            }
            if ($file !== null) {
                $fileUlids[] = $file;
            }
            $place = $value['k'] === 'anchor' ? trim(Cast::string($value['anchor'] ?? '')) : '';
            if ($place !== '') {
                $places[] = $place;
            }
        }

        $pages = $this->pages(array_values(array_unique($ulids)), array_values(array_unique($legacyPaths)), $locale);
        $open = $this->open(array_values(array_unique(array_column($pages, 'ulid'))), $locale);
        $files = $this->files(array_values(array_unique($fileUlids)));
        $anchors = $this->anchors($blocks, $schemas);
        $gone = $places === [] ? [] : $this->places->missing($places, $blocks, $locale, $host ?? AnchorHost::page());
        // a place in use that the page's own list does not show (in a shared block, say) is listed too, when
        // its name is one that a button takes (pickButtonAnchor)
        $elsewhere = array_values(array_filter(
            array_diff(array_unique($places), $gone, array_column($anchors, 'id')),
            static fn (string $place): bool => ButtonLink::anchor($place) !== null,
        ));
        $shared = $this->places->sharedNames($elsewhere, $blocks, $locale);
        $searches = [];

        $views = [];
        foreach ($paths as $path => $label) {
            $fid = self::fid($path);
            ['value' => $value, 'auto' => $auto, 'raw' => $raw] = $buttons[$path];
            $kind = Cast::string($value['k']);
            $view = [
                'path' => $path, 'fid' => $fid, 'id' => 'btn-act-'.$fid, 'label' => $label,
                'kind' => $kind, 'icon' => self::ICONS[$kind], 'open' => $state['open'] === $path,
                'editing' => $state['editing'] === $path, 'chosen' => self::chosen($blocks, $path), 'alone' => self::standsAlone($blocks, $schemas, $path),
                'auto' => $auto, 'raw' => $raw, 'value' => $value,
            ];

            if ($kind === 'page') {
                $ref = is_string($value['page'] ?? null) && $value['page'] !== '' ? 'u:'.$value['page'] : (is_string($value['path'] ?? null) ? 'p:'.$value['path'] : null);
                $page = $ref !== null ? ($pages[$ref] ?? null) : null;
                $view['page'] = $page;
                $view['pageGone'] = $ref !== null && $page === null;
                $view['pageShown'] = substr((string) $ref, 2);
                $view['pageClosed'] = $page !== null && ! in_array($page['ulid'], $open, true);
                // a search is drawn, and run, only for the button being set
                $view['searching'] = $view['editing'] && ($ref === null || ($state['searching'][$fid] ?? false));
                if ($view['searching']) {
                    $query = mb_substr(trim($state['queries'][$fid] ?? ''), 0, 100);
                    $kept = $state['results'][$fid] ?? null;
                    $view['query'] = $query;
                    $view['results'] = $kept !== null && $kept['q'] === $query ? $kept['rows'] : ($searches[$query] ??= $this->search($query, $locale));
                }
            }
            if ($kind === 'anchor') {
                $view['anchors'] = $anchors;
                $place = trim(Cast::string($value['anchor'] ?? ''));
                if (in_array($place, $elsewhere, true)) {
                    $named = Cast::string(__('entries.btn_anchor_name', ['id' => $place]));
                    $view['anchors'][] = ['id' => $place, 'label' => $shared[$place] ?? $named, 'meta' => isset($shared[$place]) ? $named : '', 'icon' => 'ri-hashtag'];
                }
            }
            if ($kind === 'tel' || $kind === 'zalo') {
                $digits = (string) preg_replace('/\D/', '', Cast::string($value['phone'] ?? ''));
                $siteText ??= $sitePhone();
                $siteDigits = (string) preg_replace('/\D/', '', $siteText);
                // shown the way people read a number: 0915 668 383
                $view['sitePhone'] = preg_match('/\A0\d{9}\z/', $siteDigits) === 1
                    ? substr($siteDigits, 0, 4).' '.substr($siteDigits, 4, 3).' '.substr($siteDigits, 7)
                    : $siteText;
                $view['siteSame'] = $siteDigits !== '' && $digits === $siteDigits;
            }
            if ($kind === 'file') {
                $ref = ButtonLink::fileRef($value);
                $view['file'] = $ref !== null ? ($files[$ref] ?? null) : null;
                // a key in `file` (an old screen's value, refused at save) names no file: said at once
                $view['fileGone'] = $view['file'] === null && ($ref !== null || ButtonLink::problem($value) !== null);
            }

            $problem = $this->problem($view, $gone);
            // an older address the page does not draw is said at once: the frame marks it as one that does not open
            $drawn = ! $auto || (str_ends_with($path, '.view_all_url') ? ListDisplay::hasViewAllLink(['view_all_url' => $raw]) : ButtonLink::legacy($raw) !== null);
            $view['error'] = $problem !== null && ($problem['now'] || ! $drawn || ($state['touched'][$fid] ?? false)) ? $problem['text'] : null;
            $view['shown'] = self::shown($view);
            $views[$path] = $view;
        }

        return $views;
    }

    /**
     * Where the button leads, in one line: its name and what a press does. Null while it leads nowhere.
     *
     * @param  array<string, mixed>  $view
     * @return array{name: string, meta: string, icon: string}|null
     */
    private static function shown(array $view): ?array
    {
        /** @var array<string, mixed> $value */
        $value = $view['value'];
        $text = static fn (string $field): string => trim(Cast::string($value[$field] ?? ''));
        $kind = Cast::string($view['kind']);
        $does = Cast::string(__('entries.btn_kind_'.$kind));
        $line = static fn (string $name, string $meta, ?string $icon = null): ?array => $name === '' ? null : ['name' => $name, 'meta' => $meta, 'icon' => $icon ?? self::ICONS[$kind]];
        $row = static fn (mixed $of, string $field): string => is_array($of) ? Cast::string($of[$field] ?? '') : '';

        $shown = match ($kind) {
            'page' => $view['pageGone'] === true
                ? $line(Cast::string(__('entries.btn_page_gone_name')), Cast::string($view['pageShown']))
                : $line($row($view['page'], 'title'), $row($view['page'], 'meta'), $view['page'] === null ? null : $row($view['page'], 'icon')),
            'file' => $view['fileGone'] === true
                ? $line(Cast::string(__('entries.btn_file_gone_name')), $does)
                : $line($row($view['file'], 'name'), $does.' · '.$row($view['file'], 'meta'), $view['file'] === null ? null : $row($view['file'], 'icon')),
            'anchor' => $line(Cast::string(array_column(is_array($view['anchors']) ? $view['anchors'] : [], 'label', 'id')[$text('anchor')] ?? $text('anchor')), $does),
            'url' => $line($text('url'), $does),
            'mail' => $line($text('email'), $does),
            default => $line($text('phone'), $does),
        };

        // an older address with nothing of its kind in it (a bare `#`) still stands there: it is shown as it is, and can be taken off
        return $shown ?? ($view['auto'] === true ? $line(Cast::string($view['raw']), $does) : null);
    }

    /**
     * Documents of the library for the "Chọn tệp cho khách tải" dialog, newest first. Each is picked by
     * its row ulid.
     *
     * @return list<array{ulid: string, name: string, meta: string, icon: string}>
     */
    public function documents(int $limit = 60): array
    {
        $docs = [];
        $rows = Media::query()->whereIn('mime', ButtonLink::DOCUMENT_MIMES)->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit)->get(['ulid', 'storage_key', 'original_filename', 'mime', 'size', 'created_at']);
        foreach ($rows as $media) {
            $docs[] = $this->document($media);
        }

        return $docs;
    }

    /**
     * The problem with a button's value in plain words, and whether it shows at once (a page, a
     * part or a file that has gone; a link that is unsafe) rather than after the field is left.
     *
     * @param  array<string, mixed>  $view
     * @param  list<string>  $gone  the anchors that lead nowhere on the page
     * @return array{text: string, now: bool}|null
     */
    private function problem(array $view, array $gone): ?array
    {
        /** @var array<string, mixed> $value */
        $value = $view['value'];
        $text = static fn (string $field): string => trim(Cast::string($value[$field] ?? ''));

        switch ($view['kind']) {
            case 'page':
                if ($view['pageGone'] === true) {
                    return $this->say('btn_err_page_gone', true, ['page' => Cast::string($view['pageShown'])]);
                }

                return $view['page'] === null ? $this->say('btn_err_page_none') : null;
            case 'url':
                $url = $text('url');
                if ($url === '') {
                    return $this->say('btn_err_url_none');
                }
                $folded = strtolower((string) preg_replace('/[\s\x00-\x1F]+/', '', $url));
                foreach (['javascript:', 'data:', 'vbscript:'] as $scheme) {
                    if (str_starts_with($folded, $scheme)) {
                        return $this->say('btn_err_url_unsafe', true);
                    }
                }
                if (str_starts_with($url, '/') && SafeLink::isSitePath($url)) {
                    return $this->say('btn_err_url_internal', true);
                }

                return ButtonLink::external($url) === null || preg_match('~\Ahttps?://[^\s/.]+\.[^\s]{2,}~i', $url) !== 1 ? $this->say('btn_err_url_invalid') : null;
            case 'anchor':
                $anchor = $text('anchor');
                if ($anchor === '') {
                    return $this->say('btn_err_anchor_none');
                }

                return in_array($anchor, $gone, true) ? $this->say('btn_err_anchor_gone', true, ['anchor' => $anchor]) : null;
            case 'tel':
                $phone = $text('phone');
                if ($phone === '') {
                    return $this->say('btn_err_tel_none');
                }

                return ButtonLink::tel($phone) === null ? $this->say('btn_err_tel_invalid') : null;
            case 'zalo':
                $phone = $text('phone');
                if ($phone === '') {
                    return $this->say('btn_err_zalo_none');
                }
                if (ButtonLink::zalo($phone) !== null) {
                    return null;
                }

                return $this->say(stripos($phone, 'zalo.me') !== false ? 'btn_err_zalo_link' : 'btn_err_zalo_invalid');
            case 'mail':
                $email = $text('email');
                if ($email === '') {
                    return $this->say('btn_err_mail_none');
                }

                return ButtonLink::mail($email, null) === null ? $this->say('btn_err_mail_invalid') : null;
            default:
                if ($view['fileGone'] === true) {
                    return $this->say('btn_err_file_gone', true);
                }

                return $view['file'] === null ? $this->say('btn_err_file_none') : null;
        }
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{text: string, now: bool}
     */
    private function say(string $key, bool $now = false, array $replace = []): array
    {
        return ['text' => __('entries.'.$key, $replace), 'now' => $now];
    }

    /**
     * The pages named by ulid ("u:<ulid>") and the older addresses that are pages ("p:<path>"), with
     * their title, kind and address in $locale. Trashed entries are left out (gone).
     *
     * @param  list<string>  $ulids
     * @param  list<string>  $paths
     * @return array<string, array{ulid: string, title: string, meta: string, icon: string}>
     */
    private function pages(array $ulids, array $paths, string $locale): array
    {
        if ($ulids === [] && $paths === []) {
            return [];
        }

        $byPath = [];
        if ($paths !== []) {
            foreach (SiteRoute::query()->where('locale', $locale)->whereIn('path', $paths)->whereNotNull('entry_id')->get(['path', 'entry_id']) as $route) {
                $byPath[(int) $route->entry_id] = $route->path;
            }
        }

        $rows = $this->entryRows($locale)
            ->where(fn (Builder $query) => $query->whereIn('entries.ulid', $ulids)->orWhereIn('entries.id', array_keys($byPath)))
            ->get();

        $found = [];
        foreach ($rows as $row) {
            $page = $this->pageRow($row);
            $found['u:'.$page['ulid']] = $page;
            $id = Cast::int($row->getAttribute('target_id'));
            if (isset($byPath[$id])) {
                $found['p:'.$byPath[$id]] = $page;
            }
        }

        return $found;
    }

    /**
     * The pages and posts a button may lead to (public()) whose title holds $query (accents and case
     * ignored), pages first, newest first; the newest ones with nothing typed. One query.
     *
     * @return list<array{ulid: string, title: string, meta: string, icon: string}>
     */
    private function search(string $query, string $locale): array
    {
        $rows = $this->public($locale);
        $needle = VietnameseFold::text($query);
        if ($needle !== '') {
            $rows->whereRaw(VietnameseFold::sql('entry_translations.title').' LIKE ?', [VietnameseFold::like($needle)]);
        }

        $found = [];
        foreach ($rows->orderByRaw("entries.type = 'page' desc")->orderByDesc('entries.id')->limit(self::RESULTS)->get() as $row) {
            $found[] = $this->pageRow($row);
        }

        return $found;
    }

    /** Whether a button may lead to this page or post: one the search offers in this language. */
    public function mayPick(string $ulid, string $locale): bool
    {
        return $this->public($locale)->where('entries.ulid', $ulid)->exists();
    }

    /**
     * Those of $ulids visitors can open in this language (public(), with an address of its own). One query, none for no page.
     *
     * @param  list<string>  $ulids
     * @return list<string>
     */
    private function open(array $ulids, string $locale): array
    {
        return $ulids === [] ? [] : array_values(array_map(
            static fn (EntryTranslation $row): string => Cast::string($row->getAttribute('target_ulid')),
            $this->public($locale)->whereIn('entries.ulid', $ulids)->whereNotNull('routes.path')->get()->all(),
        ));
    }

    /**
     * The pages and posts visitors may read in this language: published, this version of them too, and not a
     * post that the website's plan or a closed document section keeps from them.
     *
     * @return Builder<EntryTranslation>
     */
    private function public(string $locale): Builder
    {
        $rows = $this->entryRows($locale)->where('entries.status', 'published')->where('entry_translations.status', 'published');
        app(HiddenSections::class)->exceptPosts($rows);

        return $rows->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'));
    }

    /**
     * @return Builder<EntryTranslation>
     */
    private function entryRows(string $locale): Builder
    {
        return EntryTranslation::query()
            ->join('entries', 'entries.id', '=', 'entry_translations.entry_id')
            ->leftJoin('routes', fn (JoinClause $join) => $join->on('routes.entry_id', '=', 'entries.id')->where('routes.locale', '=', $locale))
            ->whereIn('entries.type', ['page', 'post'])
            ->whereNull('entries.deleted_at')
            ->where('entry_translations.locale', $locale)
            ->select(['entries.id as target_id', 'entries.ulid as target_ulid', 'entries.type as target_type', 'entry_translations.title as target_title', 'routes.path as target_path']);
    }

    /**
     * @return array{ulid: string, title: string, meta: string, icon: string}
     */
    private function pageRow(EntryTranslation $row): array
    {
        $post = $row->getAttribute('target_type') === 'post';
        $path = $row->getAttribute('target_path');

        return [
            'ulid' => Cast::string($row->getAttribute('target_ulid')),
            'title' => Cast::string($row->getAttribute('target_title')),
            'meta' => __($post ? 'entries.btn_kind_post' : 'entries.btn_kind_page_noun').(is_string($path) ? ' · '.$path : ''),
            'icon' => $post ? 'ri-article' : 'ri-file-text',
        ];
    }

    /**
     * The documents the buttons name, by upper-case row ulid: one query. Files in the Trash, of
     * another site or not documents are left out (gone).
     *
     * @param  list<string>  $ulids
     * @return array<string, array{ulid: string, name: string, meta: string, icon: string}>
     */
    private function files(array $ulids): array
    {
        $ulids = array_values(array_unique(array_map(strtoupper(...), array_filter($ulids, static fn (string $ulid): bool => preg_match(ButtonLink::ULID_PATTERN, $ulid) === 1))));
        if ($ulids === []) {
            return [];
        }

        $found = [];
        $rows = Media::query()->whereIn('mime', ButtonLink::DOCUMENT_MIMES)
            ->whereIn('ulid', $ulids)
            ->get(['ulid', 'storage_key', 'original_filename', 'mime', 'size', 'created_at']);
        foreach ($rows as $media) {
            $found[strtoupper($media->ulid)] = $this->document($media);
        }

        return $found;
    }

    /**
     * @return array{ulid: string, name: string, meta: string, icon: string}
     */
    private function document(Media $media): array
    {
        $date = $media->created_at?->format('d/m/Y');

        return [
            'ulid' => $media->ulid,
            'name' => $media->original_filename ?? basename($media->storage_key),
            'meta' => Media::typeAndSize($media->mime, $media->size).($date !== null ? ' · '.__('entries.btn_file_uploaded', ['date' => $date]) : ''),
            'icon' => self::DOC_ICONS[$media->mime] ?? 'ri-file',
        ];
    }

    /**
     * The parts of the page a button can scroll to: the blocks visitors see with an anchor, named by heading.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, array<array-key, mixed>>  $schemas
     * @return list<array{id: string, label: string, meta: string, icon: string}>
     */
    private function anchors(array $blocks, array $schemas): array
    {
        $anchors = [];
        foreach (HiddenBlocks::visible($blocks) as $block) {
            $props = is_array($block) && is_array($block['props'] ?? null) ? $block['props'] : [];
            $id = $props['anchor_id'] ?? null;
            $type = is_array($block) ? Cast::string($block['type'] ?? '') : '';
            if (! is_string($id) || preg_match(StyleProps::ANCHOR_PATTERN, $id) !== 1 || ! isset($schemas[$type])) {
                continue;
            }
            $heading = trim(Cast::string($props['heading'] ?? $props['title'] ?? ''));
            $anchors[] = [
                'id' => $id,
                'label' => $heading !== '' ? $heading : $type,
                'meta' => ($heading !== '' ? $type.' · ' : '').__('entries.btn_anchor_name', ['id' => $id]),
                'icon' => 'ri-hashtag',
            ];
        }

        return $anchors;
    }
}
