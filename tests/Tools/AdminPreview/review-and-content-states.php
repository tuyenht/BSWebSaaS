<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\LeadTrash;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $withSnapshot = $preview->withSnapshot;
    $swap = $preview->swap;

    // Hộp duyệt (design board 17): three posts of «Dự án» waiting, two of them ticked with the bar
    // «Đã chọn 2 bài · Duyệt đăng 2 bài · Bỏ chọn», the reason dialog of «Trả lại» with «Giao cho»,
    // and «Chưa tải được hộp duyệt» when the queue cannot be read.
    $writer = User::factory()->create(['name' => 'Lê Văn Hùng']);
    $waiting = app(Tenancy::class)->enter(1, function () use ($writer): array {
        grantRole($writer, 'writer', ['entries.create', 'entries.edit.own', 'entries.submit']);
        $categoryId = (int) ContentSection::query()->where('key', 'pv-news')->value('taxonomy_id');
        $ulids = [];
        foreach ([['Lắp đặt dây chuyền CNC cho nhà máy Bình Dương', 'lap-dat-cnc'], ['Bảo trì hệ thống khí nén', 'bao-tri-khi-nen'], ['Gia công khuôn ép nhựa', 'gia-cong-khuon']] as [$title, $slug]) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $writer->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft',
                'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Dự án hoàn thành đúng tiến độ, bàn giao cho khách trong tháng 10.']]]]]]);
            $entry->assignCategories([$categoryId]);
            app(ApplyEntryWorkflowTransition::class)->handle($entry->fresh(), 'vi', $writer->fresh(), 'submit');
            $ulids[] = (string) $entry->ulid;
        }

        return $ulids;
    });
    // the inbox opens on «Giao cho tôi»: hand the three posts to the owner so that tab holds them
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereIn('ulid', $waiting)->update(['assigned_to' => $owner->id]));
    $this->flushSession();
    app('livewire')->flushState();
    $inboxPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review')->assertOk()->getContent();
    expect($inboxPage)->toContain('Bảo trì hệ thống khí nén', 'data-inbox-pick');
    file_put_contents($dir.'/review-inbox.html', $inboxPage);
    $reviewInbox = 'review-inbox';
    $reading = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)->call('open', $waiting[0])));
    expect($reading)->toContain('data-inbox-track', 'data-inbox-progress');
    file_put_contents($dir.'/review-inbox-reading.html', $swap($inboxPage, $reading, $reviewInbox));
    $picked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)
        ->call('togglePick', $waiting[0])->call('togglePick', $waiting[1])));
    expect($picked)->toContain(e(__('admin.inbox.picked', ['count' => 2])), e(__('admin.inbox.bulk_ok', ['count' => 2])));
    file_put_contents($dir.'/review-inbox-bulk.html', $swap($inboxPage, $picked, $reviewInbox));
    $note = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)
        ->call('open', $waiting[1])->call('askNote', 'reject')->assertSet('noteOpen', true)));
    expect($note)->toContain('id="inbox-note"', 'Lê Văn Hùng');
    file_put_contents($dir.'/review-inbox-note.html', $swap($inboxPage, $note, $reviewInbox));
    $failRead = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$failRead): void {
        if ($failRead && str_contains($query, '"workflow_state" in')) {
            throw new QueryException('pgsql', $query, $bindings, new PDOException('server closed the connection'));
        }
    });
    $failed = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)));
    $failRead = false;
    expect($failed)->toContain(e(__('admin.inbox.err_load_title')));
    file_put_contents($dir.'/review-inbox-error.html', $swap($inboxPage, $failed, $reviewInbox));

    // «Trình sửa bài/trang» (design board 07) on a live post of «Dự án», whose edits wait in a pending
    // change: the writer's band before sending (with «Gửi duyệt thay đổi»), the question before
    // «Bỏ thay đổi»; then, once sent, the reviewer's band (approve / return, discard locked with its
    // reason), «So sánh», the question before «Duyệt đăng thay đổi» and the note of «Trả lại».
    $staleTab = null;
    $livePost = app(Tenancy::class)->enter(1, function () use ($owner, $writer, $waiting, &$staleTab): Entry {
        $entry = Entry::query()->where('ulid', $waiting[2])->firstOrFail();
        app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $owner, 'approve');
        // a tab opened before the change below was saved: its next save is refused as stale («Chưa làm được» with «Tải lại»)
        $staleTab = Livewire::actingAs($writer->fresh())->test(Editor::class, ['ulid' => $entry->ulid]);
        app(SaveEntryDraft::class)->handle($entry->fresh(), $writer->fresh(), 'vi', [
            'title' => 'Gia công khuôn ép nhựa cho ngành ô tô',
            'excerpt' => 'Khuôn 2 tầng, bàn giao tháng 11.',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => ['Dự án hoàn thành sớm một tuần, khách nhận khuôn trong tháng 11.']]]]],
        ]);

        return $entry->fresh();
    });
    $this->flushSession();
    $html = $this->actingAs($writer->fresh())->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-change-band', 'wire:click="submitChange"');
    file_put_contents($dir.'/editor-change-draft.html', $html);
    $discardAsk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($writer->fresh())
        ->test(Editor::class, ['ulid' => $livePost->ulid])->call('askDiscardChange')));
    expect($discardAsk)->toContain(e(__('entries.chg.discard_title')));
    file_put_contents($dir.'/editor-change-discard.html', $swap($html, $discardAsk, 'admin\\.entries\\.editor'));
    app(Tenancy::class)->enter(1, function () use ($livePost, $writer): void {
        $change = EntryDraft::query()->where('entry_id', $livePost->id)->sole();
        app(ApplyEntryDraftTransition::class)->handle($livePost->fresh(), 'vi', $writer->fresh(), 'submit', $change->version());
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$livePost->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-change-band', e(__('entries.change_err_change_pending')));
    file_put_contents($dir.'/editor-change-sent.html', $html);
    $review = fn () => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $livePost->ulid]);
    foreach ([
        'editor-change-diff' => fn () => $review()->call('openChangeDiff'),
        'editor-change-apply' => fn () => $review()->call('askApplyChange'),
        'editor-change-return' => fn () => $review()->call('openChangeReturn')->call('returnChange'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($html, $part, 'admin\\.entries\\.editor'));
    }
    // «Chưa làm được»: the writer's save of the sent change (no «Tải lại»), and the stale tab's (with it)
    $locked = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($writer->fresh())
        ->test(Editor::class, ['ulid' => $livePost->ulid])->set('excerpt', 'Gõ thêm sau khi gửi')->call('save')));
    expect($locked)->toContain('data-entry-refusal', e(__('entries.refuse.t_locked')), e(__('entries.change_err_change_locked')))->not->toContain('data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused.html', $swap($html, $locked, 'admin\\.entries\\.editor'));
    $stale = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($staleTab->set('excerpt', 'Gõ ở tab cũ')->call('save')));
    expect($stale)->toContain('data-entry-refusal', e(__('entries.refuse.t_save')), e(__('entries.change_err_change_stale')), 'data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused-stale.html', $swap($html, $stale, 'admin\\.entries\\.editor'));
    // «Tải lại» there, with the typed text: «Tải bản mới nhất?» names the field it would replace
    $ask = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($staleTab->call('reloadChange')));
    expect($ask)->toContain('data-entry-reload-ask', e(__('entries.refuse.reload_title')), e(__('entries.refuse.reload_ok')), e(__('entries.refuse.reload_stay')));
    file_put_contents($dir.'/editor-change-reload-ask.html', $swap($html, $ask, 'admin\\.entries\\.editor'));
    // «Chưa cập nhật được website» on a live page whose change would move its live sub-page to an address
    // other content holds (the page's own new link is free): the dialog names that address
    // pages nested under their parent's address, so the change's new link moves the sub-page (the request's memo forgotten)
    $permalinks = app(Tenancy::class)->enter(1, function (): mixed {
        $was = SiteSetting::query()->where('group_name', 'permalinks')->where('key', 'pages')->value('value');
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => 'nested']]);

        return $was;
    });
    app()->forgetScopedInstances();
    [$subPage, $subPageTeam, $subPageOther] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $live = function (string $title, string $slug, ?Entry $parent) use ($owner): Entry {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id, 'parent_id' => $parent?->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            app(PublishEntry::class)->handle($entry->fresh(), 'vi', $owner);

            return $entry->fresh();
        };
        $plant = $live('Nhà máy', 'nha-may', null);
        $team = $live('Xưởng gia công CNC', 'xuong-gia-cong-cnc', $plant);
        app(SaveEntryDraft::class)->handle($plant, $owner, 'vi', ['slug' => 'gioi-thieu-nha-may']);
        $other = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $owner->id]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu-nha-may/xuong-gia-cong-cnc', 'entry_id' => $other->id]);

        return [$plant, $team, $other];
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$subPage->ulid.'/edit')->assertOk()->getContent();
    $refusedSub = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)
        ->test(Editor::class, ['ulid' => $subPage->ulid])->call('askApplyChange')->call('applyChange')));
    expect($refusedSub)->toContain('data-entry-refusal', e(__('entries.refuse.t_apply')), e(__('entries.change_err_subpage_path_taken', ['path' => '/gioi-thieu-nha-may/xuong-gia-cong-cnc'])))
        ->not->toContain('data-refusal-reload');
    file_put_contents($dir.'/editor-change-refused-subpage.html', $swap($html, $refusedSub, 'admin\\.entries\\.editor'));
    // gone again, so the screens below (the review inbox's changes among them) stay as they were
    app(Tenancy::class)->enter(1, function () use ($permalinks, $subPage, $subPageTeam, $subPageOther): void {
        foreach ([$subPageOther, $subPageTeam, $subPage] as $page) {
            $page->forceDelete();
        }
        $setting = SiteSetting::query()->where('group_name', 'permalinks')->where('key', 'pages')->sole();
        $permalinks === null ? $setting->delete() : $setting->update(['value' => $permalinks]);
    });
    app()->forgetScopedInstances();
    expect(file_get_contents($dir.'/editor-change-diff.html'))->toContain('data-change-diff')
        ->and(file_get_contents($dir.'/editor-change-return.html'))->toContain(e(__('entries.chg.return_err')));

    // Hộp duyệt (design board 17) once that change is sent: «Thay đổi của bài đang đăng» above the
    // posts waiting, with «So sánh», the question before «Duyệt đăng thay đổi» and the note of «Trả lại»
    // left empty.
    $this->flushSession();
    app('livewire')->flushState();
    $inboxPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review')->assertOk()->getContent();
    expect($inboxPage)->toContain('data-chg-card', 'Gia công khuôn ép nhựa cho ngành ô tô', 'data-inbox-pick');
    file_put_contents($dir.'/review-inbox-changes.html', $inboxPage);
    $changes = fn () => Livewire::actingAs($owner)->test(ReviewChanges::class);
    foreach ([
        'review-inbox-changes-diff' => fn () => $changes()->call('openChange', $livePost->ulid, 'view'),
        'review-inbox-changes-approve' => fn () => $changes()->call('openChange', $livePost->ulid, 'approve'),
        'review-inbox-changes-return' => fn () => $changes()->call('openChange', $livePost->ulid, 'return')->call('confirmChange'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($inboxPage, $part, 'admin\\.entries\\.review-changes'));
    }
    expect(file_get_contents($dir.'/review-inbox-changes-diff.html'))->toContain('data-change-diff')
        ->and(file_get_contents($dir.'/review-inbox-changes-approve.html'))->toContain(e(__('entries.chg.ask_now')))
        ->and(file_get_contents($dir.'/review-inbox-changes-return.html'))->toContain(e(__('entries.chg.return_err')));

    // «Tải danh sách về máy» from the leads list's ⋮: the dialog asking for the password, the same
    // dialog after a wrong one, and the message naming the file once the password is right.
    $leadsPage = (string) file_get_contents($dir.'/leads.html');
    $inbox = fn () => Livewire::actingAs($owner)->test(Inbox::class)->call('openExport')->assertSet('exportOpen', true);
    foreach ([
        'leads-export' => fn () => $inbox(),
        'leads-export-error' => fn () => $inbox()->call('confirmExport', 'chua-dung')->assertSet('exportError', __('leads.export_pw_wrong')),
        'leads-export-done' => fn () => $inbox()->call('confirmExport', 'a-strong-password')->assertSet('exportOpen', false)->assertDispatched('leads-export-ready'),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($leadsPage, $part, 'app\\.modules\\.admin\\.livewire\\.forms\\.inbox'));
    }
    // «Thời hạn lưu giữ liên hệ» from the same ⋮: the dialog on the 24 months of a website that never
    // chose, the same with «Không tự xóa» picked (the law warning), and the message once saved.
    $retention = fn () => Livewire::actingAs($owner)->test(Inbox::class)->call('openRetention')->assertSet('retentionOpen', true);
    foreach ([
        'leads-retention' => fn () => $retention()->assertSet('retentionPick', '24'),
        'leads-retention-none' => fn () => $retention()->set('retentionPick', 'none'),
        'leads-retention-saved' => fn () => $retention()->set('retentionPick', '36')->call('saveRetention')->assertSet('retentionOpen', false),
    ] as $name => $state) {
        $part = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($state()));
        file_put_contents($dir.'/'.$name.'.html', $swap($leadsPage, $part, 'app\\.modules\\.admin\\.livewire\\.forms\\.inbox'));
    }
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', LeadRetention::GROUP)->where('key', LeadRetention::KEY)->delete());
    expect(file_get_contents($dir.'/leads-retention.html'))->toContain('id="lr-opt-24"', e(__('leads.ret_spam')))
        ->and(file_get_contents($dir.'/leads-retention-none.html'))->toContain(e(__('leads.ret_none_warn_1')))
        ->and(file_get_contents($dir.'/leads-retention-saved.html'))->toContain(e(__('leads.ret_saved', ['months' => 36])));
    expect(file_get_contents($dir.'/leads-export.html'))->toContain('id="lx-pw"', e(__('leads.export_pw_hint')))
        ->and(file_get_contents($dir.'/leads-export-error.html'))->toContain('aria-invalid="true"', e(__('leads.export_pw_wrong')))
        ->and(file_get_contents($dir.'/leads-export-done.html'))->toContain('data-tone="success"');
    expect(file_get_contents($dir.'/lead-trashed-toast.html'))->toContain(e(__('leads.toast_trashed')), 'undoLast')
        ->and(file_get_contents($dir.'/leads-trash.html'))->toContain('Lê Văn Tùng', e(__('leads.trash_days_left', ['n' => LeadTrash::daysLeft(now()->subDays(12), now())])))
        ->and(file_get_contents($dir.'/lead-trash-detail.html'))->toContain('data-state="in-trash"', 'restoreLead(');
    // The posts list and its Trash, a post, the pages list at the plan's number of pages and the approval
    // inbox, as a plan that gives neither the news section nor another page shows them: for the owner.
    config(['tenancy.writes_by_plan' => true]);
    app('auth')->forgetGuards();
    $this->flushSession();
    [$newsPost, $newsWaiting] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        SiteFeature::query()->updateOrCreate(['feature_key' => 'sections.news'], ['value' => false]);
        SiteFeature::query()->updateOrCreate(['feature_key' => 'site.pages_max'], ['value' => 1]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $category = ContentSection::query()->where('key', 'posts')->firstOrFail()->taxonomy_id;
        $written = [];
        foreach (['published' => 'Bài đã đăng', 'pending' => 'Bài đang chờ duyệt'] as $status => $title) {
            $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'workflow_state' => $status, 'author_id' => $owner->id, 'meta' => [], 'published_at' => $status === 'published' ? now()->subDay() : null]);
            $post->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'bai-chi-xem-'.$status, 'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);
            $post->assignCategories([(int) $category]);
            $written[] = $post->ulid;
        }

        return $written;
    });
    app(Tenancy::class)->enter(1, fn () => Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], 'deleted_at' => now()->subHour()])
        ->assignCategories([(int) ContentSection::query()->where('key', 'posts')->firstOrFail()->taxonomy_id]));
    foreach ([
        'posts-plan' => '/admin/content?section=posts',
        'posts-trash-plan' => '/admin/content?section=posts&tab=trash',
        'pages-plan-full' => '/admin/content',
        'post-editor-plan' => '/admin/content/'.$newsPost.'/edit',
    ] as $name => $path) {
        app()->forgetScopedInstances();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain('data-read-only-strip');
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
    app()->forgetScopedInstances();
    $reviewPage = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/review?tab=queue')->assertOk()->getContent();
    $inbox = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $newsWaiting)));
    expect($inbox)->toContain('data-inbox-read-only');
    file_put_contents($dir.'/review-inbox-plan.html', $swap($reviewPage, $inbox, 'app\\.modules\\.admin\\.livewire\\.entries\\.review-inbox'));
    config(['tenancy.writes_by_plan' => false]);
};
