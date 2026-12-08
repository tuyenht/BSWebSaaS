<?php

use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Admin\Support\Settings\HeadingDecorInput;
use App\Modules\Admin\Support\Settings\SetHeadingDecor;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\BlockRenderer;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\HeadingDecor;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Fixtures\StorefrontCards;
use Tests\Fixtures\StorefrontCss;

/*
 * The decoration under a section heading: a site-wide setting (theme.heading_decor) and a block
 * choice (heading_decor: inherit, none or one of the platform's shapes). With nothing set every
 * heading draws the short rule it always drew, byte for byte.
 */

beforeEach(function (): void {
    seedTenancy();
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    StorefrontCards::pinMediaConfig();
});

const DECOR_HEADING = 'Đẳng cấp và uy tín nhé';

/** @param  array<string, mixed>  $setting */
function decorSet(int $siteId, array $setting): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'heading_decor'], ['value' => $setting]));
}

/** @param  array<string, mixed>  $props */
function decorFaq(int $siteId, array $props = []): string
{
    app()->setLocale('vi');

    return app(Tenancy::class)->enter($siteId, fn (): string => View::make('theme::sections.faq', ['props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']]] + $props])->render());
}

/** @param  list<array<string, mixed>>  $blocks */
function decorBlocks(int $siteId, array $blocks): string
{
    app()->setLocale('vi');

    return app(Tenancy::class)->enter($siteId, fn (): string => app(BlockRenderer::class)->render(['blocks' => $blocks]));
}

function decorAdmin(int $siteId = 1, bool $allowed = true): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($user, 'site-admin', $allowed ? ['settings.manage'] : ['entries.view']));

    return $user->fresh();
}

function decorPng(int $siteId, string $slug, string $mime = 'image/png'): Media
{
    return app(Tenancy::class)->enter($siteId, function () use ($slug, $mime): Media {
        $hash = hash('sha256', $slug);

        return Media::query()->create([
            'collection' => 'brand', 'slug' => $slug, 'hash' => $hash,
            'storage_key' => 's/brand/'.$slug.'-'.substr($hash, 0, 12).'.png',
            'mime' => $mime, 'size' => 1_000, 'width' => 320, 'height' => 32,
        ]);
    });
}

describe('with nothing set', function (): void {
    it('renders every head exactly as before', function (): void {
        app()->setLocale('vi');
        $golden = fn (string $name): string => file_get_contents(__DIR__.'/../../Fixtures/heading-decor/'.$name.'.html');
        $steps = [['title' => 'Đầu tiên ạ', 'text' => 'Ổn định ạ'], ['title' => 'Đường đi ạ', 'text' => 'Ấm áp ạ'], ['title' => 'Ước mơ ạ', 'text' => 'Ứng dụng ạ']];

        expect(View::make('theme::sections.faq', ['props' => ['heading' => 'Ưu điểm nổi bật ạ', 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']]]])->render())->toBe($golden('faq'))
            ->and(View::make('theme::sections.features', ['props' => ['heading' => 'Đẳng cấp nhé', 'description' => 'Đoạn mô tả ngắn ạ', 'items' => [['title' => 'Đầu tiên ạ', 'text' => 'Ổn định ạ']]]])->render())->toBe($golden('features'))
            ->and(View::make('theme::sections.stats', ['props' => ['heading' => 'Đếm số ấn tượng ạ', 'items' => [['value' => 12, 'label' => 'Ấn tượng ạ']]]])->render())->toBe($golden('stats'))
            ->and(View::make('theme::sections.process', ['props' => ['heading' => 'Đúng quy trình ạ', 'steps' => $steps]])->render())->toBe($golden('process'))
            ->and(View::make('theme::sections.process', ['props' => ['steps' => $steps]])->render())->toBe($golden('process_bare'));
    });

    it('renders the related lists of a post and a product exactly as before', function (): void {
        app()->setLocale('vi');
        $cards = [['title' => 'Đọc bài liên quan ạ', 'url' => '/bai-1', 'excerpt' => '', 'label' => '']];
        // The head now comes from the shared partial, whose own lines are indented for the sections; only the
        // white space between tags differs from the old hand-copied markup, so that is what is left out.
        $related = static fn (string $html): string => preg_replace('~>\s+<~', '><', preg_match('~<section class="post-related.*?</section>~s', $html, $m) === 1 ? $m[0] : '');
        $golden = static fn (string $name): string => preg_replace('~>\s+<~', '><', file_get_contents(__DIR__.'/../../Fixtures/heading-decor/'.$name.'.html'));

        $post = app(PageRenderer::class)->render('post', null, 'Đầu bài ạ', ['blocks' => []], [], null, ['related' => $cards]);
        $product = app(PageRenderer::class)->renderProduct('Ống sản phẩm ạ', '<p>Ổn mô tả ạ</p>', [], [], ['related' => $cards]);

        expect($related($post))->toBe($golden('post_related'))
            ->and($related($product))->toBe($golden('product_related'));
    });

    it('prints no decoration variable into the head', function (): void {
        $keys = array_keys(app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables()));

        expect(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'sf-decor-')))->toBe([]);
    });
});

describe('the block choice', function (): void {
    it('draws the class of every shape, and a bare rule for inherit', function (): void {
        foreach (HeadingDecor::STYLES as $style) {
            $html = decorFaq(1, ['heading_decor' => $style]);
            expect($html)->toContain('<span class="sf-decor sf-decor--'.$style.'" aria-hidden="true"></span>')
                ->not->toContain('sf-section-head__rule');
        }

        expect(decorFaq(1, ['heading_decor' => 'inherit']))->toContain('<span class="sf-section-head__rule" aria-hidden="true"></span>')->not->toContain('sf-decor');
    });

    it('draws nothing for none, and the plain rule for a value that is not listed', function (): void {
        expect(decorFaq(1, ['heading_decor' => 'none']))->not->toContain('sf-section-head__rule')->not->toContain('sf-decor')->toContain(DECOR_HEADING);

        foreach (['neon', '', 42, ['wave'], 'wave" onclick="x', 'SOME-CLASS'] as $odd) {
            expect(decorFaq(1, ['heading_decor' => $odd]))->toContain('<span class="sf-section-head__rule" aria-hidden="true"></span>')
                ->not->toContain('sf-decor')->not->toContain('onclick');
        }
    });

    it('follows the site setting for inherit, and is overridden by a block that names a shape or none', function (): void {
        decorSet(1, ['style' => 'laurel', 'width' => 'wide', 'weight' => 'bold', 'gradient' => true]);

        expect(decorFaq(1))->toContain('class="sf-decor sf-decor--laurel sf-decor--wide sf-decor--bold sf-decor--grad"')
            ->and(decorFaq(1, ['heading_decor' => 'inherit']))->toContain('sf-decor--laurel')
            ->and(decorFaq(1, ['heading_decor' => 'gear']))->toContain('class="sf-decor sf-decor--gear sf-decor--wide sf-decor--bold sf-decor--grad"')->not->toContain('laurel')
            ->and(decorFaq(1, ['heading_decor' => 'none']))->not->toContain('sf-decor')->not->toContain('sf-section-head__rule')
            ->and(decorFaq(2))->toContain('sf-section-head__rule')->not->toContain('sf-decor');   // another site keeps its rule
    });

    it('lets a site choose no decoration at all', function (): void {
        decorSet(1, ['style' => 'none']);

        expect(decorFaq(1))->not->toContain('sf-decor')->not->toContain('sf-section-head__rule')
            ->and(decorFaq(1, ['heading_decor' => 'wave']))->toContain('sf-decor--wave');
    });

    it('draws the post and product related lists through the same head', function (): void {
        decorSet(1, ['style' => 'wave']);
        $cards = [['title' => 'Đọc bài liên quan ạ', 'url' => '/bai-1', 'excerpt' => '', 'label' => '']];

        [$post, $product] = app(Tenancy::class)->enter(1, fn (): array => [
            app(PageRenderer::class)->render('post', null, 'Đầu bài ạ', ['blocks' => []], [], null, ['related' => $cards]),
            app(PageRenderer::class)->renderProduct('Ống sản phẩm ạ', '<p>Ổn mô tả ạ</p>', [], [], ['related' => $cards]),
        ]);

        expect($post)->toContain('<h2 class="sf-section-head__title" id="bai-viet-lien-quan">')->toContain('sf-decor sf-decor--wave')
            ->and($product)->toContain('<h2 class="sf-section-head__title" id="san-pham-cung-nhom">')->toContain('sf-decor sf-decor--wave');
    });
});

describe('the block schema', function (): void {
    it('offers the choice only on blocks that draw a section heading', function (): void {
        $registry = app(ComponentRegistry::class);
        $headed = ['features', 'partners', 'process', 'pricing', 'testimonial', 'stats', 'gallery', 'quick_links', 'team', 'video', 'faq', 'entry_grid', 'product_grid'];

        foreach ($registry->types() as $type) {
            $schema = $registry->schemaFor($type);
            if (in_array($type, $headed, true)) {
                expect($schema['heading_decor'])->toBe(StyleProps::SCHEMA['heading_decor'])
                    ->and($schema['heading_decor']['default'])->toBe('inherit')
                    ->and($schema['heading_decor']['options'])->toBe(['inherit', 'none', ...HeadingDecor::STYLES, 'line'])
                    ->and($schema['heading_align'])->toBe(StyleProps::SCHEMA['heading_align'])
                    ->and($schema['heading_align']['default'])->toBe('center')
                    ->and($schema['heading_align']['options'])->toBe(['center', 'left']);
            } else {
                expect($schema)->not->toHaveKey('heading_decor', "{$type} has no section heading")
                    ->and($schema)->not->toHaveKey('heading_align', "{$type} has no section heading");
            }
        }

        expect($registry->schemaFor('richtext'))->not->toHaveKey('heading_decor')
            ->and($registry->schemaFor('cta'))->not->toHaveKey('heading_decor')
            ->and(StyleProps::RESERVED)->toContain('heading_decor');
    });

    it('checks the choice at save', function (): void {
        $valid = fn (string $type, array $props): bool => Validator::make(['blocks' => [['type' => $type, 'props' => $props]]], ['blocks' => [app(ValidPageJson::class)]])->passes();

        expect($valid('faq', ['heading' => DECOR_HEADING, 'heading_decor' => 'wave']))->toBeTrue()
            ->and($valid('faq', ['heading' => DECOR_HEADING, 'heading_decor' => 'none']))->toBeTrue()
            ->and($valid('faq', ['heading' => DECOR_HEADING, 'heading_decor' => 'neon']))->toBeFalse()
            ->and($valid('entry_grid', ['heading' => DECOR_HEADING, 'heading_decor' => 'gear']))->toBeTrue();
    });

    it('has a label for every option in every language', function (): void {
        foreach (['vi', 'en', 'ja', 'zh'] as $lang) {
            $strings = json_decode(file_get_contents(base_path("lang/{$lang}.json")), true, 512, JSON_THROW_ON_ERROR);
            foreach (StyleProps::SCHEMA['heading_decor']['options'] as $option) {
                expect($strings)->toHaveKey('entries.opt_heading_decor_'.$option);
                expect(trim($strings['entries.opt_heading_decor_'.$option]))->not->toBe('');
            }
        }
    });
});

describe('colours', function (): void {
    it('prints the site colours as variables in the head', function (): void {
        decorSet(1, ['style' => 'wave', 'color' => 'custom', 'custom_color' => '#C0392B', 'gradient' => true, 'custom_color_2' => '#f39c12']);
        $variables = app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());

        expect($variables['sf-decor-c'])->toBe('#c0392b')->and($variables['sf-decor-c2'])->toBe('#f39c12');

        decorSet(1, ['style' => 'wave', 'color' => '600']);
        expect(app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables())['sf-decor-c'])->toBe('var(--color-brand-600)');

        decorSet(1, ['style' => 'wave', 'color' => 'accent']);
        expect(app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables()))->not->toHaveKey('sf-decor-c');
    });

    it('never prints a stored colour that is not a hex value, and a stored token cannot set the variable', function (): void {
        foreach (['red', '#12', 'url(x)', '#fff;}</style><script>', 'var(--x)', "#ff0000\n;color:red", 7] as $bad) {
            decorSet(1, ['style' => 'wave', 'color' => 'custom', 'custom_color' => $bad, 'gradient' => true, 'custom_color_2' => $bad]);
            $variables = app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());
            $page = app(Tenancy::class)->enter(1, fn () => app(PageRenderer::class)->render('page', null, 'Đầu trang ạ', ['blocks' => []]));

            expect($variables)->not->toHaveKey('sf-decor-c')->not->toHaveKey('sf-decor-c2')
                ->and($page)->not->toContain('--sf-decor-c')->not->toContain('<script>');
        }

        decorSet(1, ['style' => 'wave']);
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['sf-decor-c' => '#123456', 'sf-decor-mask' => 'url(https://evil.test/x.png)']]));
        app(StorefrontSettings::class)->forget();

        expect(app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables()))->not->toHaveKey('sf-decor-c')->not->toHaveKey('sf-decor-mask');
    });

    it('refuses a bad colour or option when the setting is saved, and writes nothing', function (): void {
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => fn () => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle($input));

        foreach ([
            [['style' => 'wave', 'color' => 'custom', 'custom_color' => 'red'], 'color_invalid: custom_color'],
            [['style' => 'wave', 'color' => 'custom', 'custom_color' => '#12345'], 'color_invalid: custom_color'],
            [['style' => 'wave', 'color' => 'custom'], 'color_invalid: custom_color'],
            [['style' => 'wave', 'color' => 'custom', 'custom_color' => '#ff0000', 'gradient' => true], 'color_invalid: custom_color_2'],
            [['style' => 'wave', 'gradient' => true, 'custom_color_2' => 'url(x)'], 'color_invalid: custom_color_2'],
            [['style' => 'wave', 'color' => 'teal'], 'color_invalid: color'],
            [['style' => 'sparkle'], 'option_invalid: style'],
            [['style' => 'wave', 'width' => 'huge'], 'option_invalid: width'],
            [['style' => 'wave', 'weight' => 'black'], 'option_invalid: weight'],
            [['style' => 'wave', 'align' => 'right'], 'option_invalid: align'],
            [['style' => 'wave', 'gradient' => 'yes'], 'option_invalid: gradient'],
            [['style' => 'wave', 'padding' => '4px'], 'field_invalid: padding'],
        ] as [$input, $message]) {
            expect($save($input))->toThrow(SettingsChangeRejected::class, $message);
        }

        expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->exists()))->toBeFalse();
    });
});

describe('the mask picture', function (): void {
    it('is the site\'s own PNG, and another site\'s row draws nothing, with two sites interleaved', function (): void {
        $mine = decorPng(1, 'vien-trang-tri');
        $theirs = decorPng(2, 'vien-cua-b');
        // Named by the row: a mask named by its storage key is no longer read (its own test below).
        decorSet(1, ['mask_ulid' => $mine->ulid]);
        decorSet(2, ['mask_ulid' => $mine->ulid, 'style' => 'wave']);   // site 2 names site 1's picture
        $url = 'https://files.test/'.$mine->storage_key;

        foreach (range(1, 3) as $_) {
            $a = app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());
            $htmlA = decorFaq(1);
            $b = app(Tenancy::class)->enter(2, fn () => app(ThemeResolver::class)->cssVariables());
            $htmlB = decorFaq(2);

            expect($a['sf-decor-mask'])->toBe('url('.$url.')')
                ->and($htmlA)->toContain('class="sf-decor sf-decor--mask"')
                ->and($b)->not->toHaveKey('sf-decor-mask')
                ->and($htmlB)->toContain('class="sf-decor sf-decor--wave"')->not->toContain('sf-decor--mask')->not->toContain($mine->storage_key);
        }

        decorSet(2, ['mask_ulid' => $theirs->ulid]);
        expect(app(Tenancy::class)->enter(2, fn () => app(ThemeResolver::class)->cssVariables())['sf-decor-mask'])->toBe('url(https://files.test/'.$theirs->storage_key.')');
    });

    it('draws as the plain picture when the colour is kept, and is ignored when it is not a PNG, trashed or oddly shaped', function (): void {
        $png = decorPng(1, 'vien');
        decorSet(1, ['mask_ulid' => $png->ulid, 'mask_keep_color' => true, 'gradient' => true]);   // by the row, the only name read
        expect(decorFaq(1))->toContain('class="sf-decor sf-decor--image"');

        $webp = decorPng(1, 'vien-webp', 'image/webp');
        decorSet(1, ['mask_ulid' => $webp->ulid]);
        expect(decorFaq(1))->toContain('sf-section-head__rule')->not->toContain('sf-decor');

        foreach (['x" onload="y', "a\nb", 'https://evil.test/x.png', '../../etc/passwd'] as $odd) {
            decorSet(1, ['mask_media' => $odd, 'mask_ulid' => $odd]);
            $variables = app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());
            expect($variables)->not->toHaveKey('sf-decor-mask')->and(decorFaq(1))->toContain('sf-section-head__rule');
        }

        decorSet(1, ['mask_ulid' => $png->ulid]);
        app(Tenancy::class)->enter(1, fn () => Media::query()->whereKey($png->id)->first()->delete());
        expect(decorFaq(1))->toContain('sf-section-head__rule')->not->toContain('sf-decor');
    });

    // A mask was accepted by its storage key until every stored one named its row; now any filled key is
    // refused, the site's own PNG's too, and nothing is written.
    it('is refused at save when named by a storage key, even the one of this site\'s PNG', function (): void {
        $mine = decorPng(1, 'vien');
        $theirs = decorPng(2, 'vien-b');
        $webp = decorPng(1, 'vien-webp', 'image/webp');
        $this->actingAs(decorAdmin());
        $save = fn (string $key) => fn () => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave', 'mask_media' => $key]));

        foreach ([$mine->storage_key, $theirs->storage_key, $webp->storage_key, 'no/such/key.png', 'bad key"'] as $key) {
            expect($save($key))->toThrow(SettingsChangeRejected::class, 'image_invalid: mask_media');
        }

        expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->exists()))->toBeFalse();

        $save('')();   // a blank key (a form opened before) is let through and not stored
        expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->first()->value))
            ->toHaveKey('mask_ulid', '')->not->toHaveKey('mask_media');
    });
});

describe('the mask picture named by its row', function (): void {
    it('reads the ulid trimmed and in capitals, and drops a malformed one', function (): void {
        $ulid = (string) Str::ulid();

        expect(HeadingDecor::clean(['mask_ulid' => ' '.strtolower($ulid).' '])['mask_ulid'])->toBe($ulid)
            ->and(HeadingDecor::clean(['mask_ulid' => 'not-a-ulid'])['mask_ulid'])->toBe('')
            ->and(HeadingDecor::clean(['mask_ulid' => ['x']])['mask_ulid'])->toBe('')
            ->and(HeadingDecor::clean([])['mask_ulid'])->toBe('');
    });

    // The older key used to draw the same picture as the ulid; a key names nothing now.
    it('draws the picture its row ulid names, and nothing for a storage key', function (): void {
        $png = decorPng(1, 'vien-theo-dong');
        $other = decorPng(1, 'vien-khac');
        $read = fn (): array => [app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables()), decorFaq(1)];

        decorSet(1, ['mask_media' => $png->storage_key, 'mask_keep_color' => true]);
        [$variables, $html] = $read();
        expect($variables)->not->toHaveKey('sf-decor-mask')
            ->and($html)->toContain('sf-section-head__rule')->not->toContain('sf-decor');

        decorSet(1, ['mask_ulid' => strtolower($png->ulid), 'mask_keep_color' => true]);
        $byUlid = $read();

        expect($byUlid[0]['sf-decor-mask'])->toBe('url(https://files.test/'.$png->storage_key.')')
            ->and($byUlid[1])->toContain('class="sf-decor sf-decor--image"');

        decorSet(1, ['mask_ulid' => $png->ulid, 'mask_media' => $other->storage_key]);
        expect($read()[0]['sf-decor-mask'])->toBe('url(https://files.test/'.$png->storage_key.')');
    });

    it('draws nothing for another site\'s, a trashed, a non-PNG or an unknown row, with two sites interleaved, and never falls back to the key', function (): void {
        $mine = decorPng(1, 'vien-a');
        $theirs = decorPng(2, 'vien-b');
        $webp = decorPng(1, 'vien-webp', 'image/webp');
        $trashed = decorPng(1, 'vien-rac');
        app(Tenancy::class)->enter(1, fn () => Media::query()->whereKey($trashed->id)->first()->delete());

        decorSet(1, ['mask_ulid' => $mine->ulid]);
        // site 2 names site 1's rows (a PNG, a WebP, one in the Trash) or no row at all, with its own key beside it
        foreach ([$mine->ulid, $webp->ulid, $trashed->ulid, (string) Str::ulid()] as $named) {
            decorSet(2, ['mask_ulid' => $named, 'mask_media' => $theirs->storage_key, 'style' => 'wave']);
            foreach (range(1, 2) as $_) {
                $a = app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());
                $b = app(Tenancy::class)->enter(2, fn () => app(ThemeResolver::class)->cssVariables());

                expect($a['sf-decor-mask'])->toBe('url(https://files.test/'.$mine->storage_key.')')
                    ->and($b)->not->toHaveKey('sf-decor-mask')
                    ->and(decorFaq(2))->toContain('class="sf-decor sf-decor--wave"')->not->toContain('sf-decor--mask');
            }
        }

        decorSet(2, ['mask_ulid' => $theirs->ulid]);
        expect(app(Tenancy::class)->enter(2, fn () => app(ThemeResolver::class)->cssVariables())['sf-decor-mask'])->toBe('url(https://files.test/'.$theirs->storage_key.')');

        foreach ([$webp->ulid, $trashed->ulid] as $named) {
            decorSet(1, ['mask_ulid' => $named]);
            expect(decorFaq(1))->toContain('sf-section-head__rule')->not->toContain('sf-decor');
        }
    });

    it('is saved by the row\'s own ulid', function (): void {
        $mine = decorPng(1, 'vien-luu');
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle($input));
        $stored = fn (): array => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->first()->value);

        $save(['style' => 'wave', 'mask_ulid' => strtolower($mine->ulid)]);
        expect($stored())->toHaveKey('mask_ulid', $mine->ulid)->not->toHaveKey('mask_media')
            ->and(decorFaq(1))->toContain('class="sf-decor sf-decor--mask"');
    });

    it('writes nothing when its usage row cannot be written: the setting and the usage roll back together', function (): void {
        $first = decorPng(1, 'vien-truoc');
        $second = decorPng(1, 'vien-sau');
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle($input));
        $read = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
            SiteSetting::query()->where('key', 'heading_decor')->first()?->value,
            Mediable::query()->where('mediable_type', 'site_setting')->where('collection', HeadingDecorInput::MASK_COLLECTION)->pluck('media_id')->all(),
        ]);
        $save(['mask_ulid' => $first->ulid]);
        $before = $read();

        // The usage row is the last write of the save: failing there must undo the setting written before it.
        Mediable::creating(function (Mediable $row) use ($second): void {
            if ($row->media_id === $second->id) {
                throw new RuntimeException('usage row refused');
            }
        });
        // Caught inside the caller's transaction, as a request does: only the save's own transaction can undo it.
        app(Tenancy::class)->enter(1, fn () => expect(fn () => app(SetHeadingDecor::class)->handle(['style' => 'gear', 'mask_ulid' => $second->ulid]))
            ->toThrow(RuntimeException::class, 'usage row refused'));

        expect($before[0])->toHaveKey('mask_ulid', $first->ulid)->and($before[1])->toBe([$first->id])
            ->and($read())->toEqual($before);
    });

    it('looks the picture up once in a save, and the usage row is written from that read', function (): void {
        $mine = decorPng(1, 'vien-mot-lan');
        $this->actingAs(decorAdmin());
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'from "media"') ? 1 : 0;
        });

        app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['mask_ulid' => $mine->ulid]));

        expect($reads)->toBe(1);
    });

    it('refuses at save a row that is not this site\'s PNG outside the Trash, a malformed ulid and a mask named twice', function (): void {
        $mine = decorPng(1, 'vien-dung');
        $theirs = decorPng(2, 'vien-b');
        $webp = decorPng(1, 'vien-webp', 'image/webp');
        $trashed = decorPng(1, 'vien-rac');
        app(Tenancy::class)->enter(1, fn () => Media::query()->whereKey($trashed->id)->first()->delete());
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => fn () => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave'] + $input));

        foreach ([$theirs->ulid, $webp->ulid, $trashed->ulid, (string) Str::ulid(), 'not-a-ulid', $mine->storage_key, 7] as $ulid) {
            expect($save(['mask_ulid' => $ulid]))->toThrow(SettingsChangeRejected::class, 'image_invalid: mask_ulid');
        }
        // a filled key is refused by itself now, whatever is beside it
        expect($save(['mask_ulid' => $mine->ulid, 'mask_media' => $mine->storage_key]))->toThrow(SettingsChangeRejected::class, 'image_invalid: mask_media')
            ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->exists()))->toBeFalse()
            ->and(app(Tenancy::class)->enter(1, fn () => Mediable::query()->count()))->toBe(0);
    });

    it('is refused without the settings permission, and nothing is written', function (): void {
        $mine = decorPng(1, 'vien-quyen');
        $this->actingAs(decorAdmin(1, allowed: false));

        expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['mask_ulid' => $mine->ulid])))->toThrow(AuthorizationException::class)
            ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->exists()))->toBeFalse()
            ->and(app(Tenancy::class)->enter(1, fn () => Mediable::query()->count()))->toBe(0);
    });
});

describe('the mask in the library', function (): void {
    it('is listed as used under the heading decoration, its row follows each save and the setting\'s removal, and site B sees nothing', function (): void {
        $first = decorPng(1, 'vien-mot');
        $second = decorPng(1, 'vien-hai');
        $loose = decorPng(1, 'chua-dung');
        $otherPic = decorPng(2, 'vien-site-b');
        decorSet(2, ['mask_ulid' => $otherPic->ulid]);   // written directly: site B never saved through the admin
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle($input));
        $rows = fn (int $siteId = 1): array => app(Tenancy::class)->enter($siteId, fn (): array => Mediable::query()
            ->where('collection', HeadingDecorInput::MASK_COLLECTION)->where('mediable_type', 'site_setting')->orderBy('media_id')->pluck('media_id')->all());
        $read = static fn (int $siteId, Media $media): array => app(Tenancy::class)->enter($siteId, function () use ($media): array {
            $locator = app(MediaUsageLocator::class);
            $used = Media::query();
            $locator->constrain($used, true, true);
            $unused = Media::query();
            $locator->constrain($unused, false);

            return [$used->orderBy('id')->pluck('id')->all(), $unused->orderBy('id')->pluck('id')->all(), $locator->usagesFor($media, 'vi'), $locator->countsFor([$media])];
        });

        app()->setLocale('vi');
        $save(['mask_ulid' => $first->ulid]);
        [$used, $unused, $usages, $counts] = $read(1, $first);
        expect($rows())->toBe([$first->id])
            ->and($used)->toBe([$first->id])->and($unused)->toBe([$second->id, $loose->id])
            ->and($usages)->toBe([['kind' => 'site', 'role' => 'content', 'label' => 'Hoa văn dưới tiêu đề', 'url' => null]])
            ->and($counts)->toBe([$first->id => 1]);

        $save(['mask_ulid' => $second->ulid]);   // by its row, the only name a save takes
        expect($rows())->toBe([$second->id]);
        $save(['style' => 'wave']);
        expect($rows())->toBe([]);
        $save(['mask_ulid' => $second->ulid]);
        expect($rows())->toBe([$second->id]);
        $save([]);
        expect($rows())->toBe([]);

        [$used, $unused, $usages] = $read(2, $otherPic);
        expect($used)->toBe([])->and($unused)->toBe([$otherPic->id])->and($usages)->toBe([])->and($rows(2))->toBe([]);
    });

    // A mask named by its storage key is not drawn any more, so the reconcile records no usage for it.
    it('is recorded by the reconcile for a setting by ulid only, and a row with no setting is dropped', function (): void {
        $byUlid = decorPng(1, 'vien-ulid');
        $byKey = decorPng(2, 'vien-khoa');
        $other = decorPng(2, 'vien-ulid-b');
        decorSet(1, ['mask_ulid' => $byUlid->ulid]);
        decorSet(2, ['mask_media' => $byKey->storage_key]);
        $rows = fn (int $siteId): array => app(Tenancy::class)->enter($siteId, fn (): array => Mediable::query()
            ->where('collection', HeadingDecorInput::MASK_COLLECTION)->where('mediable_type', 'site_setting')->pluck('media_id')->all());

        $this->artisan('media:reconcile-content-usage')->assertSuccessful();
        expect($rows(1))->toBe([$byUlid->id])->and($rows(2))->toBe([]);

        decorSet(2, ['mask_ulid' => $other->ulid]);
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->delete());   // a road that skips the model
        $this->artisan('media:reconcile-content-usage')->assertSuccessful();
        expect($rows(1))->toBe([])->and($rows(2))->toBe([$other->id]);
    });
});

describe('a page that draws its heads before the tokens', function (): void {
    it('gives each site its own decoration, never the one drawn before', function (): void {
        decorSet(1, ['style' => 'laurel']);
        decorSet(2, ['style' => 'gear']);

        expect(decorFaq(1))->toContain('sf-decor--laurel')->not->toContain('sf-decor--gear')
            ->and(decorFaq(2))->toContain('sf-decor--gear')->not->toContain('sf-decor--laurel')
            ->and(decorFaq(1))->toContain('sf-decor--laurel');

        decorSet(2, ['style' => 'none']);
        expect(decorFaq(2))->not->toContain('sf-decor')->not->toContain('sf-section-head__rule');
    });

    it('does not keep the view factory holding a site\'s decoration', function (): void {
        decorSet(1, ['style' => 'laurel']);
        app(Tenancy::class)->enter(1, fn () => app(ThemeResolver::class)->cssVariables());

        expect(View::getShared())->not->toHaveKey('sfHeadingDecor');
    });

    it('drops the decoration the tokens used when the request ends', function (): void {
        decorSet(1, ['style' => 'laurel']);
        decorSet(2, ['style' => 'gear']);
        $used = app(Tenancy::class)->enter(1, function (): HeadingDecor {
            app(ThemeResolver::class)->cssVariables();

            return app(HeadingDecor::class);
        });

        app()->forgetScopedInstances();

        expect(app(HeadingDecor::class))->not->toBe($used)
            ->and(decorFaq(2))->toContain('sf-decor--gear')->not->toContain('sf-decor--laurel');
    });
});

describe('saving a mask', function (): void {
    it('needs no shape, and a shape saved after it replaces the mask', function (): void {
        $mine = decorPng(1, 'vien-rieng');
        $this->actingAs(decorAdmin());
        $save = fn (array $input) => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle($input));
        $stored = fn (): array => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->first()->value);

        $save(['mask_ulid' => $mine->ulid]);
        expect($stored()['style'])->toBe('')->and($stored()['mask_ulid'])->toBe($mine->ulid)
            ->and(decorFaq(1))->toContain('class="sf-decor sf-decor--mask"')->not->toContain('sf-section-head__rule');

        $save(['style' => 'wave']);
        expect($stored()['mask_ulid'])->toBe('')
            ->and(decorFaq(1))->toContain('class="sf-decor sf-decor--wave"')->not->toContain('sf-decor--mask');
    });

    it('wins over a saved shape when both are set', function (): void {
        $mine = decorPng(1, 'vien-rieng');
        $this->actingAs(decorAdmin());
        app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave', 'mask_ulid' => $mine->ulid]));   // by its row: a key is refused

        expect(decorFaq(1))->toContain('class="sf-decor sf-decor--mask"')->not->toContain('sf-decor--wave')
            ->and(decorFaq(1, ['heading_decor' => 'gear']))->toContain('sf-decor--gear');
    });
});

describe('the ground', function (): void {
    it('puts the decoration on the set\'s own colour on a dark or brand ground, even with a custom colour and a gradient', function (): void {
        decorSet(1, ['style' => 'wave', 'color' => 'custom', 'custom_color' => '#ff0000', 'gradient' => true, 'custom_color_2' => '#00ff00']);

        foreach (['dark', 'brand'] as $scheme) {
            $html = decorBlocks(1, [['type' => 'faq', 'props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']], 'bg' => 'scheme', 'scheme' => $scheme]]]);
            expect($html)->toContain('sf-s--sch-'.$scheme)->toContain('class="sf-decor sf-decor--wave sf-decor--grad"');
        }

        // The stylesheet repaints the decoration with the set's heading colour for exactly those grounds.
        $css = StorefrontCss::all();
        expect($css)->toContain(":is(.sf-band--dark, .sf-s--sch-dark, .sf-s--sch-brand, .sf-s--image) .sf-decor {\n    --sf-decor-c: var(--sch-head, var(--color-surface));\n    --sf-decor-c2: var(--sch-head, var(--color-surface));\n}")
            ->and($css)->toContain(".sf-band--dark .sf-decor {\n    --sf-decor-c: var(--color-surface);");
    });

    it('limits the width to 70% of the frame and hides the decoration from assistive technology', function (): void {
        $css = StorefrontCss::all();

        expect($css)->toContain("    width: var(--sf-decor-w, 15rem);\n    max-width: 70%;")
            ->and(decorFaq(1, ['heading_decor' => 'star']))->toContain('class="sf-decor sf-decor--star" aria-hidden="true"');

        foreach (HeadingDecor::STYLES as $style) {
            expect($css)->toContain(".sf-decor--{$style} {\n    --sf-decor-shape: url(\"data:image/svg+xml");
        }
    });
});

describe('the setting', function (): void {
    it('is saved behind the settings permission and refused without it', function (): void {
        $this->actingAs(decorAdmin(1, allowed: false));

        expect(fn () => app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave'])))->toThrow(AuthorizationException::class);
        expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'heading_decor')->exists()))->toBeFalse();

        auth()->logout();
        $this->actingAs(decorAdmin());
        app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave', 'color' => '700', 'width' => 'wide', 'weight' => 'light', 'align' => 'center']));

        $stored = app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'heading_decor')->first()->value);
        expect($stored)->toEqual([
            'style' => 'wave', 'color' => '700', 'custom_color' => '', 'gradient' => false, 'custom_color_2' => '',
            'align' => 'center', 'width' => 'wide', 'weight' => 'light', 'mask_ulid' => '', 'mask_keep_color' => false,
        ])->and(decorFaq(1))->toContain('class="sf-decor sf-decor--wave sf-decor--wide sf-decor--light"');

        // Saving nothing brings the plain rule back; the other site never changed.
        app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle([]));
        expect(decorFaq(1))->toContain('sf-section-head__rule')->not->toContain('sf-decor');
    });

    it('leaves another site\'s setting alone', function (): void {
        decorSet(2, ['style' => 'gear']);
        $this->actingAs(decorAdmin());
        app(Tenancy::class)->enter(1, fn () => app(SetHeadingDecor::class)->handle(['style' => 'wave']));

        expect(decorFaq(2))->toContain('sf-decor--gear')->and(decorFaq(1))->toContain('sf-decor--wave');
    });
});

describe('queries', function (): void {
    it('reads no more for a page with decorated headings than for one without', function (): void {
        $blocks = [
            ['type' => 'faq', 'props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']]]],
            ['type' => 'faq', 'props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']], 'heading_decor' => 'zigzag']],
            ['type' => 'features', 'props' => ['heading' => DECOR_HEADING, 'items' => [['title' => 'Đầu tiên ạ', 'text' => 'Ổn định ạ']]]],
        ];
        $queries = function () use ($blocks): int {
            app(StorefrontSettings::class)->forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            decorBlocks(1, $blocks);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $plain = $queries();
        decorSet(1, ['style' => 'wave', 'color' => 'custom', 'custom_color' => '#ff0000', 'gradient' => true, 'custom_color_2' => '#00ff00']);
        $decorated = $queries();

        expect($decorated)->toBe($plain);
    });

    it('adds at most one media read for a mask, however many heads the page has', function (): void {
        $png = decorPng(1, 'vien-truy-van');
        $count = function (int $heads): int {
            $blocks = array_fill(0, $heads, ['type' => 'faq', 'props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']]]]);
            app(StorefrontSettings::class)->forget();
            app()->forgetInstance(HeadingDecor::class);   // a request starts without the last one's mask lookup
            DB::flushQueryLog();
            DB::enableQueryLog();
            decorBlocks(1, $blocks);
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        decorSet(1, ['style' => 'wave']);
        $plain = $count(1);
        // a key names nothing, so only the settings naming the row draw a mask
        foreach ([['mask_ulid' => $png->ulid], ['mask_ulid' => $png->ulid, 'mask_media' => 'no/such/key.png']] as $setting) {
            decorSet(1, $setting);
            $one = $count(1);
            $five = $count(5);

            expect($one - $plain)->toBeLessThanOrEqual(1)->and($five)->toBe($one)
                ->and(decorBlocks(1, [['type' => 'faq', 'props' => ['heading' => DECOR_HEADING, 'items' => [['q' => 'Ổn không ạ', 'a' => 'Đáp ạ']]]]]))->toContain('sf-decor--mask');
        }
    });
});
