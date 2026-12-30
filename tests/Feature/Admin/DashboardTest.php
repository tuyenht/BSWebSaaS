<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Dashboard\StatCards;
use App\Modules\Admin\Support\Entries\ReviewWaiting;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * "Tổng quan" — the website admin's first screen. Each card shows only what the member may act
 * on (the same permissions the screens it links to ask for), reads only the current website
 * (BelongsToSite + RLS), and stays on a flat query budget however much content the site holds.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    // the platform's upgrade switch is a global row no truncate clears: start from its default (off)
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'plans')->delete();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

afterEach(function (): void {
    // the whole platform's switch: the next file starts with it off (no bindings: one test refuses every read of it)
    DB::connection('pgsql_admin')->statement("delete from platform_settings where group_name = 'plans'");
});

/** A member of site 1 holding exactly $permissions. */
function dashMember(array $permissions, string $name = 'Thành viên'): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

/** A post on the current site, written by $author, in the posts section. */
function dashPost(int $categoryId, User $author, string $title, string $slug, string $status = 'draft'): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'author_id' => $author->id, 'published_at' => $status === 'published' ? now() : null]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]);
    $entry->assignCategories([$categoryId]);

    return $entry->fresh() ?? $entry;
}

/** A `posts` section, under the bundled approval flow unless told otherwise; returns its category id. */
function dashCollection(bool $approvalFlow = true): int
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create([
        'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1,
    ]);
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);
    if ($approvalFlow) {
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
    }

    return $category->id;
}

/** A post by $author, sent for review (it sits at `pending`). */
function dashSubmitted(int $categoryId, User $author, string $title, string $slug): Entry
{
    $entry = dashPost($categoryId, $author, $title, $slug);
    app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $author->fresh() ?? $author, 'submit');

    return $entry->fresh() ?? $entry;
}

function dashLead(string $name, string $status = 'new'): FormSubmission
{
    $form = Form::query()->firstOrCreate(['key' => 'contact'], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']);

    return FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => $name, 'status' => $status]);
}

it('shows a reviewer the posts waiting for them — and nothing from another website', function (): void {
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Người duyệt');

    app(Tenancy::class)->enter(2, function (): void {
        $other = User::factory()->create();
        grantRole($other, 'author', ['entries.edit.own', 'entries.submit']);
        dashSubmitted(dashCollection(), $other->fresh(), 'Bài site khác', 'bai-site-khac');
    });

    app(Tenancy::class)->enter(1, function () use ($author): void {
        dashSubmitted(dashCollection(), $author, 'Bài chờ duyệt', 'bai-cho-duyet');
    });

    $this->actingAs($reviewer)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('admin.dashboard'))
        ->assertSee(__('dash.rev_title'))
        ->assertSee('Bài chờ duyệt')
        ->assertSee(__('dash.todo_review', ['n' => 1]))
        ->assertSee(__('dash.todo_review_sub', ['title' => 'Bài chờ duyệt']))
        ->assertDontSee('Bài site khác')
        // a reviewer who does not write gets no "Bài của tôi"
        ->assertDontSee(__('dash.wr_title'));
});

it('hides the review card when no approval flow is switched on', function (): void {
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve']);
    app(Tenancy::class)->enter(1, fn () => dashCollection(approvalFlow: false));

    $this->actingAs($reviewer)->get('http://a.test/admin')
        ->assertOk()
        ->assertDontSee(__('dash.rev_title'))
        // approving is not writing: the member sees what is published
        ->assertSee(__('dash.rec_title_view'));
});

it('gives a writer their own posts by status and the ones sent back, with the reason', function (): void {
    $writer = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Chị Duyệt');
    $someoneElse = dashMember(['entries.view', 'entries.create', 'entries.edit.own'], 'Người khác');

    app(Tenancy::class)->enter(1, function () use ($writer, $reviewer, $someoneElse): void {
        $category = dashCollection();
        dashPost($category, $writer, 'Nháp của tôi', 'nhap-cua-toi');
        dashPost($category, $someoneElse, 'Nháp người khác', 'nhap-nguoi-khac');
        $returned = dashSubmitted($category, $writer, 'Bài bị trả', 'bai-bi-tra');
        app(ApplyEntryWorkflowTransition::class)->handle($returned, 'vi', $reviewer, 'reject', 'Thiếu ảnh minh hoạ');
    });

    $html = $this->actingAs($writer)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.wr_title'))
        ->assertSee(__('dash.wr_returned_title'))
        ->assertSee('Bài bị trả')
        ->assertSee(__('dash.wr_reason', ['reason' => 'Thiếu ảnh minh hoạ']))
        ->assertSee('Chị Duyệt')
        ->assertSee(__('dash.todo_returned', ['n' => 1]))
        ->getContent();

    // one draft of mine that was not sent back (the returned one counts under "Bị trả lại")
    expect($html)->toContain(__('dash.wr_tile_aria', ['label' => __('entries.status_draft'), 'n' => 1]))
        ->and($html)->toContain(__('dash.wr_tile_aria', ['label' => __('dash.wr_returned'), 'n' => 1]))
        // links go by the member's code, never a raw id
        ->and($html)->toContain('author%5B0%5D='.$writer->ulid);
});

it('counts a sub-category\'s drafts on the tiles, a returned one only once, and leaves a nested section out', function (): void {
    $writer = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Chị Duyệt');

    app(Tenancy::class)->enter(1, function () use ($writer, $reviewer): void {
        $root = dashCollection();
        $child = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $root, 'position' => 0]);
        $child->translations()->create(['locale' => 'vi', 'name' => 'Tin ngành', 'slug' => 'tin-nganh']);
        // a sub-category another section is built on: its posts are in that section's list
        $nested = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $root, 'position' => 1]);
        $nested->translations()->create(['locale' => 'vi', 'name' => 'Sự kiện', 'slug' => 'su-kien']);
        ContentSection::query()->create(['key' => 'events', 'label' => 'Sự kiện', 'entry_type' => 'post', 'taxonomy_id' => $nested->id,
            'permission_prefix' => 'entries', 'sort_order' => 2]);

        dashPost($child->id, $writer, 'Nháp mục con', 'nhap-muc-con');
        dashPost($nested->id, $writer, 'Nháp sự kiện', 'nhap-su-kien');
        $returned = dashSubmitted($child->id, $writer, 'Bài mục con bị trả', 'bai-muc-con-bi-tra');
        app(ApplyEntryWorkflowTransition::class)->handle($returned, 'vi', $reviewer, 'reject', 'Thiếu nguồn');
    });

    $html = $this->actingAs($writer)->get('http://a.test/admin')->assertOk()->assertSee('Bài mục con bị trả')->getContent();

    // the sub-category draft counts, the returned one only under "Bị trả lại", the nested section's not at all
    expect($html)->toContain(__('dash.wr_tile_aria', ['label' => __('entries.status_draft'), 'n' => 1]))
        ->and($html)->toContain(__('dash.wr_tile_aria', ['label' => __('dash.wr_returned'), 'n' => 1]));
});

it('shows a new writer the empty state and the way to the list', function (): void {
    $writer = dashMember(['entries.view', 'entries.create', 'entries.edit.own']);
    app(Tenancy::class)->enter(1, fn () => dashCollection(approvalFlow: false));

    $this->actingAs($writer)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.wr_empty'))
        ->assertSee(__('dash.rec_empty_create'));
});

it('shows a read-only member only what is published, with no edit buttons', function (): void {
    $viewer = dashMember(['entries.view'], 'Người xem');
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own']);

    app(Tenancy::class)->enter(1, function () use ($author): void {
        $category = dashCollection(approvalFlow: false);
        dashPost($category, $author, 'Bài đã đăng', 'bai-da-dang', 'published');
        dashPost($category, $author, 'Bài còn nháp', 'bai-con-nhap');
    });

    $this->actingAs($viewer)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.rec_title_view'))
        ->assertSee('Bài đã đăng')
        ->assertDontSee('Bài còn nháp')
        ->assertSee(__('dash.view_aria', ['title' => 'Bài đã đăng']))
        ->assertDontSee(__('dash.edit_aria', ['title' => 'Bài đã đăng']))
        ->assertDontSee(__('dash.quick_title'))
        ->assertDontSee(__('dash.start_title'));
});

it('lists the unread leads for a member who may read them, never another website’s', function (): void {
    $manager = dashMember(['forms.view', 'forms.manage']);
    app(Tenancy::class)->enter(2, fn () => dashLead('Khách site B'));
    app(Tenancy::class)->enter(1, function (): void {
        dashLead('Khách đã đọc', 'read');
        dashLead('Nguyễn Văn An');
    });

    $this->actingAs($manager)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.todo_leads', ['n' => 1]))
        ->assertSee('Nguyễn Văn An')
        ->assertDontSee('Khách site B')
        ->assertDontSee('Khách đã đọc');
});

it('counts no unread lead of a form being deleted', function (): void {
    $manager = dashMember(['forms.view', 'forms.manage']);
    $going = app(Tenancy::class)->enter(1, function (): Form {
        dashLead('Nguyễn Văn An');
        $going = Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        // the newest unread lead, so the card would name it
        FormSubmission::query()->create(['form_id' => $going->id, 'data' => ['message' => 'x'], 'name' => 'Khách sắp xóa', 'status' => 'new', 'created_at' => now()->addMinute()]);

        return $going;
    });
    DB::connection('pgsql_admin')->table('forms')->where('id', $going->id)->update(['status' => Form::DELETING]);

    $this->actingAs($manager)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.todo_leads', ['n' => 1]))
        ->assertSee('Nguyễn Văn An')
        ->assertDontSee('Khách sắp xóa');
});

it('keeps the leads out for a member without forms.view or without the contacts module', function (): void {
    $member = dashMember(['entries.view']);
    $manager = dashMember(['forms.view']);
    app(Tenancy::class)->enter(1, fn () => dashLead('Nguyễn Văn An'));

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()->assertDontSee('Nguyễn Văn An');

    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    app()->forgetInstance(Entitlement::class);
    $this->actingAs($manager)->get('http://a.test/admin')->assertOk()->assertDontSee('Nguyễn Văn An');
});

it('counts a long queue only up to 99, then reads "99+"', function (): void {
    $manager = dashMember(['forms.view']);
    app(Tenancy::class)->enter(1, function (): void {
        $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        $rows = [];
        foreach (range(1, 101) as $i) {
            $rows[] = ['form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => "Khách {$i}", 'status' => 'new'];
        }
        foreach ($rows as $row) {
            FormSubmission::query()->create($row);
        }
    });

    $this->actingAs($manager)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.todo_leads', ['n' => '99+']));
});

it('leads each first step to the place where it is done', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $admin = dashMember(['settings.manage', 'entries.view', 'menus.manage']);

    $this->actingAs($admin)->get('http://a.test/admin')->assertOk()
        ->assertSeeHtml('href="http://a.test/admin/settings/general#phone"')
        ->assertSeeHtml('href="http://a.test/admin/settings/appearance#logo"')
        ->assertSeeHtml('href="http://a.test/admin/menus#menu-areas"');

    $this->actingAs($admin)->get('http://a.test/admin/settings/appearance')->assertOk()->assertSeeHtml('data-jump="logo"');
    $this->actingAs($admin)->get('http://a.test/admin/settings/general')->assertOk()
        ->assertSeeHtml('data-jump="phone"')->assertSeeHtml('data-jump="address"');
});

it('puts the first-steps list away for this member only, and brings it back', function (): void {
    $admin = dashMember(['settings.manage', 'entries.view']);
    $other = dashMember(['settings.manage', 'entries.view']);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(Dashboard::class)
            ->assertSee(__('dash.start_title'))
            ->assertSee(__('dash.step_general'))
            ->call('hideStart')
            ->assertDontSee(__('dash.start_hide'))
            ->assertSee(__('dash.start_hidden_toast'))
            ->assertSee(__('dash.start_show'))
            ->call('showStart')
            ->assertSee(__('dash.start_hide'));

        Livewire::actingAs($admin->fresh())->test(Dashboard::class)
            ->call('hideStart');
    });

    expect(data_get($admin->fresh()->preferences, 'dashboard.start_hidden.SITEA000000000000000000001'))->toBeTrue()
        ->and(data_get($other->fresh()->preferences, 'dashboard.start_hidden'))->toBeNull();

    $this->actingAs($other)->get('http://a.test/admin')->assertOk()->assertSee(__('dash.start_hide'));
});

it('refuses to put the list away for a member who does not run the settings', function (): void {
    $member = dashMember(['entries.view']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(Dashboard::class)
            ->assertDontSee(__('dash.start_title'))
            ->call('hideStart')
            ->assertForbidden();
    });
});

it('retries a known card and refuses an unknown one', function (): void {
    $member = dashMember(['entries.view']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(Dashboard::class)->call('retry', 'recent')->assertOk()
            ->assertSee(__('dash.retry_done', ['card' => __('dash.rec_title_view')]))
            ->assertDispatched('dash-focus', id: 'tq-h-rec');
        Livewire::actingAs($member)->test(Dashboard::class)->call('retry', 'nope')->assertNotFound();
    });
});

it('sends nobody to the help card after a failed retry while no support channel is set', function (): void {
    config(['support.mailbox' => '', 'mail.from.address' => '', 'support.phone' => '', 'support.zalo' => '']);
    $member = dashMember(['entries.view', 'forms.view']);
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'from "form_submissions"')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(Dashboard::class)
            ->call('retry', 'todo')
            ->assertSet('toastMsg', __('dash.card_error'))
            ->assertSet('toastTone', 'error')
            ->assertDontSee(__('dash.retry_failed', ['card' => __('dash.todo_title')]));
    });
});

it('keeps the page up when one card cannot read, and says how its retry went', function (): void {
    $member = dashMember(['entries.view', 'entries.review', 'entries.approve', 'forms.view'], 'Người duyệt');
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    app(Tenancy::class)->enter(1, function () use ($author): void {
        dashSubmitted(dashCollection(), $author, 'Bài chờ duyệt', 'bai-cho-duyet');
        dashLead('Nguyễn Văn An');
    });

    // The leads read fails (as a dropped connection would), inside its card's savepoint.
    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'from "form_submissions"')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.card_error'))
        ->assertDontSee('Nguyễn Văn An')
        // the other cards read on the same request's transaction
        ->assertSee('Bài chờ duyệt')
        ->assertSee(__('dash.rec_title_view'));

    app(Tenancy::class)->enter(1, function () use ($member, &$broken): void {
        $page = Livewire::actingAs($member)->test(Dashboard::class)
            ->assertSee(__('dash.card_error'))
            ->call('retry', 'todo')
            ->assertSee(__('dash.retry_failed', ['card' => __('dash.todo_title')]))
            ->assertSet('toastTone', 'error')
            ->assertNotDispatched('dash-focus');

        $broken = false;
        $page->call('retry', 'todo')
            ->assertDontSee(__('dash.card_error'))
            ->assertSee('Nguyễn Văn An')
            ->assertSee(__('dash.retry_done', ['card' => __('dash.todo_title')]))
            ->assertSet('toastTone', 'success')
            ->assertDispatched('dash-focus', id: 'tq-h-todo');
    });
});

it('fills the "Giao cho tôi" and "Đã hẹn giờ" tabs, and opens a waiting post straight in Hộp duyệt', function (): void {
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Người duyệt');

    $handed = app(Tenancy::class)->enter(1, function () use ($author, $reviewer): Entry {
        $category = dashCollection();
        $handed = dashSubmitted($category, $author, 'Bài giao cho tôi', 'bai-giao-cho-toi');
        Entry::query()->whereKey($handed->id)->update(['assigned_to' => $reviewer->id]);
        dashSubmitted($category, $author, 'Bài chờ chung', 'bai-cho-chung');
        $later = dashPost($category, $author, 'Bài hẹn giờ', 'bai-hen-gio');
        Entry::query()->whereKey($later->id)->update(['status' => 'scheduled', 'published_at' => now()->addDays(3)]);

        return $handed;
    });

    app(Tenancy::class)->enter(1, function () use ($reviewer, $handed): void {
        $review = Livewire::actingAs($reviewer)->test(Dashboard::class)->viewData('review');
        expect($review['ok'])->toBeTrue()
            ->and(array_column($review['data']['queue'], 'title'))->toEqualCanonicalizing(['Bài giao cho tôi', 'Bài chờ chung'])
            ->and($review['data']['queue_n'])->toBe(2)
            ->and(array_column($review['data']['mine'], 'title'))->toBe(['Bài giao cho tôi'])
            ->and($review['data']['mine_n'])->toBe(1)
            ->and(array_column($review['data']['sched'], 'title'))->toBe(['Bài hẹn giờ'])
            ->and($review['data']['sched_n'])->toBe(1);

        Livewire::actingAs($reviewer)->test(Dashboard::class)
            ->assertSeeHtml(e(route('admin.entries.review', ['bai' => $handed->ulid])));
    });
});

it('leaves a reviewer limited to some categories only the posts filed inside them', function (): void {
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Người duyệt');

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer): void {
        $root = Taxonomy::query()->findOrFail(dashCollection());
        $mine = app(CreateTaxonomy::class)->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Tin nội bộ']));
        $theirs = app(CreateTaxonomy::class)->handle('post_cat', $root, new TaxonomyData(names: ['vi' => 'Tin thị trường']));
        dashSubmitted($mine->id, $author, 'Bài trong phạm vi', 'bai-trong-pham-vi');
        dashSubmitted($theirs->id, $author, 'Bài ngoài phạm vi', 'bai-ngoai-pham-vi');
        MemberCategoryScope::query()->create(['user_id' => $reviewer->id, 'taxonomy_id' => $mine->id]);
        app(CategoryScopes::class)->forget();
    });

    app(Tenancy::class)->enter(1, function () use ($reviewer): void {
        $review = Livewire::actingAs($reviewer)->test(Dashboard::class)->viewData('review');
        expect(array_column($review['data']['queue'], 'title'))->toBe(['Bài trong phạm vi'])
            ->and($review['data']['queue_n'])->toBe(1)
            ->and($review['data']['queue'][0]['section'])->toBe(__('section.posts'));
    });
});

it('shows a member of two websites only this website\'s posts in "Bài của tôi" and "Nội dung gần đây"', function (): void {
    $writer = dashMember(['entries.view', 'entries.create', 'entries.edit.own'], 'Người viết');
    app(Tenancy::class)->enter(2, function () use ($writer): void {
        grantRole($writer, 'writer-b', ['entries.view', 'entries.create', 'entries.edit.own']);
        $category = dashCollection(approvalFlow: false);
        dashPost($category, $writer, 'Bài site B', 'bai-site-b');
        dashPost($category, $writer, 'Bài site B đã đăng', 'bai-site-b-da-dang', 'published');
    });
    app(Tenancy::class)->enter(1, function () use ($writer): void {
        dashPost(dashCollection(approvalFlow: false), $writer, 'Bài site A', 'bai-site-a');
    });

    $html = $this->actingAs($writer->fresh())->get('http://a.test/admin')
        ->assertOk()
        ->assertSee('Bài site A')
        ->assertDontSee('Bài site B')
        ->getContent();

    expect($html)->toContain(__('dash.wr_tile_aria', ['label' => __('entries.status_draft'), 'n' => 1]))
        ->and($html)->toContain(__('dash.wr_tile_aria', ['label' => __('entries.status_published'), 'n' => 0]));
});

it('counts in "Bài của tôi" only the posts the linked list shows', function (): void {
    $writer = dashMember(['entries.view', 'entries.create', 'entries.edit.own'], 'Người viết');
    app(Tenancy::class)->enter(1, function () use ($writer): void {
        $listed = dashCollection(approvalFlow: false);
        dashPost($listed, $writer, 'Bài trong danh sách', 'bai-trong-danh-sach');
        // a second post section, after the first: its posts are in another list
        $other = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $other->translations()->create(['locale' => 'vi', 'name' => 'Dự án', 'slug' => 'du-an']);
        ContentSection::query()->create(['key' => 'projects', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $other->id,
            'permission_prefix' => 'entries', 'sort_order' => 2]);
        dashPost($other->id, $writer, 'Bài dự án', 'bai-du-an');
    });

    $html = $this->actingAs($writer)->get('http://a.test/admin')->assertOk()->getContent();

    expect($html)->toContain(__('dash.wr_tile_aria', ['label' => __('entries.status_draft'), 'n' => 1]))
        ->and($html)->toContain(e(route('admin.entries.index', ['section' => 'posts', 'tab' => 'draft', 'author' => [$writer->ulid]])));
});

it('offers only the shortcuts the member can use', function (): void {
    $member = dashMember(['entries.view', 'entries.create']);

    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.quick_page'))
        ->assertDontSee(__('dash.quick_invite'))
        ->assertDontSee(__('dash.quick_menus'))
        ->assertDontSee(__('dash.quick_product'));
});

it('still says "more" when a row of another section is dropped after the SQL read', function (): void {
    $author = dashMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'], 'Người viết');
    $reviewer = dashMember(['entries.view', 'entries.review', 'entries.approve'], 'Người duyệt');

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer): void {
        $root = Taxonomy::query()->findOrFail(dashCollection());
        foreach (range(1, 3) as $i) {
            dashSubmitted($root->id, $author, "Bài {$i}", "bai-{$i}");
        }
        // a newer row on a stage key of the reviewer, filed under another section by its parent chain
        // while its stored path is stale: the SQL keeps it, the per-row check drops it
        $other = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        ContentSection::query()->create(['key' => 'projects', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $other->id,
            'permission_prefix' => 'entries', 'sort_order' => 2]);
        $sub = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $other->id]);
        DB::table('taxonomies')->where('id', $sub->id)->update(['path' => '999']);
        $stale = dashPost($sub->id, $author, 'Bài dự án', 'bai-du-an');
        DB::table('entries')->where('id', $stale->id)->update(['workflow_state' => 'pending', 'updated_at' => now()->addDay()]);

        $read = app(ReviewWaiting::class)->read($reviewer, 2);

        expect($read['entries'])->toHaveCount(2)
            ->and($read['entries']->pluck('id')->all())->not->toContain($stale->id)
            ->and($read['full'])->toBeTrue();
    });
});

/** The media library switched on for site 1, $usedMb stored against a plan of $limitMb. */
function dashStorage(float $usedMb, int $limitMb = 2000): void
{
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'media', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetInstance(Entitlement::class);
    app(Tenancy::class)->enter(1, function () use ($usedMb, $limitMb): void {
        SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => $limitMb]);
        app(SiteCounters::class)->add(MediaStorage::BYTES, (int) round($usedMb * 1048576));
    });
}

it('shows «Dung lượng đã dùng» to whoever runs the settings, with the share of the plan the library uses', function (): void {
    $admin = dashMember(['settings.manage', 'entries.view', 'media.view']);
    $writer = dashMember(['entries.view', 'entries.create', 'media.view', 'media.upload']);
    dashStorage(1240);

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_label'))
        ->assertSee('62%')
        ->assertSee('1,24 GB / 2 GB của gói')
        ->assertSee('aria-label="Dung lượng đã dùng 62 phần trăm: 1,24 GB trên 2 GB. Mở Thư viện ảnh và tệp"', false)
        ->assertSee('href="'.route('admin.media.index').'"', false)
        ->assertDontSee(__('dash.st_warn'));

    $this->actingAs($writer)->get('http://a.test/admin')
        ->assertOk()
        ->assertDontSee(__('dash.st_label'))
        ->assertDontSee('62%');
});

it('warns «Sắp đầy» from 80% of the plan', function (): void {
    $admin = dashMember(['settings.manage', 'media.view']);
    dashStorage(1720);

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee('86%')
        ->assertSee('1,72 GB / 2 GB của gói')
        ->assertSee(__('dash.st_warn'))
        ->assertSee('Dung lượng đã dùng 86 phần trăm: 1,72 GB trên 2 GB, dung lượng của website sắp đầy. Mở Thư viện ảnh và tệp');
});

it('puts the room of a plan in words that keep the plan’s own number, megabytes below a gigabyte', function (float $usedMb, int $limitMb, string $locale, array $want): void {
    expect(MediaStorage::figures((int) round($usedMb * 1048576), $limitMb * 1048576, $locale))->toMatchArray($want);
})->with([
    'a fresh website' => [20, 2000, 'vi', ['pct' => 1, 'warn' => false, 'used' => '20 MB', 'limit' => '2 GB', 'left' => '1,98 GB']],
    'just under 80%' => [1599.9, 2000, 'vi', ['pct' => 79, 'warn' => false, 'used' => '1,6 GB', 'limit' => '2 GB']],
    'exactly 80%' => [1600, 2000, 'vi', ['pct' => 80, 'warn' => true, 'used' => '1,6 GB', 'limit' => '2 GB']],
    'a small plan' => [312.4, 500, 'vi', ['pct' => 62, 'warn' => false, 'used' => '312,4 MB', 'limit' => '500 MB', 'left' => '187,6 MB']],
    'above the plan (not refused): 100% as on the library meter' => [2240, 2000, 'vi', ['pct' => 100, 'warn' => true, 'used' => '2,24 GB', 'limit' => '2 GB', 'left' => '0 MB']],
    'a plan with no room' => [0, 0, 'vi', ['pct' => 100, 'warn' => true, 'used' => '0 MB', 'limit' => '0 MB', 'left' => '0 MB']],
    'in English' => [1240, 2000, 'en', ['pct' => 62, 'warn' => false, 'used' => '1.24 GB', 'limit' => '2 GB']],
    'a plan written by 1.024' => [35.1, 20480, 'vi', ['pct' => 0, 'warn' => false, 'used' => '35,1 MB', 'limit' => '20 GB', 'left' => '19,97 GB']],
    'a plan written by 1.000' => [2500, 5000, 'vi', ['pct' => 50, 'warn' => false, 'used' => '2,5 GB', 'limit' => '5 GB', 'left' => '2,5 GB']],
    'the same size sold as 5.120' => [2560, 5120, 'vi', ['pct' => 50, 'warn' => false, 'used' => '2,5 GB', 'limit' => '5 GB', 'left' => '2,5 GB']],
]);

it('locks «Dung lượng đã dùng» while the website has no media library, offering the plans only when the platform invites upgrades', function (): void {
    $admin = dashMember(['settings.manage']);

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_label'))
        ->assertSee(__('dash.st_lock_off'))
        ->assertDontSee(__('dash.st_upgrade'))
        ->assertDontSee('id="tq-m-storage"', false);

    app(UpgradeInvitation::class)->set(true);
    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_lock_up'))
        ->assertSee(__('admin.plan_lock.ask')) // running the settings is not paying for a plan
        ->assertDontSee(__('dash.st_upgrade'))
        ->assertDontSee(__('dash.st_lock_off'));
    $this->actingAs(dashMember(['settings.manage', 'billing.manage']))->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_lock_up'))
        ->assertSee(__('dash.st_upgrade'))
        ->assertSeeHtml('href="http://a.test/admin/settings/plan-usage#pu-plans"')
        ->assertDontSee(__('admin.plan_lock.ask'));
});

it('reads the library figures in one statement, and none while the card is locked', function (): void {
    // no list permission: the figure cards (one more read of site_counters) stay out of the count
    $admin = dashMember(['settings.manage']);
    $this->actingAs($admin)->get('http://a.test/admin')->assertOk(); // the permission and settings caches fill

    $reads = function () use ($admin): int {
        $n = 0;
        DB::listen(function ($query) use (&$n): void {
            $n += str_contains($query->sql, 'site_counters') ? 1 : 0;
        });
        $this->actingAs($admin)->get('http://a.test/admin')->assertOk();

        return $n; // each call counts into its own $n (an earlier call's listener keeps its own)
    };

    expect($reads())->toBe(0);
    dashStorage(1240);
    expect($reads())->toBe(1);
});

it('keeps the page up when the library figures cannot read, and reads them again on «Thử lại»', function (): void {
    $admin = dashMember(['settings.manage', 'entries.view']);
    dashStorage(1240);

    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'site_counters')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_error'))
        ->assertDontSee('62%')
        ->assertSee(__('dash.start_title'));

    app(Tenancy::class)->enter(1, function () use ($admin, &$broken): void {
        $page = Livewire::actingAs($admin)->test(Dashboard::class)
            ->assertSee(__('dash.st_error'))
            ->call('retry', 'storage')
            ->assertSee(__('dash.retry_failed', ['card' => __('dash.st_label')]))
            ->assertNotDispatched('dash-focus');

        $broken = false;
        $page->call('retry', 'storage')
            ->assertDontSee(__('dash.st_error'))
            ->assertSee('62%')
            ->assertSee(__('dash.retry_done', ['card' => __('dash.st_label')]))
            ->assertDispatched('dash-focus', id: 'tq-m-storage');
    });
});

it('reads the same percent, warning and sizes as the library meter, whatever the figures', function (int $usedBytes, int $limitBytes): void {
    app()->setLocale('vi');   // the library writes its sizes in the language of the page
    $card = MediaStorage::figures($usedBytes, $limitBytes, 'vi');
    $usage = ['used' => $usedBytes, 'trash' => 0, 'limit' => $limitBytes];

    foreach ([false, true] as $enforcing) {
        $meter = Library::storageMeter($usage, $enforcing);
        expect([$card['pct'], $card['warn'], $card['used'], $card['limit']])
            ->toBe([$meter['pct'], $meter['level'] !== 'ok', $meter['used'], $meter['limit']]);
    }
})->with([
    'empty' => [0, 2000 * 1048576],
    'one byte' => [1, 2000 * 1048576],
    '79,99 % in tenths' => [(int) (1599.94 * 1048576), 2000 * 1048576],
    'shows as 80 %' => [(int) (1599.96 * 1048576), 2000 * 1048576],
    '80 % exactly' => [1600 * 1048576, 2000 * 1048576],
    'one tenth short of the plan' => [(int) (1999.9 * 1048576), 2000 * 1048576],
    'shows as the plan' => [(int) (1999.96 * 1048576), 2000 * 1048576],
    'the plan exactly' => [2000 * 1048576, 2000 * 1048576],
    'above the plan' => [2240 * 1048576, 2000 * 1048576],
    'far above the plan' => [9000 * 1048576, 500 * 1048576],
    'a plan with no room' => [0, 0],
    'files and no room' => [5 * 1048576, 0],
    'a tiny plan' => [52429, 104858],
    'negative totals read as none' => [-5, 2000 * 1048576],
]);

it('shows the figures as a plain block, not a link, to whoever runs the settings but cannot open the library', function (): void {
    $admin = dashMember(['settings.manage', 'entries.view']);
    dashStorage(1240);

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee('<div id="tq-m-storage" tabindex="-1"', false)
        ->assertSee('Dung lượng đã dùng 62 phần trăm: 1,24 GB trên 2 GB', false)
        ->assertSee('aria-hidden="true">Dung lượng đã dùng</span>', false)
        ->assertSee('62%')
        ->assertDontSee('<a id="tq-m-storage"', false)
        ->assertDontSee('href="'.route('admin.media.index').'"', false)
        ->assertDontSee('Mở Thư viện ảnh và tệp');
});

it('keeps the page up and the lock plain when the upgrade switch cannot be read', function (): void {
    $admin = dashMember(['settings.manage', 'entries.view']);
    app(UpgradeInvitation::class)->set(true);

    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'platform_settings') && in_array('plans', $query->bindings, true)) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    $this->actingAs($admin)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.st_label'))
        ->assertSee(__('dash.st_lock_off'))
        ->assertDontSee(__('dash.st_upgrade'))
        ->assertSee(__('dash.start_title'));
});

/** The figure cards' totals of site 1, as the write paths would have left them; leads by days ago. */
function dashFigures(array $totals, array $leadsByDaysAgo = []): void
{
    app(Tenancy::class)->enter(1, function () use ($totals, $leadsByDaysAgo): void {
        app(SiteCounters::class)->addMany($totals);
        $today = app(LeadCounts::class)->today();
        foreach ($leadsByDaysAgo as $ago => $n) {
            app(SiteCounters::class)->add(LeadCounts::DAY, $n, $today - $ago);
        }
    });
}

const DASH_BIG = [
    EntryCounts::PAGES => 1284, EntryCounts::PAGES_PUBLIC => 1206, EntryCounts::POSTS => 12480, EntryCounts::POSTS_PUBLIC => 11902,
    ProductCounts::TOTAL => 3450, ProductCounts::PUBLIC => 3311,
];

it('shows the board\'s four figure cards with their numbers, short on the card and in full for a screen reader', function (): void {
    enableCatalog(1);
    app(Tenancy::class)->enter(1, fn () => dashCollection(false));
    $member = dashMember(['entries.view', 'catalog.view', 'forms.view']);
    dashFigures(DASH_BIG, [0 => 1000, 6 => 1315, 7 => 2000, 13 => 140, 14 => 999]);

    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSeeInOrder([__('dash.m_pages'), __('dash.m_posts'), __('dash.m_prod'), __('dash.m_ct')])
        ->assertSee('data-n="4"', false)
        ->assertSee('aria-label="Trang: 1.284, 1.206 đang hiện trên website. Mở danh sách Trang"', false)
        ->assertSee('1,3K')
        ->assertSee('1,2K đang hiện trên website')
        ->assertSee('aria-label="Bài viết: 12.480, 11.902 đã đăng. Mở danh sách Tin tức"', false)
        ->assertSee('12,5K')
        ->assertSee('11,9K đã đăng · Tin tức')
        ->assertSee('aria-label="Sản phẩm: 3.450, 3.311 đang bán. Mở danh sách Sản phẩm"', false)
        ->assertSee('3,3K đang bán trên website')
        ->assertSee('aria-label="Khách liên hệ 7 ngày qua: 2.315, tăng 175 so với 7 ngày trước. Mở Khách liên hệ"', false)
        ->assertSee('2,3K')
        ->assertSee('Tăng 175 so với 7 ngày trước')
        ->assertSee('href="'.route('admin.entries.index', ['section' => 'pages']).'"', false)
        ->assertSee('href="'.route('admin.catalog.index').'"', false)
        ->assertSee('id="tq-m-contacts"', false);
});

it('says a fall in leads, and «Chưa có khách nào gửi» when no one wrote in either week', function (): void {
    $member = dashMember(['forms.view']);
    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_ct_none'))
        ->assertSee('aria-label="Khách liên hệ 7 ngày qua: 0. Mở Khách liên hệ"', false);

    dashFigures([], [1 => 3, 8 => 5]);
    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee('Giảm 2 so với 7 ngày trước')
        ->assertDontSee(__('dash.m_ct_none'));
});

it('keeps each figure card to the members who may open its list, and the totals to this website', function (): void {
    enableCatalog(1);
    dashFigures(DASH_BIG);
    app(Tenancy::class)->enter(2, fn () => app(SiteCounters::class)->add(EntryCounts::PAGES, 777));

    $this->actingAs(dashMember(['entries.view']))->get('http://a.test/admin')
        ->assertOk()
        ->assertSee('aria-label="Trang: 1.284,', false)
        ->assertDontSee('Trang: 777')
        ->assertDontSee(__('dash.m_prod'))
        ->assertDontSee(__('dash.m_ct'));

    $this->actingAs(dashMember(['catalog.view']))->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_prod'))
        ->assertDontSee('id="tq-m-pages"', false);
});

it('locks «Sản phẩm» and «Khách liên hệ · 7 ngày» while the website lacks the module, offering the plans only when the platform invites upgrades', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'contacts')->delete();
    app()->forgetInstance(Entitlement::class);
    $member = dashMember(['catalog.view', 'forms.view']);

    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'site_counters') ? 1 : 0;
    });
    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_prod'))
        ->assertSee(__('dash.m_ct'))
        ->assertSee(__('dash.st_lock_off'))
        ->assertDontSee(__('dash.st_upgrade'))
        ->assertDontSee('id="tq-m-catalog"', false)
        ->assertDontSee('id="tq-m-contacts"', false);
    expect($reads)->toBe(0); // every card locked: no total is read

    app(UpgradeInvitation::class)->set(true);
    $this->actingAs($member)->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_prod_lock_up'))
        ->assertSee(__('dash.m_ct_lock_up'))
        ->assertSee(__('admin.plan_lock.ask'))
        ->assertDontSee(__('dash.st_upgrade'));
    // who may take a plan: to the plans, or to the support desk when that screen is closed to them
    $this->actingAs(dashMember(['catalog.view', 'forms.view', 'billing.manage', 'settings.manage']))->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_prod_lock_up'))
        ->assertSee(__('dash.st_upgrade'))
        ->assertSeeHtml('href="http://a.test/admin/settings/plan-usage#pu-plans"')
        ->assertDontSee(__('admin.plan_lock.ask'));
    $this->actingAs(dashMember(['catalog.view', 'forms.view', 'billing.manage']))->get('http://a.test/admin')
        ->assertOk()
        ->assertSee(__('dash.m_prod_lock_up'))
        ->assertSeeHtml('data-plan-lock-cta')
        ->assertSee(__('admin.pu.contact'))
        ->assertDontSee(__('dash.st_upgrade'))
        ->assertDontSeeHtml('#pu-plans')
        ->assertDontSee(__('admin.plan_lock.ask'));
});

it('reads all four figure cards in one statement', function (): void {
    enableCatalog(1);
    $member = dashMember(['entries.view', 'catalog.view', 'forms.view']);
    dashFigures(DASH_BIG, [0 => 2]);
    $this->actingAs($member)->get('http://a.test/admin')->assertOk(); // the permission and settings caches fill

    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'site_counters') ? 1 : 0;
    });
    $this->actingAs($member)->get('http://a.test/admin')->assertOk()->assertSee('12,5K');

    expect($reads)->toBe(1);
});

it('keeps the page up when the figures cannot read, shows the card skeleton while «Thử lại» runs, and reads them again', function (): void {
    $member = dashMember(['entries.view']);
    dashFigures(DASH_BIG);

    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'site_counters')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    app(Tenancy::class)->enter(1, function () use ($member, &$broken): void {
        $page = Livewire::actingAs($member)->test(Dashboard::class)
            ->assertSee(__('dash.st_error'))
            ->assertSee('wire:target="retry(\'pages\')"', false)
            ->assertSee(__('dash.m_loading', ['label' => __('dash.m_pages')]))
            ->assertDontSee(StatCards::compact(1284, app()->getLocale()));

        $broken = false;
        $page->call('retry', 'pages')
            ->assertDontSee(__('dash.st_error'))
            ->assertSee(StatCards::compact(1284, app()->getLocale()))
            ->assertSee(__('dash.retry_done', ['card' => __('dash.m_pages')]))
            ->assertDispatched('dash-focus', id: 'tq-m-pages');
    });
});

it('writes a number short as the board does, in every language', function (int $n, string $locale, string $want): void {
    expect(StatCards::compact($n, $locale))->toBe($want);
})->with([
    [999, 'vi', '999'],
    [1284, 'vi', '1,3K'],
    [12480, 'vi', '12,5K'],
    [2_000_000, 'vi', '2Tr'],
    [3_400_000_000, 'vi', '3,4Tỷ'],
    [1284, 'en', '1.3K'],
    [1284, 'ja', '1,284'],
    [12480, 'ja', '1.2万'],
    [12480, 'zh', '1.2万'],
    // rounded up into the next unit: said in that unit
    [999_950, 'vi', '1Tr'],
    [999_949, 'vi', '999,9K'],
    [999_950, 'en', '1M'],
    [99_999_500, 'ja', '1億'],
]);

it('says which versions of a live post visitors can open when the default one is not published', function (): void {
    $member = dashMember(['entries.view', 'entries.edit.any']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        $post = dashPost(dashCollection(false), $member, 'Bài tiếng Anh', 'bai', 'published');
        $post->translations()->where('locale', 'vi')->update(['status' => 'draft']);
        $post->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news', 'status' => 'published', 'body' => ['blocks' => []]]);

        Livewire::actingAs($member)->test(Dashboard::class)
            ->assertSee(__('entries.status_published_langs', ['names' => __('entries.lang_short_en')]));

        SiteLocale::query()->where('locale', 'en')->update(['is_public' => false]);
        app(SiteLocaleContext::class)->forget();
        Livewire::actingAs($member)->test(Dashboard::class)
            ->assertSee(__('entries.status_not_public'))
            ->assertDontSee(__('entries.status_published_langs', ['names' => __('entries.lang_short_en')]));
    });
});
