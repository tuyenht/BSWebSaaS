<?php

declare(strict_types=1);

namespace App\Modules\Cms\Enums;

use App\Modules\Theme\Rendering\TemplateCatalog;

/**
 * What a page is («Loại trang»): the entries_page_kind_check set, held in entries.page_kind for
 * pages only (a post never carries one). NULL means a plain page (Standard).
 *
 * The page's layout follows its kind and is never picked freely: a legal text (a privacy policy,
 * terms of use) gets the layout with a numbered table of contents built from its H2 headings, every
 * other kind the plain page layout. The home page is still the page at the site's root address,
 * whatever its kind, and draws the plain page layout as before.
 */
enum PageKind: string
{
    case Home = 'home';
    case Standard = 'standard';
    case About = 'about';
    case Service = 'service';
    case Contact = 'contact';
    case Legal = 'legal';

    /** The theme layout a page of this kind draws (TemplateCatalog, role page). */
    public function layout(): string
    {
        return $this === self::Legal ? TemplateCatalog::PAGE_TOC : 'page';
    }

    /** The layout of a page whose kind is $kind; a page with no kind recorded is a plain page. */
    public static function layoutOf(?self $kind): string
    {
        return ($kind ?? self::Standard)->layout();
    }

    /**
     * The kind as stored: a plain page is stored as no kind (null), so «Trang thường» is one value in
     * the database, never two.
     */
    public static function stored(?self $kind): ?self
    {
        return $kind === self::Standard ? null : $kind;
    }

    /**
     * The template_override a page of this kind keeps beside it: the layout with a table of contents for
     * a legal text, none for every other kind. Code that still reads that column (an older release after
     * a rollback, the page_kind migration's down()) then draws the layout the kind gives.
     */
    public static function templateOf(?self $kind): ?string
    {
        return $kind === self::Legal ? TemplateCatalog::PAGE_TOC : null;
    }
}
