<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\SiteTranslationBrief;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Catalog\Actions\ChangeProductSlug;
use App\Modules\Catalog\Actions\RenameProduct;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Catalog\Support\ProductSearchWords;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\RichTextSanitizer;

/**
 * One product as «Dịch bằng AI» fills its language versions (board 09, Ai\AiTranslationRun): the name,
 * the short description, the Google title and description, and the description (formatted text, sent
 * whole as one text and sanitized like the editor's own save).
 *
 * The version is written as a DRAFT (ProductTranslationDraft), never into the version visitors see and
 * never with an address: the product row locked first (ProductSearchWords::lock, as every writer of a
 * product's words takes it), then the draft. Nothing on the website reads a draft; a member publishes
 * it from the editor with «Đăng» (Catalog\Editor::publishDraft), which takes the link's lock, makes
 * sure the link is free and writes the address. Until it is saved the draft is marked «AI vừa dịch —
 * chưa kiểm». A language counts as filled when its visible version or its draft holds anything
 * (ProductLangStates::filled), so a member's own version is never written over. The link proposed is
 * made from the translated name (ChangeProductSlug::fromName); it is checked again on publishing.
 *
 * «Dịch lại bản X» (a language that holds text, the member having confirmed it is replaced) writes the
 * same DRAFT over the language's draft, keeping its link (the draft's, else the visible version's): the
 * version visitors see stays as it is until «Đăng», as a member's «Lưu nháp» there would keep it. The
 * language's fingerprint (version()) is its visible version and its draft, as read.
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
        'short' => 'catalog.ai.short_ask',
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

    public function lines(): array
    {
        // the short description keeps its lines, as the editor stores new text (plain, line breaks kept)
        return ['summary'];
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
        return ProductLangStates::filled($this->product->id);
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
        // the website (brand, tagline, short description); as fixed terms the product's categories, then the
        // website's other names the texts hold
        $brief = app(SiteTranslationBrief::class);
        $site = $brief->site($from, $to);

        return new TranslationContext(kind: 'product', brand: $site['brand'], targetBrand: $site['targetBrand'], roles: $roles,
            tagline: $site['tagline'], about: $site['about'], terms: $brief->productTerms($this->product->site_id, $this->product->id, $from, $to, $texts));
    }

    public function writable(array $segment, string $answer): bool
    {
        return $segment['id'] !== self::DESCRIPTION || self::cleaned($answer) !== null;
    }

    public function lock(): void
    {
        ProductSearchWords::lock($this->product->site_id, $this->product->id);
    }

    public function writeRefusal(array $codes): ?string
    {
        return null;   // a product is never scheduled
    }

    public function replaceRefusal(string $to): ?string
    {
        // the version visitors see is never written: the draft is, until «Đăng»
        return null;
    }

    public function version(string $to): string
    {
        $columns = ['name', 'slug', 'summary', 'seo_title', 'seo_description', 'description', 'updated_at'];
        $rows = [];
        foreach ([ProductTranslation::query(), ProductTranslationDraft::query()] as $query) {
            $rows[] = $query->where('product_id', $this->product->id)->where('locale', $to)->first($columns)?->getAttributes();
        }

        return AiTranslationRun::fingerprint($rows);
    }

    public function write(string $from, string $to, array $saved, array $values, array $byId, int $fieldsDone, bool $replace = false): array
    {
        $source = $saved['segments'] === [] ? null : $saved['segments'][0]['text'];
        $answer = $byId[self::DESCRIPTION] ?? null;
        $description = $answer !== null ? self::cleaned($answer) : null;
        $translated = $description !== null;
        if ($description === null) {
            // not translated (an answer with nothing left once sanitized never reaches here: the run
            // took it as one that did not come back, uncharged): the source's description, as stored,
            // counted as a text left in the source language
            $description = $source ?? '';
        }
        $name = RenameProduct::tidy(Cast::string($values['name'] ?? null));

        // a language translated again keeps its link (its draft's, else the version visitors see);
        // otherwise it holds nothing (checked under the product row lock just before): the link is made
        // from the translated name, else from the source's, and checked again when the draft is published
        $slug = $replace ? $this->keptSlug($to) : '';
        $category = $this->product->primaryCategory();
        if ($slug === '') {
            $slug = app(ChangeProductSlug::class)->fromName($name, $to, $this->product->id, $category);
        }
        if ($slug === '') {
            $slug = app(ChangeProductSlug::class)->fromName(Cast::string($saved['fields']['name'] ?? null), $to, $this->product->id, $category);
        }
        $draft = ProductTranslationDraft::query()->updateOrCreate(['product_id' => $this->product->id, 'locale' => $to], [
            'name' => $name,
            'slug' => $slug,
            'description' => $description !== '' ? $description : null,
            'summary' => $values['summary'] ?? null,
            'seo_title' => $values['seo_title'] ?? null,
            'seo_description' => $values['seo_description'] ?? null,
        ]);
        if ($replace) {
            // saved again, even with the same text: the language's fingerprint moves on
            AiTranslationRun::movedOn($draft);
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

    /** The link the language holds now: its draft's, else its visible version's; '' when it has none. */
    private function keptSlug(string $to): string
    {
        foreach ([ProductTranslationDraft::query(), ProductTranslation::query()] as $query) {
            $slug = trim(Cast::string($query->where('product_id', $this->product->id)->where('locale', $to)->value('slug')));
            if ($slug !== '') {
                return $slug;
            }
        }

        return '';
    }

    /** The description as the editor's own save keeps it; null when nothing is left of it. */
    private static function cleaned(string $html): ?string
    {
        $html = app(RichTextSanitizer::class)->full($html);

        return $html !== '' && ! self::blank($html) ? $html : null;
    }

    /** A description with no word and no picture, video or embed (ProductLangStates counts it as empty). */
    private static function blank(string $html): bool
    {
        return ! PlainText::htmlHasVisible($html)
            && preg_match('/<(img|video|iframe)/i', $html) !== 1;
    }
}
