<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Catalog\Actions\ChangeProductSlug;
use App\Modules\Catalog\Actions\RenameProduct;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Support\ProductSearchWords;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Tenancy\Context\SiteIdentity;

/**
 * One product as «Dịch bằng AI» fills its language versions (board 09, Ai\AiTranslationRun): the name,
 * the short description, the Google title and description, and the description (formatted text, sent
 * whole as one text and sanitized like the editor's own save).
 *
 * The version is written the way a member's save in that language writes it (Catalog\Editor::
 * persistTranslation): the product row locked first (ProductSearchWords::lock), then its version, and,
 * when the product is published, its address in that language (RouteSync). A product has no draft
 * per language: it is published as a whole, so the version of a published product is on the website at
 * once, marked «AI vừa dịch — chưa kiểm» in the editor until it is saved. The link is made from the
 * translated name and made free for the language (ChangeProductSlug::fromName), an existing one kept.
 *
 * @phpstan-import-type Saved from AiTranslatable
 * @phpstan-import-type Written from AiTranslatable
 */
final readonly class ProductAiItem implements AiTranslatable
{
    /** The id of the description's one text among the texts sent. */
    private const string DESCRIPTION = 'description';

    private const array WORDS = [
        'source' => 'catalog.ai.err_source',
        'long' => 'catalog.ai.err_long',
        'size' => 'catalog.ai.err_size',
        'cut' => 'catalog.ai.r_cut',
    ];

    private const array ROLES = [
        'name' => TranslationRole::Title,
        'summary' => TranslationRole::Excerpt,
        'seo_title' => TranslationRole::SeoTitle,
        'seo_description' => TranslationRole::SeoDescription,
    ];

    public function __construct(private Product $product) {}

    public function fields(): array
    {
        // the name as the editor and the list keep it; the others as the editor writes new text (255)
        return ['name' => RenameProduct::MAX, 'summary' => 255, 'seo_title' => 255, 'seo_description' => 255];
    }

    public function saved(string $from): ?array
    {
        $source = ProductTranslation::query()->where('product_id', $this->product->id)->where('locale', $from)
            ->first(['id', 'name', 'summary', 'seo_title', 'seo_description', 'description']);
        if ($source === null || trim($source->name) === '') {
            return null;
        }
        $fields = [];
        foreach (array_keys($this->fields()) as $field) {
            $value = Cast::string($source->getAttribute($field));
            if (trim($value) !== '') {
                $fields[$field] = $value;
            }
        }
        $description = Cast::string($source->description);
        $segments = self::blank($description) ? [] : [['id' => self::DESCRIPTION, 'type' => 'html', 'text' => $description]];

        return ['fields' => $fields, 'body' => [], 'segments' => $segments];
    }

    public function filled(): array
    {
        return array_map(static fn (array $state): int => $state['done'], ProductLangStates::read($this->product->id, false));
    }

    public function partKey(string $to): string
    {
        return 'product:'.$this->product->id.':'.$to;
    }

    public function context(string $from, string $to, array $fields, array $texts): TranslationContext
    {
        $roles = [];
        foreach ($fields as $field => $value) {
            $role = self::ROLES[$field] ?? null;
            $position = array_search($value, $texts, true);
            if ($role !== null && is_int($position)) {
                $roles[$position][] = $role;
            }
        }
        $brand = self::brand($from);
        $own = self::brand($to);

        return new TranslationContext(kind: 'product', brand: $brand, targetBrand: $own !== $brand ? $own : null, roles: $roles);
    }

    public function lock(): void
    {
        ProductSearchWords::lock($this->product->site_id, $this->product->id);
    }

    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone): array
    {
        $source = $saved['segments'] === [] ? null : $saved['segments'][0]['text'];
        $answer = $byId[self::DESCRIPTION] ?? null;
        $description = $answer !== null ? app(RichTextSanitizer::class)->full($answer) : '';
        $translated = $description !== '' && ! self::blank($description);
        if (! $translated) {
            // not translated (or nothing left once sanitized): the source's description, as it is stored
            $description = $source ?? '';
        }
        $name = Cast::string($values['name'] ?? null);

        $target = $this->product->translations()->where('locale', $to)->first()
            ?? new ProductTranslation(['product_id' => $this->product->id, 'locale' => $to]);
        $slug = Cast::string($target->getAttribute('slug'));
        if (trim($slug) === '') {
            $category = $this->product->primaryCategory();
            $slug = app(ChangeProductSlug::class)->fromName($name, $to, $this->product->id, $category);
            if ($slug === '') {
                // a name that leaves no usable letter: the link of the source's name, made free the same way
                $slug = app(ChangeProductSlug::class)->fromName(Cast::string($saved['fields']['name'] ?? null), $to, $this->product->id, $category);
            }
        }
        $target->fill([
            'name' => $name,
            'slug' => $slug,
            'description' => $description !== '' ? $description : null,
            'summary' => $values['summary'] ?? null,
            'seo_title' => $values['seo_title'] ?? null,
            'seo_description' => $values['seo_description'] ?? null,
        ])->save();
        if ($this->product->status === 'published') {
            app(RouteSync::class)->syncProduct($this->product->id, $this->product->primaryCategory(), $to, $slug);
        }

        return [
            'head' => Cast::string(__('entries.ai.r_prose', ['lang' => LangBar::name($to), 'texts' => $fieldsDone + ($translated ? 1 : 0)])),
            'left' => $source !== null && ! $translated ? 1 : 0,
            'tail' => [],
        ];
    }

    public function words(string $what): string
    {
        return self::WORDS[$what] ?? 'entries.ai.err_failed';
    }

    public function markKey(int $siteId, string $locale): string
    {
        return self::markKeyOf($siteId, $this->product->ulid, $locale);
    }

    /**
     * The «AI vừa dịch» marks of one product's versions, by language: the source language and the report.
     *
     * @param  list<string>  $locales
     * @return array<string, array{from: string, lines: list<string>}>
     */
    public static function marks(string $ulid, array $locales): array
    {
        return AiTranslationRun::marks(static fn (int $siteId, string $locale): string => self::markKeyOf($siteId, $ulid, $locale), $locales);
    }

    /** The version was saved from the editor: it is no longer «AI vừa dịch — chưa kiểm». */
    public static function forget(string $ulid, string $locale): void
    {
        AiTranslationRun::forget(static fn (int $siteId, string $locale): string => self::markKeyOf($siteId, $ulid, $locale), $locale);
    }

    private static function markKeyOf(int $siteId, string $ulid, string $locale): string
    {
        return "product-ai-translated:v1:{$siteId}:{$ulid}:{$locale}";
    }

    /** A description with no word and no picture, video or embed (ProductLangStates counts it as empty). */
    private static function blank(string $html): bool
    {
        return trim((string) preg_replace('/<[^>]*>|&nbsp;|\s|\x{00a0}/u', '', $html)) === ''
            && preg_match('/<(img|video|iframe)/i', $html) !== 1;
    }

    private static function brand(string $locale): ?string
    {
        $name = trim(Cast::string(app(SiteIdentity::class)->for($locale)['name'] ?? null));

        return $name !== '' ? $name : null;
    }
}
