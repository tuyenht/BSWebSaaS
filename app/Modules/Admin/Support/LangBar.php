<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Lang;

/**
 * What the shared language bar (<x-bs-admin::lang-bar>, board 07 «Bài viết / Trang — trình sửa», the
 * same bar on board 09 for products) shows for each of the site's enabled languages: its name, the
 * state of its version, how many of the translatable fields it has filled, and where it opens.
 *
 * The states come from what is already stored, with no column of their own:
 *   source   the site's default language, the one the others translate from;
 *   empty    no version yet, or none of its translatable fields filled (a source without a version
 *            is empty too, and keeps its star);
 *   stale    the source's content changed after this version's content last did (the whole
 *            version is compared, never field by field);
 *   partial  some of the translatable fields filled;
 *   saved    every translatable field filled;
 *   ai       made by «Dịch sang N ngôn ngữ» and not saved from the editor since («AI vừa dịch — chưa
 *            kiểm», Entries\EntryAiTranslation's mark); a stale version stays stale.
 * "Đang dịch…" is never a stored state of a version: it is a live overlay the editor sets on a pill
 * while that language's translate part is pending or running (lang-bar `busy` prop), cleared when the
 * part finishes, fails or is cancelled.
 *
 * A screen reads its rows once per load (and again after it saves), then hands them here.
 */
final class LangBar
{
    public const array KINDS = ['source', 'empty', 'partial', 'stale', 'saved', 'ai'];

    /** More languages than this: the bar draws one selector and its panel, never the pills. */
    public const int PILLS_MAX = 10;

    /** From this many languages the panel has a search box. */
    public const int SEARCH_FROM = 6;

    /** The state of one version (see the class comment). */
    public static function kind(bool $isSource, bool $exists, int $done, int $total, ?CarbonImmutable $mark, ?CarbonImmutable $sourceMark, bool $machine = false): string
    {
        if ($isSource) {
            return $exists ? 'source' : 'empty';
        }
        if (! $exists || $done === 0) {
            return 'empty';
        }
        if ($mark !== null && $sourceMark !== null && $mark->lessThan($sourceMark)) {
            return 'stale';
        }
        if ($machine) {
            return 'ai';
        }

        return $done < $total ? 'partial' : 'saved';
    }

    /** A language's name in the admin's language ("Tiếng Anh"), else its own name ("English"). */
    public static function name(string $code): string
    {
        $key = 'entries.language_'.$code;

        return Lang::has($key) ? (string) __($key) : Locales::label($code);
    }

    /**
     * What the shared unsaved-changes dialog says when a link opens another language's version with
     * changes unsaved (data-ud-*, read by admin-unsaved.js): the words of a switch, from $from to $to.
     * The language bar's links and the full-screen builder's language chips carry them.
     *
     * @return array{data-ud-body: string, data-ud-save: string, data-ud-discard: string}
     */
    public static function switchWords(string $from, string $to): array
    {
        return [
            'data-ud-body' => Cast::string(__('admin.lb.sw_body', ['from' => $from, 'to' => $to])),
            'data-ud-save' => Cast::string(__('admin.lb.sw_save')),
            'data-ud-discard' => Cast::string(__('admin.lb.sw_discard')),
        ];
    }

    /**
     * One item per enabled language, in the site's order.
     *
     * @param  array<string, array{done: int, mark: CarbonImmutable|null, live: bool}>  $rows  the stored versions, by language
     * @param  list<string>  $enabled  the site's enabled languages, in order
     * @param  list<string>  $public  the languages visitors can open
     * @param  Closure(string): string  $href  where a language's version opens
     * @param  list<string>  $machine  the languages whose version AI made and nobody saved since
     * @return list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>
     */
    public static function items(array $rows, array $enabled, string $default, array $public, string $current, int $total, Closure $href, array $machine = []): array
    {
        $sourceMark = $rows[$default]['mark'] ?? null;
        $items = [];
        foreach ($enabled as $code) {
            $row = $rows[$code] ?? null;
            $done = $row['done'] ?? 0;
            $items[] = [
                'code' => $code,
                'label' => self::name($code),
                'kind' => self::kind($code === $default, $row !== null, $done, $total, $row['mark'] ?? null, $sourceMark, in_array($code, $machine, true)),
                'done' => $done,
                'total' => $total,
                'href' => $href($code),
                'current' => $code === $current,
                'source' => $code === $default,
                'public' => in_array($code, $public, true),
                'live' => $row['live'] ?? false,
            ];
        }

        return $items;
    }
}
