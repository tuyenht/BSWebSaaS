<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * What one website has, as the caller already knows it: a template is fitted to it
 * (TemplateFitter) and an item it has nothing for is not shown (ItemType::suits()). Holds codes only,
 * never a name, a number or an address. Pure: reads nothing by itself.
 */
final readonly class SiteFacts
{
    /**
     * @param  list<string>  $languages  the public languages
     * @param  string  $default  the default language
     * @param  bool  $cart  a cart really works on the website
     * @param  bool  $categories  at least one product category is shown
     * @param  bool  $tradeSeal  the link of the Ministry of Industry and Trade is filled in
     * @param  bool  $apps  a link to a phone app is filled in
     * @param  bool  $headquarters  the address of the company information is filled in
     * @param  list<string>  $branches  the key of each branch, in order
     * @param  list<string>  $menus  the code of each group of links of the footer menu, in order
     * @param  list<string>  $forms  the ulid of each form, in order
     * @param  string|null  $contactPage  the ulid of the contact page
     * @param  bool  $search  the website's search is on (StorefrontChrome::searchOn())
     */
    public function __construct(
        public array $languages,
        public string $default,
        public bool $cart = false,
        public bool $categories = false,
        public bool $tradeSeal = false,
        public bool $apps = false,
        public bool $headquarters = false,
        public array $branches = [],
        public array $menus = [],
        public array $forms = [],
        public ?string $contactPage = null,
        public bool $search = true,
    ) {}
}
