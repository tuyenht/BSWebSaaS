<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Forms\Models\Form;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\Rows\SiteFacts;
use App\Modules\Theme\Chrome\Rows\TemplateFitter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Fixtures\StorefrontCards;

/**
 * The made-up websites of the header and footer matrix (tests/Tools/RenderChromeMatrixTest.php): from one
 * with a name and a phone number to one with everything a header or footer can show. Every name, number and
 * address is invented; every photo is one of the page template library's test pictures.
 */
final class ChromeMatrixSites
{
    public const array KEYS = ['A', 'B', 'C', 'D', 'E', 'F'];

    private const string PHOTOS = 'database/page-templates/media';

    /** The words a page, a block and the company text say, per language. */
    private const array WORDS = [
        'vi' => ['home' => 'Trang chủ', 'inner' => 'Giới thiệu', 'contact' => 'Liên hệ', 'text' => 'Chúng tôi làm đồ gỗ theo yêu cầu, giao tận nơi trong nội thành.', 'block' => 'Cam kết', 'about' => 'Xưởng gia công nhỏ, làm kỹ từng chi tiết.', 'label' => 'Trụ sở chính', 'place' => 'Chi nhánh', 'address' => 'Số 12 Đường Vườn Thử, phường Mẫu, Hà Nội'],
        'en' => ['home' => 'Home', 'inner' => 'About us', 'contact' => 'Contact', 'text' => 'We build wooden furniture to order and deliver across the city.', 'block' => 'Our promise', 'about' => 'A small workshop that minds every detail.', 'label' => 'Head office', 'place' => 'Branch', 'address' => '12 Sample Garden Road, Model Ward, Hanoi'],
        'de' => ['home' => 'Startseite', 'inner' => 'Unternehmensgeschichte', 'contact' => 'Kontaktmöglichkeiten', 'text' => 'Wir fertigen Maßanfertigungen und Sonderkonstruktionen mit Qualitätssicherungsverfahren.', 'block' => 'Gewährleistungsbedingungen', 'about' => 'Familienunternehmen für Werkzeugmaschinenzubehör und Instandhaltungsdienstleistungen.', 'label' => 'Hauptniederlassung', 'place' => 'Zweigniederlassung', 'address' => 'Industriegebietserschließungsstraße 128, 12345 Musterstadt'],
        'ja' => ['home' => 'ホーム', 'inner' => '会社案内', 'contact' => 'お問い合わせ', 'text' => 'ご注文に合わせて木製家具を製作し、市内へお届けします。', 'block' => 'お約束', 'about' => '細部まで丁寧に仕上げる小さな工房です。', 'label' => '本社', 'place' => '支店', 'address' => '東京都見本区試験町一丁目二番三号'],
        'fr' => ['home' => 'Accueil', 'inner' => 'À propos', 'contact' => 'Nous contacter', 'text' => 'Nous fabriquons des meubles en bois sur commande.', 'block' => 'Notre engagement', 'about' => 'Un petit atelier soucieux du détail.', 'label' => 'Siège social', 'place' => 'Agence', 'address' => '12 rue du Jardin d’Essai, Villemodèle'],
    ];

    private const array SLUGS = [
        'vi' => ['/gioi-thieu', '/lien-he'], 'en' => ['/about-us', '/contact'], 'de' => ['/unternehmen', '/kontakt'],
        'ja' => ['/kaisha', '/toiawase'], 'fr' => ['/a-propos', '/nous-contacter'],
    ];

    /**
     * What makes each website what it is. `render`: the languages whose pages are written.
     *
     * @return array<string, mixed>
     */
    private static function spec(string $key): array
    {
        $base = [
            'languages' => ['vi'], 'render' => ['vi'], 'places' => 0, 'logo' => null, 'logoDark' => null, 'tokens' => [], 'menu' => [], 'lists' => false,
            'groups' => 0, 'products' => false, 'everything' => false, 'form' => true, 'names' => [], 'address' => null,
        ];
        $short = static fn (string ...$words): array => array_values($words);

        return [...$base, ...match ($key) {
            'A' => ['title' => 'name and phone only', 'name' => 'Xưởng An', 'form' => false],
            'B' => ['title' => 'wide logo for light ground, pale yellow', 'name' => 'Cửa hàng Bình Minh', 'places' => 1, 'logo' => [400, 100, '#1f2937'], 'tokens' => ['primary' => '#fff3a0'], 'menu' => $short('Sản phẩm', 'Dịch vụ', 'Bảng giá', 'Tin tức'), 'groups' => 1],
            'C' => ['title' => 'five languages, very dark colour', 'name' => 'Đại Dương Xanh', 'languages' => ['vi', 'de', 'ja', 'en', 'fr'], 'render' => ['vi', 'de', 'ja'], 'places' => 3, 'logo' => [400, 100, '#0b1f3a'], 'logoDark' => [400, 100, '#f8fafc'], 'tokens' => ['primary' => '#0b1f3a'], 'groups' => 2,
                'menu' => [
                    'vi' => $short('Sản phẩm', 'Dịch vụ', 'Dự án', 'Tuyển dụng', 'Tin tức'), 'de' => $short('Produktübersicht', 'Dienstleistungen', 'Referenzprojekte', 'Stellenausschreibungen', 'Neuigkeiten'),
                    'ja' => $short('製品一覧', 'サービス', '施工実績', '採用情報', 'お知らせ'), 'en' => $short('Products', 'Services', 'Projects', 'Careers', 'News'), 'fr' => $short('Produits', 'Services', 'Réalisations', 'Recrutement', 'Actualités'),
                ],
                'names' => ['de' => 'Blaumeer Werkzeugmaschinenbaugesellschaft', 'ja' => '青海工作所', 'en' => 'Blue Ocean Works', 'fr' => 'Ateliers Océan Bleu']],
            'D' => ['title' => 'nine places, square logo, mid grey, menu of twelve, product groups', 'name' => 'Nội thất Đồng Quê', 'languages' => ['vi', 'en'], 'places' => 9, 'logo' => [200, 200, '#6b7280'], 'tokens' => ['primary' => '#808080', 'ink' => '#555555', 'body' => '#666666'], 'lists' => true, 'groups' => 2, 'products' => true,
                'menu' => $short('Bàn', 'Ghế', 'Tủ', 'Kệ', 'Giường', 'Đèn', 'Rèm', 'Thảm', 'Gương', 'Khung', 'Hộp', 'Tin')],
            'E' => ['title' => 'very long name and address, long menu words, saturated red', 'name' => 'Công ty Trách nhiệm Hữu hạn Một Thành Viên Sản Xuất Thương Mại Dịch Vụ Xuất Nhập Khẩu Phương Đông Thịnh Vượng', 'places' => 3, 'logo' => [400, 100, '#7f1d1d'], 'tokens' => ['primary' => '#e00000'], 'groups' => 2,
                'address' => 'Lô A12-13 đường số 7 nối dài, Cụm công nghiệp tiểu thủ công nghiệp làng nghề truyền thống mở rộng giai đoạn hai, thôn Đông Thượng, xã Thử Nghiệm, huyện Ví Dụ, tỉnh Minh Họa',
                'menu' => $short('Nghiên cứu phát triển', 'Chuyển giao công nghệ', 'Bảo hành bảo dưỡng', 'Tư vấn thiết kế', 'Xuất nhập khẩu', 'Đại lý phân phối', 'Tuyển dụng nhân sự', 'Internationalisation')],
            'F' => ['title' => 'everything at once', 'name' => 'Cơ khí Hoàng Gia Mẫu', 'languages' => ['vi', 'en'], 'places' => 4, 'logo' => [400, 100, '#14532d'], 'logoDark' => [400, 100, '#f0fdf4'], 'tokens' => ['primary' => '#15803d'], 'lists' => true, 'groups' => 3, 'products' => true, 'everything' => true,
                'menu' => $short('Giới thiệu', 'Sản phẩm', 'Dịch vụ', 'Dự án', 'Tuyển dụng', 'Tin tức')],
            default => throw new RuntimeException("no website {$key}"),
        }];
    }

    /**
     * Writes every picture the websites use into `$dir/media` (the pages point there).
     */
    private static function picture(string $dir, string $slug, string $source): Media
    {
        $size = getimagesize($source);
        if ($size === false) {
            throw new RuntimeException("not a picture: {$source}");
        }
        $file = $slug.'.'.pathinfo($source, PATHINFO_EXTENSION);
        copy($source, $dir.'/media/'.$file);

        return Media::query()->create([
            'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $slug), 'storage_key' => 's/library/'.$file,
            'mime' => $size['mime'], 'size' => (int) filesize($source), 'width' => $size[0], 'height' => $size[1],
        ]);
    }

    /** A logo drawn here: a mark and three bars of one ink on a clear ground. */
    private static function logo(string $dir, string $slug, int $width, int $height, string $ink): Media
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        [$r, $g, $b] = sscanf($ink, '#%02x%02x%02x');
        $colour = (int) imagecolorallocate($image, (int) $r, (int) $g, (int) $b);
        imagefilledrectangle($image, 0, 0, (int) ($height * 0.9), $height - 1, $colour);
        foreach ([0.1, 0.42, 0.74] as $at) {
            imagefilledrectangle($image, $height, (int) ($height * $at), $width - 1, (int) ($height * ($at + 0.16)), $colour);
        }
        $source = $dir.'/'.$slug.'.png';
        imagepng($image, $source);
        $media = self::picture($dir, $slug, $source);
        unlink($source);

        return $media;
    }

    /**
     * Builds one website and everything it owns.
     *
     * @return array{key: string, title: string, id: int, host: string, facts: SiteFacts, pages: array<string, array{home: string, inner: string}>, menu: array<string, list<string>>, everything: bool, block: list<string>, form: string|null, pictures: list<string>}
     */
    public static function build(string $key, string $dir): array
    {
        $spec = self::spec($key);
        $host = strtolower($key).'.platform.test';
        $id = StorefrontCards::site($spec['name'], $host);
        if ($spec['everything']) {
            self::trialPlan($id);
        }

        return app(Tenancy::class)->enter($id, function () use ($key, $spec, $id, $host, $dir): array {
            MenuAssignment::query()->delete();
            foreach (array_slice($spec['languages'], 1) as $locale) {
                SiteLocale::query()->create(['locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            }
            $slug = strtolower($key);
            $cover = self::picture($dir, "cm-{$slug}-cover", base_path(self::PHOTOS.'/biz-facade.webp'));
            [$pages, $contact] = self::contents($spec, $cover);
            $places = self::company($key, $spec, $dir);
            $menus = self::menus($spec);

            $categories = false;
            if ($spec['products']) {
                self::products($dir, $slug);
                $categories = true;
            }
            $form = $spec['form'] ? self::form($spec['languages']) : null;
            $blocks = [];
            $pictures = [];
            if ($spec['everything']) {
                foreach (['bao-hanh', 'giao-hang', 'thanh-toan'] as $n => $name) {
                    $blocks[] = self::block($name, $n + 1, $spec['languages']);
                }
                foreach (['ceo.jpg', 'about-letter.webp', 'acc-desk.webp'] as $n => $file) {
                    $pictures[] = (string) self::picture($dir, "cm-{$slug}-strip-{$n}", base_path(self::PHOTOS.'/'.$file))->ulid;
                }
                self::notices($spec['languages']);
            }

            $facts = new SiteFacts(
                $spec['languages'], 'vi',
                categories: $categories, tradeSeal: $spec['everything'], apps: $spec['everything'], headquarters: $key !== 'A',
                branches: $places, menus: $menus, forms: $form === null ? [] : [$form], contactPage: $contact,
            );
            $labels = [];
            foreach ($spec['render'] as $locale) {
                $labels[$locale] = self::menuWords($spec, $locale);
            }

            return [
                'key' => $key, 'title' => $spec['title'], 'id' => $id, 'host' => $host, 'facts' => $facts,
                'pages' => array_intersect_key($pages, array_flip($spec['render'])), 'menu' => $labels,
                'everything' => $spec['everything'], 'block' => $blocks, 'form' => $form, 'pictures' => $pictures,
            ];
        });
    }

    /**
     * Saves one header and one footer template on a website, fitted to what it has. The website with
     * everything also gets what no template holds: the text size in the header, and rows under the footer
     * with three shared blocks and whichever of the map, the form, the app links and the seal the template
     * leaves out; its picture strips get pictures.
     *
     * @param  array<string, mixed>  $site  what build() returned
     */
    public static function save(array $site, string $headerKey, string $footerKey): void
    {
        $header = TemplateFitter::header($headerKey, $site['facts']) ?? throw new RuntimeException("no header {$headerKey}");
        $footer = TemplateFitter::footer($footerKey, $site['facts']) ?? throw new RuntimeException("no footer {$footerKey}");
        if ($site['everything']) {
            [$header, $footer] = self::fill($site, $header, $footer);
        }

        app(Tenancy::class)->enter($site['id'], function () use ($header, $footer): void {
            foreach (['header' => $header, 'footer' => $footer] as $name => $rows) {
                $setting = SiteSetting::query()->firstOrNew(['group_name' => 'storefront', 'key' => $name]);
                $setting->fill(['value' => [...(is_array($setting->value) ? $setting->value : []), ...$rows]])->save();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $footer
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function fill(array $site, array $header, array $footer): array
    {
        $types = static function (array $rows): array {
            $found = [];
            array_walk_recursive($rows, static function (mixed $value, int|string $field) use (&$found): void {
                if ($field === 't') {
                    $found[$value] = true;
                }
            });

            return $found;
        };
        if (! isset($types($header['rows'])['size']) && count($header['rows'][0]['cells'][2] ?? []) < 6) {
            $header['rows'][0]['cells'][2][] = ['id' => 'mx-size', 't' => 'size'];
        }
        if (count($header['drawer']['items']) < 6 && ! isset($types($header['drawer'])['size'])) {
            $header['drawer']['items'][] = ['id' => 'mx-size-2', 't' => 'size'];
        }
        foreach ([&$header, &$footer] as &$value) {
            foreach ($value['rows'] as &$row) {
                foreach ($row['cells'] as &$cell) {
                    foreach ($cell as &$item) {
                        if ($item['t'] === 'img') {
                            $item['pics'] = $site['pictures'];
                        }
                    }
                }
            }
        }
        unset($value, $row, $cell, $item);

        $footer['rows'][] = ['id' => 'mx-blocks', 'bg' => 'soft', 'cells' => array_map(
            static fn (string $ulid, int $n): array => [['id' => 'mx-block-'.$n, 't' => 'block', 'pick' => $ulid]],
            $site['block'], array_keys($site['block']),
        )];
        $has = $types($footer['rows']);
        $rest = [];
        foreach ([['t' => 'map', 'pick' => 'allhq'], ['t' => 'form', 'pick' => $site['form']], ['t' => 'app'], ['t' => 'bct']] as $item) {
            if (! isset($has[$item['t']])) {
                $rest[] = [['id' => 'mx-'.$item['t'], ...$item]];
            }
        }
        if ($rest !== []) {
            $footer['rows'][] = ['id' => 'mx-rest', 'bg' => 'light', 'cells' => $rest];
        }
        $default = $site['facts']->default;

        return [RowsCheck::header($header, $default), RowsCheck::footer($footer, $default)];
    }

    /** @return list<string> */
    private static function menuWords(array $spec, string $locale): array
    {
        return $spec['menu'] === [] ? [] : (array_is_list($spec['menu']) ? $spec['menu'] : $spec['menu'][$locale]);
    }

    /**
     * The home page (over a photo), one inner page and the contact page, in every language of the website.
     *
     * @return array{0: array<string, array{home: string, inner: string}>, 1: string}
     */
    private static function contents(array $spec, Media $cover): array
    {
        $home = Entry::query()->findOrFail(SiteRoute::query()->where('path', '/')->firstOrFail()->entry_id);
        $inner = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $contact = Entry::query()->findOrFail(SiteRoute::query()->where('path', '/lien-he')->firstOrFail()->entry_id);
        $paths = [];
        foreach ($spec['languages'] as $locale) {
            $words = self::WORDS[$locale];
            [$innerPath, $contactPath] = self::SLUGS[$locale];
            $text = ['type' => 'richtext', 'props' => ['heading' => $words['inner'], 'paragraphs' => [$words['text']]]];
            $bodies = [
                '/' => [$home, $words['home'], 'home', [['type' => 'hero', 'props' => ['heading' => $words['home'], 'subheading' => $words['text'], 'image_url' => $cover->id]], $text]],
                $innerPath => [$inner, $words['inner'], trim($innerPath, '/'), [$text]],
                $contactPath => [$contact, $words['contact'], trim($contactPath, '/'), [['type' => 'richtext', 'props' => ['heading' => $words['contact'], 'paragraphs' => [$words['text']]]]]],
            ];
            foreach ($bodies as $path => [$entry, $title, $slug, $blocks]) {
                $entry->translations()->updateOrCreate(['locale' => $locale], ['title' => $title, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => $blocks]]);
                SiteRoute::query()->firstOrCreate(['locale' => $locale, 'path' => $path], ['entry_id' => $entry->id]);
            }
            $prefix = $locale === 'vi' ? '' : '/'.$locale;
            $paths[$locale] = ['home' => $prefix === '' ? '/' : $prefix, 'inner' => $prefix.$innerPath];
        }

        return [$paths, (string) $contact->ulid];
    }

    /**
     * The company information, the logos, the colours and the further places.
     *
     * @return list<string> the key of each place
     */
    private static function company(string $key, array $spec, string $dir): array
    {
        $bare = $key === 'A';
        $address = $spec['address'] ?? self::WORDS['vi']['address'];
        $brand = ['name' => $spec['name'], 'phone' => '0900 000 001'];
        if (! $bare) {
            $brand += ['email' => 'lienhe@'.strtolower($key).'.example', 'address' => $address, 'license' => '0100000000'];
        }
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $brand]);

        $profile = SiteProfile::query()->first() ?? new SiteProfile;
        $profile->fill(['brand_name' => $spec['name'], 'phone' => $brand['phone'], 'email' => $brand['email'] ?? null, 'address_line' => $brand['address'] ?? null]);
        $slug = strtolower($key);
        if ($spec['logo'] !== null) {
            $profile->fill(['logo_media_id' => self::logo($dir, "cm-{$slug}-logo", ...$spec['logo'])->id]);
        }
        if ($spec['logoDark'] !== null) {
            $profile->fill(['logo_dark_media_id' => self::logo($dir, "cm-{$slug}-logo-dark", ...$spec['logoDark'])->id]);
        }
        if (! $bare) {
            $profile->fill([
                'social_links' => ['facebook' => 'https://facebook.com/example', 'youtube' => 'https://youtube.com/@example'],
                'business_hours' => ['days' => 'mon-sat', 'opens' => '07:30', 'closes' => '17:30'],
            ]);
        }
        if ($spec['everything']) {
            $profile->fill([
                'moit_registered' => true, 'moit_url' => 'http://online.gov.vn/example', 'license_issued_at' => '2012-03-04',
                'app_store_url' => 'https://apps.apple.com/app/id000000000', 'google_play_url' => 'https://play.google.com/store/apps/details?id=test.example',
                'social_links' => ['facebook' => 'https://facebook.com/example', 'youtube' => 'https://youtube.com/@example', 'tiktok' => 'https://tiktok.com/@example', 'instagram' => 'https://instagram.com/example', 'zalo' => '0900000009'],
                'more_phones' => array_map(static fn (int $n): array => [
                    'key' => 'p'.$n, 'number' => '0900 000 01'.$n,
                    'label' => ['vi' => ['Bán hàng', 'Kỹ thuật', 'Bảo hành', 'Kho hàng', 'Kế toán'][$n - 1], 'en' => ['Sales', 'Technical', 'Warranty', 'Warehouse', 'Accounts'][$n - 1]],
                ], range(1, 5)),
            ]);
        }
        $profile->save();
        foreach ($spec['languages'] as $locale) {
            $words = self::WORDS[$locale];
            $own = array_filter([
                'brand_name' => $spec['names'][$locale] ?? null,
                'short_description' => $bare ? null : $words['about'],
                'address_line' => $bare || $locale === 'vi' ? null : $words['address'],
            ]);
            if ($own !== []) {
                $profile->translations()->updateOrCreate(['locale' => $locale], $own);
            }
        }

        if ($spec['tokens'] !== []) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $spec['tokens']]);
        }

        $factories = [];
        for ($n = 1; $n <= $spec['places']; $n++) {
            $factories[] = ['key' => 'noi-'.$n, 'title' => self::WORDS['vi']['place'].' '.$n, 'address' => $key === 'E' ? $address : "Số {$n} Đường Thử, Khu Mẫu", 'phone' => '0900 000 10'.$n];
        }
        if (! $bare) {
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
                'factories' => $factories, 'legal' => ['license_issuer' => 'Sở Thử Nghiệm'], 'copyright' => ['start_year' => 2010],
            ]]);
        }

        return array_column($factories, 'key');
    }

    /**
     * The main menu and the footer menu, each assigned in every language.
     *
     * @return list<string> the code of each group of the footer menu
     */
    private static function menus(array $spec): array
    {
        if ($spec['menu'] === []) {
            return [];
        }
        $main = Menu::query()->create(['name' => 'Chính', 'handle' => 'matrix-main']);
        $count = count(self::menuWords($spec, 'vi'));
        for ($n = 0; $n < $count; $n++) {
            $item = self::menuItem($main, null, $n, array_combine($spec['languages'], array_map(static fn (string $locale): string => self::menuWords($spec, $locale)[$n], $spec['languages'])));
            if ($spec['lists'] && $n % 3 === 1) {
                if ($n === 1) { // the first of them opens a large panel of columns, the others a plain list
                    $item->update(['meta' => ['mega' => ['type' => 'columns', 'columns' => 3]]]);
                }
                foreach (range(1, 4) as $child) {
                    self::menuItem($main, $item, $child, array_combine($spec['languages'], array_map(static fn (string $locale): string => self::menuWords($spec, $locale)[$n].' '.$child, $spec['languages'])));
                }
            }
        }
        $foot = Menu::query()->create(['name' => 'Chân trang', 'handle' => 'matrix-foot']);
        for ($n = 0; $n < $spec['groups']; $n++) {
            $names = array_combine($spec['languages'], array_map(static fn (string $locale): string => self::menuWords($spec, $locale)[$n % count(self::menuWords($spec, $locale))], $spec['languages']));
            $group = self::menuItem($foot, null, $n, $names, '#');
            foreach (range(1, 5) as $child) {
                self::menuItem($foot, $group, $child, array_map(static fn (string $name): string => $name.' '.$child, $names));
            }
        }
        foreach ($spec['languages'] as $locale) {
            MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => $locale, 'menu_id' => $main->id]);
            MenuAssignment::query()->create(['region_key' => 'footer', 'locale' => $locale, 'menu_id' => $foot->id]);
        }

        return array_map(static fn (int $n): string => 'g'.$n, range(1, $spec['groups']));
    }

    /** @param  array<string, string>  $labels  by language */
    private static function menuItem(Menu $menu, ?MenuItem $parent, int $position, array $labels, ?string $url = null): MenuItem
    {
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'parent_id' => $parent?->id, 'link_type' => 'url', 'url' => $url ?? 'https://example.com/'.$menu->id.'-'.($parent === null ? '' : $parent->id.'-').$position, 'position' => $position]);
        foreach ($labels as $locale => $label) {
            $item->translations()->create(['locale' => $locale, 'label' => $label]);
        }

        return $item;
    }

    private static function products(string $dir, string $slug): void
    {
        SiteModule::query()->updateOrCreate(['module_key' => 'catalog'], ['enabled' => true]);
        $root = null;
        foreach (['san-pham' => 'Sản phẩm', 'ban-ghe' => 'Bàn ghế phòng ăn', 'tu-ke' => 'Tủ kệ trang trí'] as $path => $name) {
            $group = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $root?->id, 'position' => 0]);
            $group->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $path]);
            app(TaxonomyPaths::class)->refreshBranch($group->id);
            app(RouteSync::class)->syncTaxonomy($group, 'vi', $path);
            $root ??= $group;
        }
        ContentSection::query()->updateOrCreate(['key' => 'products'], ['label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $root->id]);
        $product = Product::query()->create(['status' => 'published', 'published_at' => now()]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm mẫu', 'slug' => 'san-pham-mau']);
        $product->images()->create(['media_id' => self::picture($dir, "cm-{$slug}-product", base_path(self::PHOTOS.'/bay-boats.webp'))->id, 'position' => 0]);
        app(RouteSync::class)->syncProduct($product->id, null, 'vi', 'san-pham-mau');
    }

    /** @param  list<string>  $languages */
    private static function form(array $languages): string
    {
        $in = static fn (string $word): array => array_fill_keys($languages, $word);
        $form = Form::query()->create(['key' => 'matrix-news', 'name' => $in('Nhận tin'), 'status' => 'active']);
        $form->fields()->createMany([
            ['key' => 'name', 'label' => $in('Họ tên'), 'type' => 'text', 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'label' => $in('Điện thoại'), 'type' => 'tel', 'is_required' => true, 'sort_order' => 2],
            ['key' => 'consent', 'label' => $in('Đồng ý nhận tin'), 'type' => 'checkbox', 'is_required' => true, 'sort_order' => 3],
        ]);

        return (string) $form->ulid;
    }

    /** @param  list<string>  $languages */
    private static function block(string $key, int $n, array $languages): string
    {
        $block = ContentBlock::query()->create(['key' => $key, 'name' => 'Khối '.$n, 'region' => 'inline', 'status' => 'published']);
        foreach ($languages as $locale) {
            $words = self::WORDS[$locale];
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => $locale, 'body' => ['blocks' => [
                ['type' => 'richtext', 'props' => ['heading' => $words['block'].' '.$n, 'paragraphs' => [$words['text']]]],
            ]]]);
        }

        return (string) $block->ulid;
    }

    /**
     * The notice above the header and the floating contact buttons.
     *
     * @param  list<string>  $languages
     */
    private static function notices(array $languages): void
    {
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => [
            'on' => true, 'texts' => array_intersect_key(['vi' => 'Xưởng nghỉ lễ đến hết tuần này, đơn hàng được giao từ thứ Hai.', 'en' => 'Closed for the holiday this week, orders ship from Monday.'], array_flip($languages)),
        ]]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'], ['value' => [
            'enabled' => true, 'theme' => 'vertical', 'position' => 'right', 'channels' => [
                ['key' => 'phone', 'on' => true, 'value' => '0900000001'], ['key' => 'zalo', 'on' => true, 'value' => '0900000009'], ['key' => 'email', 'on' => true, 'value' => 'lienhe@f.example'],
            ],
        ]]);
    }

    /** A free-trial plan on this website: its public pages carry the platform's line under the footer. */
    private static function trialPlan(int $siteId): void
    {
        $admin = DB::connection('pgsql_admin');
        $plan = (int) $admin->table('plans')->insertGetId([
            'key' => 'matrix-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.footer_notice', 'value' => json_encode(true)]);
        $admin->table('sites')->where('id', $siteId)->update(['plan_id' => $plan]);
    }
}
