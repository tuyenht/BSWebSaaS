<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\HomePages;
use App\Modules\Shared\Support\Cast;

/**
 * «Loại trang» as the admin names it (board 07, the kind list of «Thuộc tính trang»): each kind's name
 * and the name of the layout it gives («Mẫu: …»), in the board's order. One place for the editor's
 * picker, the page list's «Mẫu trang» column and filter, the history and the pending change, so they
 * never name a kind two ways. A page with no kind stored is a plain page («Trang thường»).
 */
final class PageKindNames
{
    /** The board's order: Trang chủ, Trang thường, Giới thiệu, Dịch vụ, Liên hệ, Văn bản pháp lý. */
    public const array ORDER = [PageKind::Home, PageKind::Standard, PageKind::About, PageKind::Service, PageKind::Contact, PageKind::Legal];

    /** A stored kind as the admin reads it: none is a plain page. */
    public static function of(?PageKind $kind): PageKind
    {
        return $kind ?? PageKind::Standard;
    }

    /**
     * The kind a page shows: the one stored, else «Trang chủ» on the website's Home page and «Trang thường»
     * on any other. The Home page stores no kind (so it has one stored form, as a plain page has), and a
     * page that still stores 'home' reads the same.
     */
    public static function shown(Entry $entry): PageKind
    {
        return $entry->page_kind ?? (self::isHome($entry) ? PageKind::Home : PageKind::Standard);
    }

    /**
     * Whether the page is the Home page, from the translations the row already carries (no query), else
     * asked once (HomePages).
     */
    public static function isHome(Entry $entry): bool
    {
        if ($entry->type !== 'page') {
            return false;
        }
        if ($entry->relationLoaded('translations')) {
            return $entry->translations->contains(static fn (EntryTranslation $t): bool => in_array($t->slug, [PathBuilder::HOME_SLUG, ''], true));
        }

        return HomePages::is($entry);
    }

    /** The kind's name («Giới thiệu»). */
    public static function label(?PageKind $kind): string
    {
        return Cast::string(__('entries.kind_'.self::of($kind)->value));
    }

    /** The name of the layout the kind gives («Trang giới thiệu»). */
    public static function template(?PageKind $kind): string
    {
        return Cast::string(__('entries.kind_tpl_'.self::of($kind)->value));
    }

    /** A kind's value as text ('' and anything unknown: a plain page), named by its layout. */
    public static function templateOfValue(mixed $value): string
    {
        return self::template(is_string($value) ? PageKind::tryFrom($value) : null);
    }

    /** A kind's value as text ('' and anything unknown: a plain page), by its name. */
    public static function labelOfValue(mixed $value): string
    {
        return self::label(is_string($value) ? PageKind::tryFrom($value) : null);
    }
}
