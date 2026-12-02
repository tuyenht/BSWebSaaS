<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Livewire\Livewire;

/*
 * meta.image_url holds a glyph name or an outside address; a storage key left there is not read. The
 * list's small picture is drawn only for a file of ours (the cover's row): a glyph name asked the media
 * host for a file that does not exist, and an outside address is not fetched by an admin's browser.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

it('draws the row picture for a stored file only, never for a glyph name or an outside address', function (): void {
    $user = User::factory()->create();
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Bài viết', 'entry_type' => 'post', 'permission_prefix' => 'entries', 'sort_order' => 1]);
        // the row draws its picture; the key of a real file (drawn before by this test) does not any more
        $media = Media::query()->create([
            'collection' => 'posts', 'slug' => 'may-tien', 'hash' => str_repeat('e', 64),
            'storage_key' => siteCode(1).'/posts/may-tien-eeeeeeeeeeee.webp', 'disk' => 'r2', 'mime' => 'image/webp', 'size' => 1024,
        ]);
        Media::query()->create([
            'collection' => 'posts', 'slug' => 'may-han', 'hash' => str_repeat('f', 64),
            'storage_key' => $key = siteCode(1).'/posts/may-han-0123456789ab.webp', 'disk' => 'r2', 'mime' => 'image/webp', 'size' => 1024,
        ]);
        foreach (['dong' => $media, 'khoa' => $key, 'hinh' => 'shield', 'ngoai' => 'https://example.com/a.jpg', 'khong' => null] as $slug => $cover) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $user->id, 'cover_media_id' => $cover instanceof Media ? $cover->id : null, 'meta' => is_string($cover) ? ['image_url' => $cover] : []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài '.$slug, 'slug' => 'bai-'.$slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
        }

        $html = Livewire::withQueryParams(['section' => 'posts'])->actingAs($user->fresh())->test(Index::class, ['section' => 'posts'])->assertOk()->html();

        preg_match_all('/<span class="list-th" title="[^"]*"><img src="([^"]*)"/', $html, $pictures);
        expect($pictures[1])->toHaveCount(1)
            ->and($pictures[1][0])->toContain('/posts/may-tien-eeeeeeeeeeee.webp')
            ->and($html)->not->toContain('may-han-0123456789ab')
            ->and($html)->not->toContain('example.com')
            ->and($html)->not->toContain('/shield')
            ->and(substr_count($html, 'class="list-th" data-img="0"'))->toBe(4);
    });
});

it('gives the review inbox a cover address for a stored file only', function (): void {
    $address = new ReflectionMethod(ReviewInbox::class, 'coverUrl');
    $inbox = new ReviewInbox;

    expect($address->invoke($inbox, 'an-vinh/posts/may-han-0123456789ab.webp'))->toContain('an-vinh/posts/may-han-0123456789ab.webp')
        ->and($address->invoke($inbox, 'shield'))->toBeNull()
        ->and($address->invoke($inbox, 'https://example.com/a.jpg'))->toBeNull()
        ->and($address->invoke($inbox, ''))->toBeNull();
});
