<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Models\ContentSection;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A content pack carries no facts of an official document, so a load never puts a post of the «Văn bản»
 * section on the website: it is refused whole, and the post stays as it was.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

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
