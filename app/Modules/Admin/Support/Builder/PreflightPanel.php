<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\LangName;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Shared\Support\Cast;

/**
 * «Kiểm tra trước khi đăng» at the top of «Bố cục» in «Trình dựng» (board 27 `pfVM`): a title saying
 * ready or how many errors and items to look at, the first 30 items each tagged «Lỗi» / «Nên xem» (with
 * its language when several are concerned), and the count on the tab. An item of the language open
 * chooses its block; one of another language opens that language's builder on its block.
 *
 * @phpstan-import-type Item from PublishChecklist
 *
 * @phpstan-type PanelItem array{err: bool, tag: string, text: string, pick: int|null, at: string|null, href: string|null}
 * @phpstan-type Panel array{state: 'ok'|'err'|'warn', title: string, parts: string, named: string, what: string, soft: bool, badge: array{n: int, label: string, err: bool}|null, items: list<PanelItem>}
 */
final class PreflightPanel
{
    /** The query the builder reads to choose a block once a language's builder opened from an item. */
    public const string PICK = 'pbsel';

    /**
     * @param  list<Item>  $items  PublishChecklist::check()
     * @param  array<string, string>  $builders  locale → that language's builder address
     * @param  bool  $enforced  whether an error of this language stops the publication (PublishChecklist::enforced())
     * @return Panel
     */
    public static function view(array $items, string $locale, array $builders, bool $enforced = true): array
    {
        $errors = count(array_filter($items, static fn (array $item): bool => $item['level'] === 'err'));
        $looks = count($items) - $errors;
        $several = count(array_unique(array_column($items, 'locale'))) > 1;
        $parts = array_filter([
            $errors > 0 ? Cast::string(__('entries.pf.n_err', ['n' => $errors])) : '',
            $looks > 0 ? Cast::string(__('entries.pf.n_warn', ['n' => $looks])) : '',
        ]);

        // what the second press («Vẫn đăng») is about: `named` in its message, `what` in the line that explains it
        $named = array_filter([
            $errors > 0 ? Cast::string(__('entries.pb.arm_n_err', ['n' => $errors])) : '',
            $looks > 0 ? Cast::string(__('entries.pf.n_warn', ['n' => $looks])) : '',
        ]);
        $here = array_filter($items, static fn (array $item): bool => $item['level'] === 'err' && $item['locale'] === $locale);

        return [
            'named' => implode(' · ', $named),
            'what' => Cast::string(__('entries.pb.arm_what_'.($errors === 0 ? 'warn' : ($looks === 0 ? 'err' : 'both')))),
            // errors that would stop this publication, on a website that does not stop at them
            'soft' => ! $enforced && $here !== [],
            'parts' => implode(' · ', $parts),
            'state' => $items === [] ? 'ok' : ($errors > 0 ? 'err' : 'warn'),
            'title' => Cast::string($items === [] ? __('entries.pf.ready') : __('entries.pf.title', ['parts' => implode(' · ', $parts)])),
            'badge' => $items === [] ? null : [
                'n' => $errors > 0 ? $errors : $looks,
                'label' => Cast::string($errors > 0 ? __('entries.pf.badge_err', ['n' => $errors]) : __('entries.pf.badge_warn', ['n' => $looks])),
                'err' => $errors > 0,
            ],
            'items' => array_map(static function (array $item) use ($locale, $builders, $several): array {
                $here = $item['locale'] === $locale;
                $there = $builders[$item['locale']] ?? null;

                return [
                    'err' => $item['level'] === 'err',
                    'tag' => Cast::string(__($item['level'] === 'err' ? 'entries.pf.tag_err' : 'entries.pf.tag_warn')).($several ? ' · '.LangName::short($item['locale']) : ''),
                    'text' => $item['text'],
                    'pick' => $here ? $item['index'] : null,
                    // the item of the block's list it is about, opened with the block («images.2»)
                    'at' => $here ? ($item['at'] ?? null) : null,
                    'href' => ! $here && $there !== null
                        ? $there.($item['index'] !== null ? (str_contains($there, '?') ? '&' : '?').self::PICK.'='.$item['index'] : '')
                        : null,
                ];
            }, array_slice($items, 0, PublishChecklist::SHOWN)),
        ];
    }

    /**
     * How many items the bar's main button names before it publishes («Vẫn đăng»): every one the title says,
     * an error the website does not stop at included. None while an error of this language stops the
     * publication ($enforced): the editor refuses it and names the errors.
     *
     * @param  list<Item>  $items  PublishChecklist::check()
     */
    public static function toAsk(array $items, string $locale, bool $enforced): int
    {
        $stops = array_filter($items, static fn (array $item): bool => $item['level'] === 'err' && $item['locale'] === $locale);

        return $enforced && $stops !== [] ? 0 : count($items);
    }
}
