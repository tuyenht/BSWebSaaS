<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Tenancy\Context\Tenancy;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $withSnapshot = $preview->withSnapshot;
    $swap = $preview->swap;

    // The page editor's «Hẹn giờ đăng» on a scheduled page, then with a changed time that has passed (the
    // reason under the field); and the Home page, whose link is the website's root and locked.
    $planned = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $at = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'author_id' => $owner->id, 'published_at' => now()->addDays(3)->setTime(2, 30)]);
        $at->translations()->create(['locale' => 'vi', 'title' => 'Tuyển dụng', 'slug' => 'tuyen-dung', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $home = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $home->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'home', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return [$at, $home];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$planned[0]->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('id="entry-sched-at"', 'data-sched-band', 'data-status-btn');
    file_put_contents($dir.'/editor-scheduled.html', $html);
    $past = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $planned[0]->ulid])
        ->set('scheduleAt', now()->subDay()->format('Y-m-d\TH:i'))));
    expect($past)->toContain(e(__('entries.sched_err_past')));
    file_put_contents($dir.'/editor-scheduled-error.html', $swap($html, $past, 'admin\\.entries\\.editor'));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$planned[1]->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain(e(__('entries.ed.slug_home_hint')));
    file_put_contents($dir.'/editor-home.html', $html);
    // A new page: «Bắt đầu từ mẫu» over its empty body, and «Thứ tự» (the last place) in «Thuộc tính trang».
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/create')->assertOk()->getContent();
    expect($html)->toContain('data-page-start', e(__('entries.ed.start_title')), 'id="entry-ord"');
    file_put_contents($dir.'/editor-new-page.html', $html);

    // «Lịch sử phiên bản» on a live page with a few versions (published, edited, restored, one older than
    // history): the card's region, the full list, one version beside the form, the question before a
    // restore with unsaved changes, and the question when the restore is refused.
    [$livePage, $oldest] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu công ty', 'slug' => 'gioi-thieu-cong-ty', 'status' => 'draft', 'excerpt' => 'Về An Vinh',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Gia công cơ khí chính xác']]]]]);
        app(PublishEntry::class)->handle($entry->fresh(), 'vi', $owner);
        $oldest = EntryRevision::query()->where('entry_id', $entry->id)->sole();
        $oldest->forceFill(['created_at' => now()->subDays(6)])->save();
        EntryRevision::query()->create(['entry_id' => $entry->id, 'locale' => 'vi', 'kind' => RevisionKind::Baseline,
            'snapshot' => $oldest->snapshot, 'created_at' => now()->subDays(9)]);
        $translation = $entry->translationFor('vi');
        $translation->update(['title' => 'Về An Vinh', 'excerpt' => 'Hơn 20 năm gia công cơ khí',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Chào mừng đến An Vinh']], ['type' => 'richtext', 'props' => ['heading' => 'Năng lực']]]]]);
        app(RecordEntryRevision::class)->forLocale($entry->fresh(), $translation->fresh(), RevisionKind::Edit, $owner);

        return [$entry->fresh(), $oldest];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePage->ulid.'/edit')->assertOk()->getContent();
    $history = fn () => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $livePage->ulid])->call('loadRevisions');
    foreach ([
        'editor-revisions' => fn () => $history(),
        'editor-revisions-all' => fn () => $history()->set('revAllOpen', true),
        'editor-revisions-view' => fn () => $history()->call('viewRevision', $oldest->ulid),
        'editor-revisions-ask' => fn () => $history()->set('excerpt', 'Đang gõ dở')->call('askRestore', $oldest->ulid),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }
    expect(file_get_contents($dir.'/editor-revisions-ask.html'))->toContain(e(__('entries.rev.ask_dirty')));
    $refused = app(Tenancy::class)->enter(1, function () use ($history, $withSnapshot, $oldest, $livePage): string {
        $test = $history()->call('askRestore', $oldest->ulid);
        $livePage->delete();
        $part = $withSnapshot($test->call('restoreRevision'));
        $livePage->restore();

        return $part;
    });
    expect($refused)->toContain(e(__('entries.revision_err_entry_trashed')));
    file_put_contents($dir.'/editor-revisions-refused.html', $swap($html, $refused, 'admin\\.entries\\.editor'));
};
