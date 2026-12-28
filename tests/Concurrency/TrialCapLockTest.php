<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\EntryDraftFolder;
use App\Modules\Cms\Support\PageCap;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The free trial caps the pages and posts, and the products, a website holds, and the leads a month that
 * email its owner (TrialRules::hasRoom()): a new row decides "is there room?" under one per-site, per-cap
 * advisory lock taken inside the write's transaction, before it counts (a lead's after its own insert).
 * Two writes racing for the last place therefore run one after the other: the second waits for the
 * first to finish, then counts the cap and is refused.
 *
 * PHP runs one statement at a time, so the race is staged on two real connections (as in
 * ContentBlockCapLockTest): the first write runs on pgsql_admin and stays uncommitted while the
 * second runs on the app connection with a short lock_timeout. Without the lock the second would
 * count one below the cap (it cannot see the first's row) and get in, leaving one past it; with the
 * lock it waits and times out, and once the first commits it is refused with the cap's sentence.
 */

const TCL_CAP = 3;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();

    // website 1 on a small trial: room for TCL_CAP pages and posts, TCL_CAP products and TCL_CAP lead emails a month
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'tcl-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (['trial.entries_max' => TCL_CAP, 'trial.products_max' => TCL_CAP, 'trial.form_submissions_monthly' => TCL_CAP] as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);

    $writer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'tcl-writer', ['entries.view', 'entries.create', 'catalog.view', 'catalog.manage', 'media.view']));
    $this->writerId = $writer->id;
});

afterEach(function (): void {
    deleteAllPlans();
});

/**
 * Run $write on the app connection, in website 1, giving up on a lock after a short wait. Returns what
 * $write returns (null when it went through, else the refusal), or the SQLSTATE of a database error
 * (55P03 = gave up waiting for a lock).
 *
 * @param  Closure(): ?string  $write
 */
function tclOnApp(Closure $write): ?string
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql');

    try {
        return app(Tenancy::class)->enter(1, function () use ($write): ?string {
            DB::statement("set local lock_timeout = '300ms'");

            return $write();
        });
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::setDefaultConnection($previous);
    }
}

/**
 * Run $first on pgsql_admin in website 1 and keep it uncommitted while $second runs on the app
 * connection, then commit the first. Returns what each got.
 *
 * @param  Closure(): ?string  $first
 * @param  Closure(): ?string  $second
 * @return array{0: ?string, 1: ?string}
 */
function tclWhileFirstOpen(Closure $first, Closure $second): array
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        return app(Tenancy::class)->enter(1, function () use ($first, $second): array {
            $got = $first();

            return [$got, tclOnApp($second)];
        });
    } finally {
        DB::setDefaultConnection($previous);
    }
}

/** How many rows of $table website 1 holds, committed, its Trash included (read past RLS). */
function tclHeld(string $table): int
{
    return DB::connection('pgsql_admin')->table($table)->where('site_id', 1)->count();
}

it('lets exactly one of two racing copies take the last page or post under the cap', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        for ($i = 1; $i < TCL_CAP; $i++) {
            Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        }
    });
    $source = app(Tenancy::class)->enter(1, fn (): string => Entry::query()->orderBy('id')->value('ulid'));
    $writerId = $this->writerId;

    // a copy as the list's «Nhân bản» makes it, read on whichever connection runs it
    $copy = function () use ($source, $writerId): ?string {
        try {
            app(DuplicateEntry::class)->handle(Entry::query()->where('ulid', $source)->firstOrFail(), User::query()->findOrFail($writerId));
        } catch (AuthorizationException $e) {
            return $e->getMessage();
        }

        return null;
    };

    // the second copy waits for the first one's lock: it neither counts one below the cap nor gets in
    [$first, $whileOpen] = tclWhileFirstOpen($copy, $copy);
    expect($first)->toBeNull()
        ->and($whileOpen)->toBe('55P03')
        ->and(tclHeld('entries'))->toBe(TCL_CAP);

    // run again once the first has committed: it now counts the cap and is refused in plain words
    expect(tclOnApp($copy))->toBe(__('entries.err_cap_full', ['max' => TCL_CAP]))
        ->and(tclHeld('entries'))->toBe(TCL_CAP);
});

it('lets exactly one of two racing first saves take the last product under the cap', function (): void {
    enableCatalog(1);
    $categories = app(Tenancy::class)->enter(1, function (): array {
        for ($i = 1; $i < TCL_CAP; $i++) {
            Product::query()->create(['status' => 'draft']);
        }
        $ids = [];
        foreach (['nhom-mot', 'nhom-hai'] as $slug) {
            $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => 'Nhóm '.$slug, 'slug' => $slug]);
            $ids[] = $category->id;
        }

        return $ids;
    });
    $writerId = $this->writerId;

    // a new product saved from the editor, each in its own category and with its own address (so
    // the two share no lock but the cap's); the error it is refused with, or null
    $save = fn (int $category, string $name): Closure => function () use ($category, $name, $writerId): ?string {
        $errors = Livewire::actingAs(User::query()->findOrFail($writerId))->test(ProductEditor::class)
            ->set('name', $name)
            ->set('categoryId', $category)
            ->call('save')
            ->errors();

        return $errors->first('name') ?: null;
    };

    [$first, $whileOpen] = tclWhileFirstOpen($save($categories[0], 'Đồ gá thứ nhất'), $save($categories[1], 'Đồ gá thứ hai'));
    expect($first)->toBeNull()
        ->and($whileOpen)->toBe('55P03')
        ->and(tclHeld('products'))->toBe(TCL_CAP);

    expect(tclOnApp($save($categories[1], 'Đồ gá thứ hai')))->toBe(__('catalog.err_cap_full', ['max' => TCL_CAP]))
        ->and(tclHeld('products'))->toBe(TCL_CAP);
});

it('gives the month\'s last lead email to exactly one of two racing leads, keeping both leads', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => ['sales@anvinh.test'], 'status' => 'active']);
        for ($i = 1; $i < TCL_CAP; $i++) {
            FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => "Khách {$i}", 'status' => 'new']);
        }
    });

    // a lead stored as the contact form stores it, then asked whether it may still email the owner
    // (SubmitForm::notify()), on whichever connection runs it; null when it is emailed
    $lead = function (): ?string {
        $kept = FormSubmission::query()->create([
            'form_id' => Form::query()->value('id'), 'data' => ['message' => 'Cần báo giá'], 'name' => 'Khách mới', 'status' => 'new',
        ]);

        return app(TrialLeadMails::class)->allows($kept) ? null : 'kept without its email';
    };

    // the second lead waits for the first one's lock: it neither counts one below the cap nor takes the email
    [$first, $whileOpen] = tclWhileFirstOpen($lead, $lead);
    expect($first)->toBeNull()
        ->and($whileOpen)->toBe('55P03')
        ->and(tclHeld('form_submissions'))->toBe(TCL_CAP);

    // run again once the first has committed: it counts the month's emails used up, and is kept without one
    expect(tclOnApp($lead))->toBe('kept without its email')
        ->and(tclHeld('form_submissions'))->toBe(TCL_CAP + 1);
});

it('lets exactly one of two racing copies take the last page the plan holds, and never makes a save under a held row wait', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->where('feature_key', 'trial.entries_max')->delete();
    $admin->table('plan_features')->insert(['plan_id' => (int) $admin->table('sites')->where('id', 1)->value('plan_id'), 'feature_key' => 'site.pages_max', 'value' => json_encode(TCL_CAP)]);
    app()->forgetScopedInstances();
    [$source, $legal] = app(Tenancy::class)->enter(1, function (): array {
        for ($i = 1; $i < TCL_CAP; $i++) {
            Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        }
        $source = Entry::query()->orderBy('id')->value('ulid');

        return [$source, Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'page_kind' => PageKind::Legal])->ulid];
    });
    $writerId = $this->writerId;
    $copy = function () use ($source, $writerId): ?string {
        try {
            app(DuplicateEntry::class)->handle(Entry::query()->where('ulid', $source)->firstOrFail(), User::query()->findOrFail($writerId));
        } catch (AuthorizationException $e) {
            return $e->getMessage();
        }

        return null;
    };
    $convert = fn (): ?string => app(PageCap::class)->refusalOfKind(Entry::query()->where('ulid', $legal)->lockForUpdate()->firstOrFail(), null);

    // the second copy waits for the first one's lock; a legal text being made an ordinary page is told to try again
    $tried = null;
    [$first, $whileOpen] = tclWhileFirstOpen($copy, function () use ($convert, $copy, &$tried): ?string {
        $tried = $convert();

        return $copy();
    });
    expect($first)->toBeNull()
        ->and($tried)->toBe(__('entries.err_pages_busy'))
        ->and($whileOpen)->toBe('55P03')
        ->and(tclHeld('entries'))->toBe(TCL_CAP + 1);

    // once the first has committed both count the plan's number and are refused in plain words
    $full = __('entries.err_pages_full', ['max' => TCL_CAP, 'legal' => PageCap::LEGAL_FREE]);
    expect(tclOnApp($copy))->toBe($full)
        ->and(tclOnApp($convert))->toBe($full)
        ->and(tclHeld('entries'))->toBe(TCL_CAP + 1);
});

it('keeps the kind a held change picked when the page leaves the website while another page is being made', function (): void {
    config(['tenancy.writes_by_plan' => true]);
    $admin = DB::connection('pgsql_admin');
    $admin->table('plan_features')->where('feature_key', 'trial.entries_max')->delete();
    $admin->table('plan_features')->insert(['plan_id' => (int) $admin->table('sites')->where('id', 1)->value('plan_id'), 'feature_key' => 'site.pages_max', 'value' => json_encode(TCL_CAP + 10)]);
    app()->forgetScopedInstances();
    [$source, $legal] = app(Tenancy::class)->enter(1, function (): array {
        $legal = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'page_kind' => PageKind::Legal, 'template_override' => PageKind::templateOf(PageKind::Legal)]);
        $legal->translations()->create(['locale' => 'vi', 'title' => 'Điều khoản', 'slug' => 'dieu-khoan', 'status' => 'draft', 'body' => ['blocks' => []]]);
        EntryDraft::query()->create(['entry_id' => $legal->id, 'content' => [
            'v' => 1,
            'shared' => ['page_kind' => PageKind::About->value],
            'locales' => ['vi' => ['title' => 'Giới thiệu', 'slug' => 'dieu-khoan', 'body' => ['blocks' => []]]],
        ]]);

        return [Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []])->ulid, $legal->ulid];
    });
    $writerId = $this->writerId;
    $copy = function () use ($source, $writerId): ?string {
        app(DuplicateEntry::class)->handle(Entry::query()->where('ulid', $source)->firstOrFail(), User::query()->findOrFail($writerId));

        return null;
    };
    // the page is taken off the website, its held change with it (55P03 would mean it waited for the copy)
    $fold = function () use ($legal): ?string {
        app(EntryDraftFolder::class)->fold(Entry::query()->where('ulid', $legal)->firstOrFail(), null);

        return null;
    };

    expect(tclWhileFirstOpen($copy, $fold))->toBe([null, null]);

    app(Tenancy::class)->enter(1, function () use ($legal): void {
        $page = Entry::query()->where('ulid', $legal)->firstOrFail();
        expect($page->page_kind)->toBe(PageKind::About)
            ->and($page->translationFor('vi')?->title)->toBe('Giới thiệu')
            ->and(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse()
            ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->sole()->meta)->not->toHaveKey('skipped_page_kind');
    });
});
