<?php

declare(strict_types=1);

namespace App\Modules\Admin\Navigation;

use Illuminate\Http\Request;

/**
 * The place of the open screen in the side menu, as the screen itself says it: which content section's
 * group, and which entry in it. An address such as /content/{ulid}/edit names no section, while the
 * screen has read one; a full-page component is drawn before its layout, so AdminNav hears it in time.
 *
 * Scoped, and heard only on the request it was said on: a place never reaches another page.
 */
final class MenuPlace
{
    /** «Thêm mới» */
    public const string CREATE = 'create';

    /** «Danh sách» */
    public const string LISTING = 'list';

    /** «Chuyên mục» */
    public const string TAXONOMY = 'taxonomy';

    /** The browser event (section, child) a screen sends when its place changes while the page stays (resources/js/admin-nav.js). */
    public const string MOVED = 'bs-nav-place';

    private ?Request $saidOn = null;

    private ?string $section = null;

    private string $child = self::LISTING;

    /**
     * @param  string|null  $section  a content section's key; null = the website's pages section. A key the
     *                                menu does not show marks nothing.
     * @param  self::CREATE|self::LISTING|self::TAXONOMY  $child
     */
    public function put(?string $section, string $child): void
    {
        $this->saidOn = request();
        $this->section = $section;
        $this->child = $child;
    }

    /** Whether the screen of this request said its place. */
    public function said(): bool
    {
        return $this->saidOn !== null && $this->saidOn === request();
    }

    /** The entry said for the section with $key ($pages: it is the website's pages section), or null. */
    public function in(string $key, bool $pages = false): ?string
    {
        return $this->said() && ($this->section === $key || ($this->section === null && $pages)) ? $this->child : null;
    }
}
