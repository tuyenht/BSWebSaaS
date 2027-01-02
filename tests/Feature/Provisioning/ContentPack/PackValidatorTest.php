<?php

use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Provisioning\ContentPack\PackReader;
use App\Modules\Provisioning\ContentPack\PackValidator;
use Tests\Fixtures\ContentPacks;

/*
 * What the pack validator refuses before any planning: a link or redirect that would leave the
 * site, a setting outside the groups the loader is meant to write, and a profile field the loader
 * could never write as given.
 */

beforeEach(function (): void {
    $this->folder = ContentPacks::use();
});

afterEach(fn () => ContentPacks::cleanup());

/** @return list<string> */
function cpProblems(): array
{
    return app(PackValidator::class)->validate(app(PackReader::class)->read('demo-co'), 'demo-co');
}

it('accepts the fixture pack as it is', function (): void {
    expect(cpProblems())->toBe([]);
});

it('refuses a redirect whose target is not a path on the site', function (string $to): void {
    ContentPacks::item($this->folder, 'redirects.json', 'redirect:vi:/trang-cu', fn (array $item): array => ['to' => $to] + $item);

    expect(implode("\n", cpProblems()))->toContain('redirect:vi:/trang-cu: to must be');
})->with([
    'protocol-relative' => ['//evil.example/x'],
    'backslash host' => ['/\evil.example'],
    'backslash later' => ['/a\b'],
    'a full link' => ['https://evil.example/x'],
    'a link inside the path' => ['/go?next=https://evil.example'],
    'whitespace' => ['/x y'],
    'a tab' => ["/x\ty"],
    'a control character' => ["/x\x01"],
    'no leading slash' => ['gioi-thieu'],
]);

it('refuses a redirect from something that is not a path on the site', function (): void {
    ContentPacks::edit($this->folder, 'redirects.json', fn (array $data): array => ['items' => [['key' => 'redirect:vi://evil.example', 'to' => '/', 'status' => 301]]]);

    expect(implode("\n", cpProblems()))->toContain('redirect:vi://evil.example: a redirect key is');
});

it('refuses a menu link that leaves the site or is not a web link', function (string $url): void {
    ContentPacks::item($this->folder, 'menus.json', 'menu:primary', function (array $menu) use ($url): array {
        $menu['items'][] = ['label' => ['vi' => 'Ngoài'], 'url' => $url];

        return $menu;
    });

    expect(implode("\n", cpProblems()))->toContain('url is not a safe link');
})->with([
    'protocol-relative' => ['//evil.example/x'],
    'backslash host' => ['/\evil.example'],
    'a link inside the path' => ['/go?next=https://evil.example'],
    'leading space' => [' /gioi-thieu'],
    'a script' => ['javascript:alert(1)'],
    'mail' => ['mailto:a@b.test'],
]);

it('keeps accepting a menu link to a site path, an http(s) site, or #', function (string $url): void {
    ContentPacks::item($this->folder, 'menus.json', 'menu:primary', function (array $menu) use ($url): array {
        $menu['items'][] = ['label' => ['vi' => 'Liên kết'], 'url' => $url];

        return $menu;
    });

    expect(cpProblems())->toBe([]);
})->with(['/gioi-thieu', 'https://baoson.net', 'http://example.test/a?b=c', '#']);

it('refuses a block link that leaves the site or is not a web link, and checks phone and email as such', function (string $type, array $props, string $message): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', function (array $page) use ($type, $props): array {
        $page['body']['vi'][] = ['type' => $type, 'props' => $props];

        return $page;
    });

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'protocol-relative button' => ['cta', ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => '//evil.example/x'], 'button_url must be a site path'],
    'backslash button' => ['cta', ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => '/\evil.example'], 'button_url must be a site path'],
    'a mail button' => ['cta', ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => 'mailto:a@b.test'], 'button_url must be a site path'],
    'a hash button' => ['cta', ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => '#'], 'button_url must be a site path'],
    'a partner logo link' => ['partners', ['heading' => 'Đối tác', 'logos' => [['name' => 'A', 'url' => '//evil.example']]], 'url must be a site path'],
    'a phone that is no number' => ['contact', ['heading' => 'Liên hệ', 'phone' => 'gọi đi'], 'phone must be a phone number'],
    'an email that is no address' => ['contact', ['heading' => 'Liên hệ', 'email' => 'javascript:alert(1)'], 'email must be an email address'],
]);

it('keeps accepting block links to a site path or an http(s) site, and a real phone and email', function (): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', function (array $page): array {
        $page['body']['vi'][] = ['type' => 'cta', 'props' => ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => '/lien-he']];
        $page['body']['vi'][] = ['type' => 'partners', 'props' => ['heading' => 'Đối tác', 'logos' => [['name' => 'A', 'url' => 'https://a.example']]]];
        $page['body']['vi'][] = ['type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'phone' => '0900 000 000', 'email' => 'hello@demo.test']];

        return $page;
    });

    expect(cpProblems())->toBe([]);
});

it('refuses a setting or profile link that leaves the site or is not a web link', function (string $file, string $key, Closure $change, string $message): void {
    ContentPacks::item($this->folder, $file, $key, $change);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'a brand link' => ['settings.json', 'setting:general.brand', fn (array $item): array => ['value' => $item['value'] + ['website_url' => '//evil.example']] + $item, "setting:general.brand: 'website_url' must be a site path"],
    'a nested brand link' => ['settings.json', 'setting:general.brand', fn (array $item): array => ['value' => $item['value'] + ['links' => ['shop' => ['href' => '/\evil.example']]]] + $item, "setting:general.brand: 'links.shop.href' must be a site path"],
    'a social profile' => ['settings.json', 'profile', fn (array $item): array => ['fields' => $item['fields'] + ['social_links' => ['facebook' => 'javascript:alert(1)']]] + $item, "profile: 'social_links' has a value of the wrong shape"],
    'a social profile on the site' => ['settings.json', 'profile', fn (array $item): array => ['fields' => $item['fields'] + ['social_links' => ['facebook' => '/trang']]] + $item, "profile: 'social_links' has a value of the wrong shape"],
    'the trade ministry link' => ['settings.json', 'profile', fn (array $item): array => ['fields' => $item['fields'] + ['moit_url' => '//evil.example']] + $item, "profile: 'moit_url' has a value of the wrong shape"],
]);

it('refuses a block the admin would refuse, with the plain message', function (array $value, array $messages): void {
    cpAddSetting($this->folder, 'setting:storefront.layout_blocks', $value);

    expect(cpProblems())->toBe($messages);
})->with([
    'an unknown block type' => [
        ['post_aside' => ['vi' => ['blocks' => [['type' => 'no-such-block', 'props' => []]]]]],
        ["setting:storefront.layout_blocks: 'post_aside' (vi): The \"no-such-block\" block is not supported."],
    ],
    'a javascript link in a block' => [
        ['post_aside' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Hi', 'button_label' => 'Go', 'button_url' => 'javascript:alert(1)']]]]]],
        [
            "setting:storefront.layout_blocks: 'post_aside.vi.blocks.0.props.button_url' must be a site path (/…, never //host, a backslash or a space) or an http(s) link.",
            "setting:storefront.layout_blocks: 'post_aside' (vi): A link in the \"Call to action\" block is not valid.",
            "setting:storefront.layout_blocks: 'post_aside' (vi): block 1 (cta): button_url must be a site path (/…, never //host, a backslash or a space) or an http(s) link.",
        ],
    ],
    'a library picture by id in a block' => [
        ['post_aside' => ['vi' => ['blocks' => [['type' => 'about', 'props' => ['heading' => 'Hi', 'image_url' => 7]]]]]],
        [
            "setting:storefront.layout_blocks: 'post_aside.vi.blocks.0.props.image_url' must be a site path (/…, never //host, a backslash or a space) or an http(s) link.",
            "setting:storefront.layout_blocks: 'post_aside' (vi): block 1 (about) names a library picture or file by id or key; a block slot of a pack cannot reference media.",
        ],
    ],
    'a library file by key in a block' => [
        ['post_aside' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'Hi', 'button_label' => 'Go', 'button_url_do' => ['k' => 'file', 'file' => 'docs/brochure.pdf']]]]]]],
        [
            // a key is refused by its shape now, before any file is looked for
            "setting:storefront.layout_blocks: 'post_aside' (vi): A link in the \"Call to action\" block is not valid.",
            "setting:storefront.layout_blocks: 'post_aside' (vi): block 1 (cta) names a library picture or file by id or key; a block slot of a pack cannot reference media.",
        ],
    ],
]);

it('accepts a managed heading decoration whose custom colour is left to the live value', function (): void {
    cpAddSetting($this->folder, 'setting:theme.heading_decor', ['color' => 'custom'], ['managed_keys' => ['color']]);

    expect(cpProblems())->toBe([]);
});
it('refuses a list or post layout that is not a layout of the theme', function (string $field): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, $field => 'khong-co']);

    expect(implode("\n", cpProblems()))->toContain("tax:post_cat/tin-tuc: {$field} is not a layout name.");
})->with(['list_template', 'detail_template']);

it('refuses a layout that cannot render a post as the detail layout of a category', function (string $layout): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'detail_template' => $layout]);

    expect(implode("\n", cpProblems()))->toContain('tax:post_cat/tin-tuc: detail_template must be a post layout, or @parent.');
})->with(['category', 'product']);

it('accepts the follow-the-parent value and the job pair as category layouts', function (): void {
    ContentPacks::edit($this->folder, 'taxonomies.json', fn (array $data): array => ['items' => [...$data['items'],
        ['key' => 'tax:post_cat/tuyen-dung', 'name' => ['vi' => 'Tuyển dụng'], 'list_template' => 'grid-job', 'detail_template' => 'job'],
        ['key' => 'tax:post_cat/tuyen-dung/ha-noi', 'parent' => 'tax:post_cat/tuyen-dung', 'name' => ['vi' => 'Hà Nội'], 'list_template' => '@parent', 'detail_template' => '@parent'],
    ]]);

    expect(cpProblems())->toBe([]);
});

it('refuses a list layout that does not fit the kind of category', function (): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'list_template' => 'job']);

    expect(implode("\n", cpProblems()))->toContain('tax:post_cat/tin-tuc: list_template must be a list layout');
});

it('writes only the setting groups the loader is meant for', function (string $key): void {
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => $key, 'value' => ['pattern' => 'flat']]]]);

    expect(implode("\n", cpProblems()))->toContain("{$key}: the loader writes only");
})->with(['setting:permalinks.posts', 'setting:permalinks.products', 'setting:storefront.other', 'setting:mail.smtp']);

it('refuses null for a localized profile field (leaving the field out keeps the live text)', function (): void {
    ContentPacks::item($this->folder, 'settings.json', 'profile', fn (array $item): array => ['localized' => $item['localized'] + ['tagline' => null]] + $item);

    expect(implode("\n", cpProblems()))->toContain('profile: tagline must be a language map');
});

it('lets a product category of a pack take any theme layout as its detail layout', function (string $layout): void {
    ContentPacks::edit($this->folder, 'taxonomies.json', function (array $data) use ($layout): array {
        $copy = collect($data['items'])->firstWhere('key', 'tax:post_cat/tin-tuc');
        $data['items'][] = [...$copy, 'key' => 'tax:product_cat/tin-tuc', 'detail_template' => $layout];

        return $data;
    });

    expect(implode("\n", cpProblems()))->not->toContain('detail_template');
})->with(['product', 'category']);

/** Add a setting item to the copied pack's settings.json. */
function cpAddSetting(string $folder, string $key, array $value, array $extra = []): void
{
    ContentPacks::edit($folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => $key, 'value' => $value] + $extra]]);
}

it('accepts a heading decoration, floating contact buttons and block slots written as the admin writes them', function (): void {
    cpAddSetting($this->folder, 'setting:theme.heading_decor', ['style' => 'gear', 'color' => '600', 'width' => 'wide']);
    cpAddSetting($this->folder, 'setting:storefront.floating_contact', [
        'enabled' => true, 'theme' => 'vertical', 'position' => 'right',
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0900 000 000'], ['key' => 'zalo', 'on' => true, 'value' => '0900000000'], ['key' => 'maps', 'on' => true, 'value' => 'https://maps.google.com/?q=x']],
        'phone_bar' => ['enabled' => true, 'cta' => ['label' => ['vi' => 'Yêu cầu báo giá'], 'url' => '/lien-he']],
    ]);
    cpAddSetting($this->folder, 'setting:storefront.layout_blocks', ['post_aside' => ['vi' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Cần tư vấn?']]]]]]]);

    expect(cpProblems())->toBe([]);
});

it('refuses a heading decoration the admin would refuse', function (array $value, string $message): void {
    cpAddSetting($this->folder, 'setting:theme.heading_decor', $value);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'a shape that is not the platform\'s' => [['style' => 'skull'], "setting:theme.heading_decor: 'style' is not accepted"],
    'a colour that is not hex' => [['style' => 'gear', 'color' => 'custom', 'custom_color' => 'red'], "'custom_color' is not accepted"],
    'an unknown field' => [['style' => 'gear', 'glow' => true], "'glow' is not accepted"],
    'a mask picture' => [['mask_media' => 'a/b.png'], 'mask_media is a picture of the site'],
    'a mask picture by its row' => [['mask_ulid' => '01JD6Q5Z8R3W4X2Y1V0T9S8R7Q'], 'mask_ulid is a picture of the site'],
    'an empty value' => [[], 'value must not be empty'],
]);

it('refuses floating contact channels the storefront would drop or that are unsafe', function (array $value, string $message): void {
    cpAddSetting($this->folder, 'setting:storefront.floating_contact', $value);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'javascript in a web link' => [['enabled' => true, 'channels' => [['key' => 'youtube', 'on' => true, 'value' => 'javascript:alert(1)']]], "channel 'youtube': 'value' is not a valid url"],
    'a protocol-relative link' => [['enabled' => true, 'channels' => [['key' => 'maps', 'on' => true, 'value' => '//evil.example/x']]], "channel 'maps': 'value' is not a valid url"],
    'a javascript custom link' => [['enabled' => true, 'channels' => [['key' => 'c1', 'on' => true, 'value' => 'javascript:alert(1)', 'icon' => 'ri-global-line', 'name' => 'X']]], "channel 'c1': 'value' is not a valid custom"],
    'a phone that is not a number' => [['enabled' => true, 'channels' => [['key' => 'phone', 'on' => true, 'value' => 'gọi tôi']]], "channel 'phone': 'value' is not a valid phone"],
    'an unknown channel' => [['enabled' => true, 'channels' => [['key' => 'icq', 'on' => true, 'value' => '1']]], "channel 1: 'key' must be one of"],
    'a channel listed twice' => [['enabled' => true, 'channels' => [['key' => 'phone', 'on' => false, 'value' => ''], ['key' => 'phone', 'on' => false, 'value' => '']]], "channel 'phone': the channel is listed twice"],
    'an unknown theme' => [['enabled' => true, 'theme' => 'diagonal'], "'theme' must be one of"],
    'a label in a language the pack lacks' => [['enabled' => true, 'channels' => [['key' => 'phone', 'on' => true, 'value' => '0900000000', 'tips' => ['en' => 'Call']]]], 'tips.en must be a label'],
    'a field of its own' => [['enabled' => true, 'script' => 'x'], "'script' is not a floating-contact field"],
    'a phone bar that is not an object' => [['enabled' => true, 'phone_bar' => true], "'phone_bar' must be"],
    'a phone bar cell with an unsafe link' => [['enabled' => true, 'phone_bar' => ['enabled' => true, 'cta' => ['label' => ['vi' => 'Báo giá'], 'url' => 'javascript:alert(1)']]], "'phone_bar.cta.url' must be a safe link"],
    'a phone bar cell in a language the pack lacks' => [['enabled' => true, 'phone_bar' => ['enabled' => true, 'cta' => ['label' => ['en' => 'Quote'], 'url' => '/lien-he']]], "'phone_bar.cta.label.en' must be a text"],
    'a phone bar cell with no text' => [['enabled' => true, 'phone_bar' => ['enabled' => true, 'cta' => ['label' => [], 'url' => '/lien-he']]], "'phone_bar.cta.label' needs a text"],
]);

it('refuses block slots the admin would refuse', function (array $value, string $message): void {
    cpAddSetting($this->folder, 'setting:storefront.layout_blocks', $value);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'an unknown slot' => [['sidebar' => ['vi' => ['blocks' => []]]], "'sidebar' is not a block slot"],
    'a language the pack lacks' => [['post_aside' => ['en' => ['blocks' => []]]], 'the pack does not list this language'],
    'a block type that belongs in no side slot' => [['after_list' => ['vi' => ['blocks' => [['type' => 'recent_posts', 'props' => []]]]]], 'does not belong in this slot'],
    'blocks that are not a list' => [['post_aside' => ['vi' => ['blocks' => ['x' => 1]]]], 'needs {"blocks"'],
    'too many tabs' => [['product_tabs' => ['vi' => ['blocks' => array_fill(0, 4, ['type' => 'richtext', 'props' => ['paragraphs' => ['x']]])]]], 'holds at most 3 blocks'],
]);

it('refuses a page parent that is no other page, the home page, the page itself, or a pack page listed later', function (mixed $parent, string $message): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/', fn (array $page): array => ['parent' => $parent === 'later' ? 'page:/gioi-thieu' : $parent] + $page);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'a category' => ['tax:post_cat/dich-vu', 'page:/: parent must be the key of another page'],
    'not a string' => [7, 'page:/: parent must be the key of another page'],
    'the home page' => ['page:/', 'page:/: parent must be the key of another page'],
    'a pack page listed later' => ['later', 'page:/: its parent page:/gioi-thieu must come earlier in pages.json.'],
]);

it('refuses a page that names itself as its parent', function (): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', fn (array $page): array => ['parent' => 'page:/gioi-thieu'] + $page);

    expect(cpProblems())->toContain('page:/gioi-thieu: a page cannot be its own parent.');
});

it('accepts a page parent listed earlier in the pack, a page outside it (the plan checks the site), and null', function (?string $parent): void {
    ContentPacks::edit($this->folder, 'pages.json', function (array $data) use ($parent): array {
        $data['items'][] = ['key' => 'page:/doi-ngu', 'parent' => $parent, 'verified' => true, 'status' => 'published',
            'title' => ['vi' => 'Đội ngũ'], 'body' => ['vi' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Đội ngũ.']]]]]];

        return $data;
    });

    expect(cpProblems())->toBe([]);
})->with(['page:/gioi-thieu', 'page:/ngoai-goi', null]);

/** Adds a media slot whose file holds $bytes. */
function cpAddSlot(string $folder, array $slot, string $file, string $bytes): void
{
    file_put_contents($folder.'/'.$file, $bytes);
    ContentPacks::edit($folder, 'media.json', function (array $media) use ($slot, $file): array {
        $media['slots'][] = $slot + ['file' => $file];

        return $media;
    });
}

it('accepts a PDF in a document slot', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', "%PDF-1.4\n%%EOF\n");

    expect(cpProblems())->toBe([]);
});

it('refuses a file named .pdf that is not a PDF, in a document slot', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', (string) file_get_contents($this->folder.'/media/header.png'));

    expect(implode("\n", cpProblems()))->toContain("media slot 'profile': media/profile.pdf is missing or not a PDF document.");
});

it('refuses a PDF in an image slot', function (?string $kind): void {
    cpAddSlot($this->folder, ['slot' => 'banner'] + ($kind === null ? [] : ['kind' => $kind]), 'media/banner.pdf', "%PDF-1.4\n%%EOF\n");

    expect(implode("\n", cpProblems()))->toContain("media slot 'banner': media/banner.pdf is missing or not a JPEG/PNG/WebP image.");
})->with(['no kind' => [null], 'kind image' => ['image']]);

it('refuses a slot kind other than image or document', function (): void {
    cpAddSlot($this->folder, ['slot' => 'clip', 'kind' => 'video'], 'media/clip.pdf', "%PDF-1.4\n%%EOF\n");

    expect(implode("\n", cpProblems()))->toContain("media slot 'clip': kind is image or document.");
});

it('refuses a document slot used where an image goes', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', "%PDF-1.4\n%%EOF\n");
    ContentPacks::edit($this->folder, 'media.json', function (array $media): array {
        foreach ($media['slots'] as $i => $slot) {
            if ($slot['slot'] === 'header') {
                $media['slots'][$i] = ['slot' => 'header', 'kind' => 'document', 'file' => 'media/profile.pdf'];
            }
        }

        return $media;
    });

    expect(implode("\n", cpProblems()))->toContain("media slot 'header' is a document, not an image.");
});

it('refuses a file over the media library\'s upload limit', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', "%PDF-1.4\n".str_repeat('0', UploadMedia::MAX_KB * 1024));

    expect(implode("\n", cpProblems()))->toContain("media slot 'profile': media/profile.pdf is 10.0 MB; the media library takes files up to 10 MB.");
});

/** Adds a call to action to the about page whose button downloads $slot, its label followed by the file's type and size. */
function cpAddFileButton(string $folder, string $slot): void
{
    ContentPacks::item($folder, 'pages.json', 'page:/gioi-thieu', function (array $page) use ($slot): array {
        $page['body']['vi'][] = ['type' => 'cta', 'props' => [
            'heading' => 'Hồ sơ năng lực',
            'button_label' => ['text' => 'Tải hồ sơ', 'type_and_size_of' => $slot],
            'button_url_do' => ['k' => 'file', 'file' => ['media' => $slot]],
        ]];

        return $page;
    });
}

it('accepts a page button that downloads a document slot', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', "%PDF-1.4\n%%EOF\n");
    cpAddFileButton($this->folder, 'profile');

    expect(cpProblems())->toBe([]);
});

it('refuses a download button that names an image slot or a slot media.json does not list', function (): void {
    cpAddFileButton($this->folder, 'header');
    cpAddFileButton($this->folder, 'brochure');

    expect(implode("\n", cpProblems()))->toContain("page:/gioi-thieu: media slot 'header' is an image, not a document.")
        ->toContain("page:/gioi-thieu: document slot 'brochure' is not in media.json.");
});

it('refuses a page button that names a library file by its row or its key instead of a document slot', function (array $do, string $problem): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', function (array $page) use ($do): array {
        $page['body']['vi'][] = ['type' => 'cta', 'props' => ['heading' => 'Hồ sơ năng lực', 'button_label' => 'Tải hồ sơ', 'button_url_do' => $do]];

        return $page;
    });

    expect(implode("\n", cpProblems()))->toContain('page:/gioi-thieu: body (vi): '.$problem);
})->with([
    'by its row' => [['k' => 'file', 'media' => '01JD6Q5Z8R3W4X2Y1V0T9S8R7Q'], 'A button points to a file that is not in this website’s library.'],
    // refused by its shape now, whether or not the library has the file
    'by its key' => [['k' => 'file', 'file' => 's/library/brochure.pdf'], 'A link in the "Call to action" block is not valid.'],
]);

it('refuses a download button outside a page or post body', function (): void {
    cpAddSlot($this->folder, ['slot' => 'profile', 'kind' => 'document'], 'media/profile.pdf', "%PDF-1.4\n%%EOF\n");
    cpAddSetting($this->folder, 'setting:storefront.layout_blocks', ['post_aside' => ['vi' => ['blocks' => [['type' => 'consult', 'props' => [
        'heading' => 'Hồ sơ năng lực',
        'button_label' => 'Tải hồ sơ',
        'button_url_do' => ['k' => 'file', 'file' => ['media' => 'profile']],
    ]]]]]]);

    expect(implode("\n", cpProblems()))->toContain('setting:storefront.layout_blocks: a file download button is supported only in a page or post body.');
});

/** Adds a footer setting holding the given factories to the fixture pack. */
function cpFooter(string $folder, array $factories): void
{
    ContentPacks::edit($folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => 'setting:storefront.footer', 'value' => ['factories' => $factories]]]]);
}

it('accepts two hundred branches with their map and picture, the footer showing the first six', function (): void {
    $factories = array_map(fn (int $n): array => ['key' => "nha-may-{$n}", 'title' => ['vi' => "Nhà máy {$n}"], 'lat' => 21.0655337, 'lng' => 105.556209, 'approximate' => true], range(1, 200));
    $factories[1] += ['image_media_id' => ['media' => 'about'], 'map_query' => 'Xưởng mẫu, Hà Nội', 'map_url' => 'https://maps.google.com/?q=2'];
    $factories[8] += ['map_url' => 'https://maps.google.com/?q=9'];
    cpFooter($this->folder, $factories);

    expect(cpProblems())->toBe([]);
});

it('refuses a branch list the settings check refuses', function (array $change, string $problem): void {
    $factories = [['key' => 'nha-may-1', 'title' => ['vi' => 'Nhà máy 1']], ['key' => 'nha-may-2', 'title' => ['vi' => 'Nhà máy 2']]];
    $factories[1] = array_replace($factories[1], $change);
    cpFooter($this->folder, $factories);

    expect(implode("\n", cpProblems()))->toContain($problem);
})->with([
    'a duplicate key' => [['key' => 'nha-may-1'], "setting:storefront.footer: 'factories.1.key' is not accepted (key_duplicate)"],
    'an unknown key' => [['embed' => '<iframe>'], "setting:storefront.footer: 'factories.1.embed' is not accepted (field_invalid)"],
    'a title only in another language' => [['title' => ['en' => 'Plant 2']], "setting:storefront.footer: a factory would be dropped in 'vi'"],
    'a latitude out of range' => [['lat' => -91, 'lng' => 105], "setting:storefront.footer: 'factories.1.lat' is not accepted (lat_invalid)"],
    'a picture given as a key' => [['image_media_id' => 's/library/about-a4262e1c9bcb.webp'], 'setting:storefront.footer: factory 2 image_media_id must be an image reference'],
    'a picture given as an id' => [['image_media_id' => 12], 'setting:storefront.footer: factory 2 image_media_id must be an image reference'],
    'a picture slot not in media.json' => [['image_media_id' => ['media' => 'nowhere']], "setting:storefront.footer: image slot 'nowhere' is not in media.json"],
]);

it('refuses the mark of a website that only saved its places, and still checks the footer beside it', function (): void {
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => 'setting:storefront.footer', 'value' => ['places_only' => true, 'copyright' => ['start_year' => 'năm nay']]]]]);

    $problems = implode("\n", cpProblems());
    expect($problems)->toContain("setting:storefront.footer: 'places_only' is the website's own mark")->and($problems)->toContain('copyright.start_year is not a year');
});

it('refuses the mark of who saved the header or footer, and still checks what is beside it', function (string $part, array $beside, string $problem): void {
    $mark = ['saved_as' => ['by' => 1, 'platform' => false, 'at' => '2026-01-01T00:00:00+00:00']];
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => "setting:storefront.{$part}", 'value' => $mark + $beside]]]);

    $problems = implode("\n", cpProblems());
    expect($problems)->toContain("setting:storefront.{$part}: 'saved_as' is the website's own mark")->and($problems)->toContain($problem);
})->with([
    'the header' => ['header', ['top_bar' => ['items' => [['kind' => 'phone', 'text' => '0901 234 567', 'sync' => 'yes']]]], "has a 'sync' that is not true or false"],
    'the footer' => ['footer', ['copyright' => ['start_year' => 'năm nay']], 'copyright.start_year is not a year'],
]);

it('reports a bad picture and a bad branch list in the same run', function (): void {
    cpFooter($this->folder, [
        ['key' => 'nha-may-1', 'title' => ['vi' => 'Nhà máy 1'], 'image_media_id' => 12],
        ['key' => 'nha-may-1', 'title' => ['vi' => 'Nhà máy 2']],
    ]);

    $problems = implode("\n", cpProblems());
    expect($problems)->toContain('factory 1 image_media_id must be an image reference')
        ->and($problems)->toContain("'factories.1.key' is not accepted (key_duplicate)");
});

it('refuses a branch more than two hundred', function (): void {
    cpFooter($this->folder, array_map(fn (int $n): array => ['key' => "nha-may-{$n}", 'title' => "Nhà máy {$n}"], range(1, 201)));

    expect(implode("\n", cpProblems()))->toContain("'factories' is not accepted (branches_too_many)");
});

it('refuses a category intro picture that is not an image reference', function (mixed $cover): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'cover' => $cover]);

    expect(implode("\n", cpProblems()))->toContain('tax:post_cat/tin-tuc: cover must be an image reference');
})->with(['a path' => ['s/library/a.webp'], 'a list' => [['about']], 'an extra key' => [['media' => 'about', 'x' => 1]]]);

it('refuses a category intro that is not a language map of text within the limit', function (mixed $description, string $message): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'description' => $description]);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'plain text' => ['Giới thiệu', 'description must be a language map'],
    'a number' => [['vi' => 5], 'description (vi) must be text'],
    'a language the pack does not list' => [['xx' => 'a'], 'description has a language the pack does not list (xx)'],
    'too long' => [['vi' => str_repeat('a', 1001)], 'description (vi) is longer than 1000 characters'],
]);

it('accepts a category intro that is empty or null, which clears it', function (mixed $text): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'description' => ['vi' => $text], 'cover' => ['media' => 'about']]);

    expect(cpProblems())->toBe([]);
})->with(['empty' => [''], 'null' => [null]]);

it('accepts the site’s Cloudflare Web Analytics token in the shape the storefront prints', function (): void {
    cpAddSetting($this->folder, 'setting:storefront.web_analytics', ['cloudflare_token' => '0123456789abcdef0123456789abcdef']);

    expect(cpProblems())->toBe([]);
});

it('refuses a Cloudflare Web Analytics token the storefront would not print', function (array $value, string $message): void {
    cpAddSetting($this->folder, 'setting:storefront.web_analytics', $value);

    expect(implode("\n", cpProblems()))->toContain($message);
})->with([
    'no token' => [['other' => 'x'], "setting:storefront.web_analytics: 'cloudflare_token' must be the 32-character site token"],
    'an extra field' => [['cloudflare_token' => '0123456789abcdef0123456789abcdef', 'script' => 'x'], "setting:storefront.web_analytics: 'script' is not a web-analytics field"],
    'upper-case hex' => [['cloudflare_token' => '0123456789ABCDEF0123456789ABCDEF'], "'cloudflare_token' must be the 32-character site token"],
    'too short' => [['cloudflare_token' => '0123456789abcdef'], "'cloudflare_token' must be the 32-character site token"],
    'not a string' => [['cloudflare_token' => 123], "'cloudflare_token' must be the 32-character site token"],
    'an injection attempt' => [['cloudflare_token' => 'abc"></script><script>'], "'cloudflare_token' must be the 32-character site token"],
]);

it('accepts a short card label on a category and a byline on a post, one line of plain text each', function (): void {
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => [...$item, 'card_label' => ['vi' => 'Bản tin'], 'seo_title' => ['vi' => 'Tin tức | Công ty A'], 'seo_description' => ['vi' => 'Tin mới của Công ty A.']]);
    ContentPacks::item($this->folder, 'posts.json', 'post:ra-mat-website', fn (array $item): array => [...$item, 'author' => ['vi' => 'Phòng Kỹ thuật']]);

    expect(cpProblems())->toBe([]);
});

it('refuses a card label or a byline that is too long, holds tags or is not text', function (string $file, string $key, string $field, mixed $value, string $problem): void {
    ContentPacks::item($this->folder, $file, $key, fn (array $item): array => [...$item, $field => ['vi' => $value]]);

    expect(implode("\n", cpProblems()))->toContain($problem);
})->with([
    'a label over 40 characters' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'card_label', str_repeat('a', 41), 'tax:post_cat/tin-tuc: card_label (vi) is longer than 40 characters.'],
    'a label with a tag' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'card_label', '<b>Tin</b>', 'tax:post_cat/tin-tuc: card_label (vi) must be one line of plain text'],
    'a label on two lines' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'card_label', "Tin\ntức", 'tax:post_cat/tin-tuc: card_label (vi) must be one line of plain text'],
    'a Google title over 255 characters' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'seo_title', str_repeat('a', 256), 'tax:post_cat/tin-tuc: seo_title (vi) is longer than 255 characters.'],
    'a Google description on two lines' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'seo_description', "Tin\ntức", 'tax:post_cat/tin-tuc: seo_description (vi) must be one line'],
    'a Google title with spaces at the ends' => ['taxonomies.json', 'tax:post_cat/tin-tuc', 'seo_title', ' Tin tức ', 'tax:post_cat/tin-tuc: seo_title (vi) must be one line'],
    'a byline over 80 characters' => ['posts.json', 'post:ra-mat-website', 'author', str_repeat('a', 81), 'post:ra-mat-website: author (vi) is longer than 80 characters.'],
    'a byline with a tag' => ['posts.json', 'post:ra-mat-website', 'author', 'Phòng <i>Kỹ thuật</i>', 'post:ra-mat-website: author (vi) must be one line of plain text'],
    'a byline that is not text' => ['posts.json', 'post:ra-mat-website', 'author', 12, 'post:ra-mat-website: author (vi) must be text.'],
]);

it('accepts a focus keyword on a page and a post, one line of plain text each', function (): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', fn (array $item): array => [...$item, 'focus_keyword' => ['vi' => 'gia công CNC theo yêu cầu']]);
    ContentPacks::item($this->folder, 'posts.json', 'post:ra-mat-website', fn (array $item): array => [...$item, 'focus_keyword' => ['vi' => 'ra mắt website']]);

    expect(cpProblems())->toBe([]);
});

it('refuses a focus keyword that is too long, holds tags or is not text', function (mixed $value, string $problem): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', fn (array $item): array => [...$item, 'focus_keyword' => ['vi' => $value]]);

    expect(implode("\n", cpProblems()))->toContain($problem);
})->with([
    'over 120 characters' => [str_repeat('a', 121), 'page:/gioi-thieu: focus_keyword (vi) is longer than 120 characters.'],
    'with a tag' => ['gia công <b>CNC</b>', 'page:/gioi-thieu: focus_keyword (vi) must be one line of plain text'],
    'on two lines' => ["gia công\nCNC", 'page:/gioi-thieu: focus_keyword (vi) must be one line of plain text'],
    'not text' => [12, 'page:/gioi-thieu: focus_keyword (vi) must be text.'],
]);

it('accepts a menu item icon from the website icon set and refuses any other name', function (mixed $icon, bool $ok): void {
    ContentPacks::item($this->folder, 'menus.json', 'menu:primary', function (array $menu) use ($icon): array {
        $menu['items'][0]['icon'] = $icon;

        return $menu;
    });

    $problems = implode("\n", cpProblems());
    $ok ? expect($problems)->toBe('') : expect($problems)->toContain("icon must be one of the website's icon names");
})->with([
    'a set icon' => ['info', true],
    'an unknown name' => ['rocket-launch-xyz', false],
    'markup' => ['<svg onload=alert(1)>', false],
    'not a string' => [['info'], false],
    'empty' => ['', false],
]);

it('refuses a page or post body that names a library picture by id: a pack names pictures by slot', function (string $file, string $key, string $type, array $props): void {
    ContentPacks::item($this->folder, $file, $key, function (array $item) use ($type, $props): array {
        $item['body']['vi'][] = ['type' => $type, 'props' => $props];

        return $item;
    });

    expect(implode("\n", cpProblems()))->toContain("{$key}: body (vi): block ")
        ->toContain("({$type}) names a library picture by id; a pack names its pictures as {\"media\": slot}.");
})->with([
    'an image prop' => ['pages.json', 'page:/gioi-thieu', 'about', ['heading' => 'Giới thiệu', 'image_url' => 7]],
    'a gallery picture' => ['pages.json', 'page:/gioi-thieu', 'gallery', ['heading' => 'Ảnh', 'images' => [['image' => ['media' => 'about']], ['image' => 7]]]],
    'a background picture' => ['pages.json', 'page:/gioi-thieu', 'cta', ['heading' => 'Liên hệ', 'button_label' => 'Gửi', 'button_url' => '/lien-he', 'bg_image' => 7]],
    'a background video' => ['pages.json', 'page:/gioi-thieu', 'hero', ['heading' => 'Chào', 'bg_video' => 7]],
    'a text, double quotes' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => '<p>Ảnh</p><img data-media-id="7" alt="x">']],
    'a text, single quotes' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => "<p>Ảnh</p><img data-media-id='7' alt='x'>"]],
    'a text, no quotes' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => '<p>Ảnh</p><img data-media-id=7 alt=x>']],
    'a text, «>» in an earlier attribute' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => '<p>Ảnh</p><img alt="a>b" data-media-id="7">']],
    'a text, capital letters' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => '<p>Ảnh</p><IMG DATA-MEDIA-ID="7" ALT="x">']],
    'a text, a hidden character in the name' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => "<p>Ảnh</p><img data-media\u{0001}-id=\"7\" alt=\"x\">"]],
    'a text, an id with leading zeros' => ['pages.json', 'page:/gioi-thieu', 'richtext_html', ['html' => '<p>Ảnh</p><img data-media-id="007" alt="x">']],
    'a post body' => ['posts.json', 'post:thiet-ke-mau', 'richtext_html', ['html' => '<p>Ảnh</p><img data-media-id="7" alt="x">']],
]);

it('refuses a second-language body that names a library picture by id', function (): void {
    ContentPacks::edit($this->folder, 'pack.json', fn (array $pack): array => ['locales' => ['vi', 'en']] + $pack);
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', function (array $page): array {
        $page['body']['en'] = [['type' => 'richtext_html', 'props' => ['html' => '<p>Photo</p><img data-media-id="7" alt="x">']]];

        return $page;
    });

    expect(implode("\n", cpProblems()))->toContain('page:/gioi-thieu: body (en): block 1 (richtext_html) names a library picture by id');
});

it('accepts a body that names its pictures by slot, writes a tag as words, or leaves a picture unset', function (): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/gioi-thieu', function (array $page): array {
        $page['body']['vi'][] = ['type' => 'about', 'props' => ['heading' => 'Giới thiệu', 'image_url' => ['media' => 'about']]];
        $page['body']['vi'][] = ['type' => 'gallery', 'props' => ['heading' => 'Ảnh', 'images' => [['image' => ['media' => 'about'], 'caption' => 'Xưởng']]]];
        $page['body']['vi'][] = ['type' => 'hero', 'props' => ['heading' => 'Chào', 'image_url' => null]];
        $page['body']['vi'][] = ['type' => 'richtext_html', 'props' => ['html' => '<p>Viết &lt;img data-media-id="7"&gt; là sai.</p>']];

        return $page;
    });

    expect(cpProblems())->toBe([]);
});

it('refuses a block slot text naming a picture by id however the tag is written', function (string $html): void {
    cpAddSetting($this->folder, 'setting:storefront.layout_blocks', ['post_aside' => ['vi' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => $html]]]]]]);

    expect(cpProblems())->toContain("setting:storefront.layout_blocks: 'post_aside' (vi): block 1 (richtext_html) names a library picture or file by id or key; a block slot of a pack cannot reference media.");
})->with([
    'double quotes' => ['<p>x</p><img data-media-id="7" alt="x">'],
    'single quotes' => ["<p>x</p><img data-media-id='7' alt='x'>"],
    'no quotes' => ['<p>x</p><img data-media-id=7 alt=x>'],
    '«>» in an earlier attribute' => ['<p>x</p><img alt="a>b" data-media-id="7">'],
    'a hidden character in the name' => ["<p>x</p><img data-media\u{0001}-id=\"7\" alt=\"x\">"],
]);
