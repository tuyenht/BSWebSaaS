<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Provisioning\ContentPack\Applier;
use App\Modules\Provisioning\ContentPack\PackReader;
use App\Modules\Provisioning\ContentPack\PackRejected;
use App\Modules\Provisioning\ContentPack\Plan;
use App\Modules\Provisioning\ContentPack\PlanItem;
use App\Modules\Provisioning\ContentPack\Planner;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A content pack carries no facts of an official document, so a load never puts a post of the «Văn bản»
 * section on the website: it is refused whole, and the post stays as it was. The same when the pack
 * writes no post at all but makes the section, removes one nested in it or moves a category there: the
 * posts staff published under those categories would be official documents without their facts.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

const PLD_CATEGORY = 'tax:post_cat/van-ban';
const PLD_CHILD = 'tax:post_cat/van-ban/thong-bao';
const PLD_OUTSIDE = 'tax:post_cat/noi-bo';

/** The pack with a category for the documents, one under it and one outside (no post in them), and the sections given. */
function pldPack(string $folder, array $sections = []): void
{
    ContentPacks::edit($folder, 'taxonomies.json', function (array $data): array {
        $data['items'] = array_filter($data['items'], static fn (array $item): bool => ! in_array($item['key'], [PLD_CATEGORY, PLD_CHILD, PLD_OUTSIDE], true));
        array_push($data['items'], ['key' => PLD_CATEGORY, 'name' => ['vi' => 'Văn bản']], ['key' => PLD_CHILD, 'parent' => PLD_CATEGORY, 'name' => ['vi' => 'Thông báo']], ['key' => PLD_OUTSIDE, 'name' => ['vi' => 'Nội bộ']]);
        $data['items'] = array_values($data['items']);

        return $data;
    });
    file_put_contents($folder.'/sections.json', json_encode($sections + ['items' => []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> a section of the pack */
function pldSection(string $key, string $category): array
{
    return ['key' => 'section:'.$key, 'label' => $key, 'entry_type' => 'post', 'category' => $category, 'sort_order' => 5];
}

/** A post staff made under the category with this slug. */
function pldStaffPost(int $siteId, string $categorySlug, string $status = 'published'): int
{
    return ContentPacks::in($siteId, function () use ($categorySlug, $status): int {
        $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài của nhân viên', 'slug' => 'bai-'.$post->id, 'status' => $status, 'body' => ['blocks' => []]]);
        $post->assignCategories([(int) TaxonomyTranslation::query()->where('slug', $categorySlug)->value('taxonomy_id')]);

        return $post->id;
    });
}

/** @return list<string> the keys of the website's sections */
function pldSections(int $siteId): array
{
    return ContentPacks::in($siteId, fn (): array => ContentSection::query()->orderBy('key')->pluck('key')->all());
}

it('refuses to put an official document without its facts on the website', function (): void {
    ContentPacks::load();
    $find = fn (): Entry => Entry::query()->whereKey(EntryTranslation::query()->where('slug', 'ra-mat-website')->value('entry_id'))->firstOrFail();
    ContentPacks::in($this->siteId, function () use ($find): void {
        $post = $find();
        $post->update(['status' => 'draft']);
        $category = $post->primaryCategory();
        // the post's category is the section's, as the pack's own section for it or a new one
        $section = ContentSection::query()->whereHas('categories', fn ($q) => $q->where('taxonomy_id', $category?->id))->first()
            ?? ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $category?->id, 'permission_prefix' => 'entries', 'sort_order' => 9]);
        $section->forceFill(['key' => LegalDocumentSection::KEY])->save();
    });

    [$exit, $output] = ContentPacks::load('demo-co', ['post:ra-mat-website']);

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('number, issued_on, issuer');
    ContentPacks::in($this->siteId, fn () => expect($find()->status)->toBe('draft'));
});

it('refuses to make the section on a category that holds live posts without facts, in the Trash too', function (bool $trashed): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao');
    pldStaffPost($this->siteId, 'thong-bao', 'draft');
    if ($trashed) {
        ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->delete());
    }
    $before = pldSections($this->siteId);
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('issued_on or issuer: 1 (')->toContain('nothing was changed')
        ->and(pldSections($this->siteId))->toBe($before)
        ->and(ContentPacks::in($this->siteId, fn () => Entry::withTrashed()->findOrFail($post)->status))->toBe('published');
})->with(['on the website' => false, 'in the Trash' => true]);

it('makes the section on a category that holds only drafts, or live posts with their facts', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    pldStaffPost($this->siteId, 'van-ban', 'draft');
    $complete = pldStaffPost($this->siteId, 'thong-bao');
    ContentPacks::in($this->siteId, function () use ($complete): void {
        $facts = new LegalDocumentDetail(['entry_id' => $complete, 'doc_number' => '1/2026', 'issued_on' => '2026-03-01', 'issuer' => 'Chính phủ']);
        $facts->site_id = $this->siteId;
        $facts->save();
    });
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->toBe(0, $output)->and(pldSections($this->siteId))->toContain(LegalDocumentSection::KEY);
});

it('refuses to remove a section nested in the documents when its live posts would become documents without facts', function (): void {
    $documents = pldSection(LegalDocumentSection::KEY, PLD_CATEGORY);
    pldPack($this->folder, ['items' => [$documents, pldSection('notices', PLD_CHILD)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    pldStaffPost($this->siteId, 'thong-bao');
    pldStaffPost($this->siteId, 'thong-bao');
    pldPack($this->folder, ['items' => [$documents], 'remove' => ['section:notices']]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('issued_on or issuer: 2 (')
        ->and(pldSections($this->siteId))->toContain('notices');
});

it('refuses to move a category with a live post without facts under the section', function (): void {
    pldPack($this->folder, ['items' => [pldSection(LegalDocumentSection::KEY, PLD_CATEGORY)]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);
    $post = pldStaffPost($this->siteId, 'noi-bo');

    // a pack's category is matched under the parent its key names, so the move is added to the Applier's plan line
    $apply = fn () => ContentPacks::in($this->siteId, fn () => DB::transaction(function (): void {
        $planner = app(Planner::class);
        $plan = $planner->plan(app(PackReader::class)->read('demo-co'), (string) Site::query()->value('ulid'), 'Demo', ContentPacks::HOST);
        $items = array_map(static fn (PlanItem $planned): PlanItem => $planned->item->key !== PLD_OUTSIDE ? $planned
            : new PlanItem($planned->item, PlanItem::UPDATE, $planned->current, ['parent' => PLD_CATEGORY] + $planned->desired, null, $planned->recordId), $plan->items);
        app(Applier::class)->apply(new Plan($plan->pack, $plan->siteUlid, $plan->siteName, $plan->host, $items, [], [], [], $plan->ledger, $plan->media), $planner);
    }));
    $parent = fn (): ?int => ContentPacks::in($this->siteId, fn () => Taxonomy::query()->whereKey(TaxonomyTranslation::query()->where('slug', 'noi-bo')->value('taxonomy_id'))->value('parent_id'));

    expect($apply)->toThrow(PackRejected::class, 'issued_on or issuer: 1 (')
        ->and($parent())->toBeNull();

    // with a draft there the same move goes through
    ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->update(['status' => 'draft']));
    $apply();
    expect($parent())->not->toBeNull();
});

it('refuses to make the document library on a category that holds a live post without a file', function (): void {
    pldPack($this->folder);
    ContentPacks::load();
    $post = pldStaffPost($this->siteId, 'thong-bao');
    $before = pldSections($this->siteId);
    pldPack($this->folder, ['items' => [pldSection(DocumentLibrary::KEY, PLD_CATEGORY)]]);

    [$exit, $output] = ContentPacks::load();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('documents of the library without a file: 1 (')->toContain('nothing was changed')
        ->and(pldSections($this->siteId))->toBe($before);

    // with only a draft there the section is made
    ContentPacks::in($this->siteId, fn () => Entry::query()->findOrFail($post)->update(['status' => 'draft']));
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output)->and(pldSections($this->siteId))->toContain(DocumentLibrary::KEY);
});
