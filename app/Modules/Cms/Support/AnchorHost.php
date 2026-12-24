<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Closure;

/**
 * What a block list is drawn in, as far as the places a link can lead to go (PageAnchors): a post (the
 * layout's own headings, its table of contents, the blocks beside and below it) or a page (with a table
 * of contents or without). The post's main category is looked up only when its slots are read.
 */
final readonly class AnchorHost
{
    /** @param  (Closure(): (Taxonomy|null))|null  $category */
    private function __construct(public bool $post, public bool $contents, private ?Closure $category = null) {}

    /** @param  Closure(): (Taxonomy|null)  $category  the post's main category */
    public static function post(Closure $category): self
    {
        return new self(true, true, $category);
    }

    public static function page(?PageKind $kind = null): self
    {
        return new self(false, PageKind::layoutOf($kind) === TemplateCatalog::PAGE_TOC);
    }

    public function category(): ?Taxonomy
    {
        return $this->category === null ? null : ($this->category)();
    }
}
