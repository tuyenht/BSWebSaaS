<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Cms\Enums\PageKind;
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
