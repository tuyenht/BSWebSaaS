<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Data;

/**
 * The look of one website in one language, read out of it as plain values (CopyWebsiteLook): no model and no
 * id another website could be reached by. The keys of the categories are the source's own ids, used only to
 * join `category` of an item, `parent` and the key itself.
 *
 * @phpstan-type Options array{hidden: bool, new_tab: bool, icon: string|null, description: array<string, string>, cta: bool, mega: array{type: 'columns', columns: int}|null, badge: array{kind: string, until: string|null}|null, device: string}
 * @phpstan-type Category array{parent: int|null, vocabulary: string, name: string, slug: string}
 */
final readonly class WebsiteLook
{
    /**
     * @param  array<string, string>  $tokens
     * @param  array<string, mixed>  $decor
     * @param  array<string, bool>  $header
     * @param  list<array{name: string, areas: list<string>, items: list<WebsiteLookItem>}>  $menus
     * @param  array<string, string>  $follows  area → the area whose menu it shows
     * @param  array<int, Category>  $categories  those the items name and the ones above them, a parent before its children
     */
    public function __construct(
        public array $tokens,
        public array $decor,
        public array $header,
        public array $menus,
        public array $follows,
        public array $categories,
    ) {}
}
