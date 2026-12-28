<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveEntrySeo;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Livewire\Livewire;

/*
 * A page taken off the website keeps each language as it was: «published» there means "the text that was
 * on the website", so it comes back with the page. A text rewritten meanwhile is not that text: it goes on
 * the website only by being published itself (Cms\Support\TranslationStatus), whichever admin road wrote it.
 */

/** A page of site 1 that was on the website in Vietnamese and English and now stands at $status. */
function lowPage(string $status): Entry
{
    SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    $page = Entry::query()->create(['type' => 'page', 'status' => $status, 'published_at' => $status === 'scheduled' ? now()->addDay() : now()->subDay(), 'meta' => []]);
    foreach (['vi' => 'Giới thiệu', 'en' => 'About us'] as $locale => $title) {
        $page->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => 'low-'.$locale, 'status' => 'published', 'body' => ['blocks' => []]]);
        app(RouteSync::class)->sync($page, $locale, 'low-'.$locale);   // it was on the website: its address stays
    }

    return $page->fresh() ?? $page;
}

/** @return array<string, string> */
function lowStatuses(Entry $page): array
{
    return $page->translations()->orderBy('locale')->pluck('status', 'locale')->all();
}

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    $this->editor = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($this->editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']));
    $this->editor = $this->editor->fresh();
});

it('takes a page\'s language renamed from the list off the website out of the ones that come back with it', function (string $status, string $after): void {
    app(Tenancy::class)->enter(1, function () use ($status, $after): void {
        $page = lowPage($status);

        // the same title again changes nothing
        Livewire::actingAs($this->editor)->test(Index::class)->call('saveTitle', $page->ulid, 'Giới thiệu');
        expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published']);

        Livewire::actingAs($this->editor)->test(Index::class)->call('saveTitle', $page->ulid, 'Giới thiệu mới');
        expect($page->fresh()->translationFor('vi')?->title)->toBe('Giới thiệu mới')
            ->and(lowStatuses($page))->toBe(['en' => 'published', 'vi' => $after]);
    });
})->with([['draft', 'draft'], ['archived', 'archived'], ['published', 'published']]);

it('takes a page\'s language given another link in the list out too, so its address moves when it is published itself', function (string $status, string $after): void {
    app(Tenancy::class)->enter(1, function () use ($status, $after): void {
        $page = lowPage('published');
        foreach (['vi', 'en'] as $locale) {
            app(RouteSync::class)->sync($page, $locale, 'low-'.$locale);
        }
        $page->update(['status' => $status]);
        $address = fn (): ?string => SiteRoute::query()->where('entry_id', $page->id)->where('locale', 'vi')->value('path');
        $old = $address();

        Livewire::actingAs($this->editor)->test(Index::class)->call('saveSlug', $page->ulid, 'lien-ket-moi');
        expect($page->fresh()->translationFor('vi')?->slug)->toBe('lien-ket-moi')
            ->and(lowStatuses($page))->toBe(['en' => 'published', 'vi' => $after]);

        if ($status !== 'published') {
            app(PublishEntry::class)->handle($page->fresh(), 'en', $this->editor);
            expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => $after])->and($address())->toBe($old);
            app(PublishEntry::class)->handle($page->fresh(), 'vi', $this->editor);
            expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published']);
        }
        expect($address())->toContain('lien-ket-moi')->not->toBe($old);
    });
})->with([['draft', 'draft'], ['archived', 'archived'], ['published', 'published']]);

it('publishes the other language without the rewritten one, which goes live when it is published itself', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = lowPage('draft');
        Livewire::actingAs($this->editor)->test(Index::class)->call('saveTitle', $page->ulid, 'Chưa ai đọc lại');

        app(PublishEntry::class)->handle($page->fresh(), 'en', $this->editor);
        expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'draft']);

        app(PublishEntry::class)->handle($page->fresh(), 'vi', $this->editor);
        expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published']);
    });
});

it('takes a language whose Google text was rewritten in the review inbox out of the ones that come back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = lowPage('pending');
        $save = app(SaveEntrySeo::class);

        expect($save->handle($page, $this->editor, 'en', '', '', SaveEntrySeo::print($page->translationFor('en'))))->toBeNull()
            ->and(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published'])
            ->and($save->handle($page, $this->editor, 'en', 'New title', '', SaveEntrySeo::print($page->translationFor('en'))))->toBeNull()
            ->and(lowStatuses($page))->toBe(['en' => 'pending', 'vi' => 'published']);
    });
});

it('drops a scheduled page\'s language to a draft when the editor rewrites it, and leaves one saved unchanged', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = lowPage('scheduled');
        $open = fn () => Livewire::actingAs($this->editor)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en']);

        $open()->call('save')->assertHasNoErrors();
        expect(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published']);

        // the editor's own note is no text visitors read
        $open()->set('focusKeyword', 'about')->call('save')->assertHasNoErrors();
        expect($page->fresh()->translationFor('en')?->focus_keyword)->toBe('about')
            ->and(lowStatuses($page))->toBe(['en' => 'published', 'vi' => 'published']);

        $open()->set('title', 'About us, rewritten')->call('save')->assertHasNoErrors();
        expect($page->fresh()->translationFor('en')?->title)->toBe('About us, rewritten')
            ->and($page->fresh()->status)->toBe('scheduled')
            ->and(lowStatuses($page))->toBe(['en' => 'draft', 'vi' => 'published']);
    });
});
