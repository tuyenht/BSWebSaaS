<?php

use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\LeadSpamSeen;
use App\Modules\Forms\Support\LeadSpamReview;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * «Thư rác chưa xem lại» on «Khách liên hệ» (board 16): the website keeps a running number of the
 * leads the filter filed in «Thư rác»; each member keeps the number they last saw. While some wait,
 * «Thư rác» moves up after «Mới» with that count in amber and «Tất cả» / «Mới» carry a band; opening
 * the tab clears both for that member only, and the rows filed since their previous look read
 * «Mới vào» for that view. The marks are the website's own rows (RLS).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    Mail::fake();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function srForm(int $site = 1): Form
{
    return app(Tenancy::class)->enter($site, fn () => Form::query()->firstOrCreate(['key' => 'lien-he'], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']));
}

/** A lead in «Thư rác» as the filter left it, stored at $at, that raised no number (it came before the counter). */
function srFiled(string $name, DateTimeInterface $at, int $site = 1): FormSubmission
{
    $form = srForm($site);

    return app(Tenancy::class)->enter($site, fn () => $form->submissions()->create([
        'name' => $name, 'data' => ['name' => $name], 'status' => 'spam', 'is_spam' => true, 'created_at' => $at, 'updated_at' => $at,
    ]));
}

/** A lead sent through the form: the honeypot filled makes the filter file it as spam. */
function srSubmit(string $name, bool $spam, int $site = 1): FormSubmission
{
    $form = srForm($site);

    return app(Tenancy::class)->enter($site, fn () => app(SubmitForm::class)->handle($form, ['name' => $name, 'message' => 'Báo giá'], honeypot: $spam ? 'bot' : null));
}

function srArrived(int $site = 1): int
{
    return app(Tenancy::class)->enter($site, fn (): int => app(SiteCounters::class)->read([LeadSpamReview::ARRIVED])['values'][LeadSpamReview::ARRIVED]);
}

function srMember(string $permission = 'forms.manage', int $site = 1): User
{
    $user = User::factory()->create();
    // one role per set of permissions: a role's permissions are the last ones granted with it
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $permission === 'forms.manage' ? 'admin' : 'editor', array_values(array_unique(['forms.view', $permission]))));

    return $user->fresh() ?? $user;
}

/** @return list<string> the keys of the status-group row, in order */
function srRowOrder(string $html): array
{
    preg_match_all('/data-g="([a-z]+)"/', $html, $m);

    return $m[1];
}

/** An amber count in the HTML (on the group, or with $onMore on «Khác»), with the words a screen reader hears after it. */
function srAmber(int $n, bool $onMore = false): string
{
    $marks = '(?:<!--.*?-->)*'; // the block marks Livewire puts around each @if

    return '/<span '.($onMore ? 'hidden data-review data-review-for="spam"' : '[^>]*?data-review (?!data-review-for)').'[^>]*>'.$n.$marks
        .'<span class="sr-only"> '.preg_quote(e(__('leads.spam_unread_sr')), '/').'<\/span>'.$marks.'<\/span>/';
}

/** Whether any amber count is drawn (the group row's script names the attribute too, so only a tag counts). */
const SR_ANY_AMBER = '/<span[^>]*\sdata-review[\s>]/';

/** The HTML of one lead's row in the list. */
function srRow(string $html, string $ulid): string
{
    $start = strpos($html, 'data-lead="'.$ulid.'"');
    expect($start)->not->toBeFalse();
    $next = strpos($html, 'data-lead="', $start + 10);

    return substr($html, $start, $next === false ? null : $next - $start);
}

it('raises the website number for a lead the filter files as spam, never for a real one or a member\'s move', function (): void {
    srSubmit('Khách thật', spam: false);
    expect(srArrived())->toBe(0);

    srSubmit('SEO VIP 2026', spam: true);
    srSubmit('Nhận vay nhanh', spam: true);
    expect(srArrived())->toBe(2)->and(srArrived(2))->toBe(0);

    // a member moving a lead into spam and out again changes nothing: the filter did not file it
    $manager = srMember();
    $real = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('name', 'Khách thật')->firstOrFail());
    $spam = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('name', 'SEO VIP 2026')->firstOrFail());
    app(Tenancy::class)->enter(1, function () use ($manager, $real, $spam): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->call('setStatus', $real->ulid, 'spam')->assertSet('toastMsg', __('leads.toast_spam'))
            ->call('setStatus', $spam->ulid, 'read')->assertSet('toastMsg', __('leads.toast_not_spam'));
    });
    expect(srArrived())->toBe(2);
});

it('shows nothing extra while no spam waits: no band, no amber count, «Thư rác» in its usual place', function (): void {
    $manager = srMember();
    srSubmit('Khách thật', spam: false);

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $html = Livewire::actingAs($manager)->test(Inbox::class)->html();
        expect($html)->not->toContain('data-state="spam-unread"')->not->toMatch(SR_ANY_AMBER)
            ->and(srRowOrder($html))->toBe(['all', 'new', 'read', 'archived', 'spam', 'trash']);
    });
});

it('counts the spam waiting per member: one opening «Thư rác» clears it for them, not for a colleague', function (): void {
    $a = srMember();
    $b = srMember('forms.view');
    srSubmit('SEO VIP 2026', spam: true);
    srSubmit('Nhận vay nhanh', spam: true);
    $band = __('leads.spam_unread_band', ['n' => 2]);

    app(Tenancy::class)->enter(1, function () use ($a, $b, $band): void {
        foreach (['all', 'new'] as $tab) {
            $html = Livewire::actingAs($a)->withQueryParams(['status' => $tab])->test(Inbox::class)->assertSee($band)->assertSee(__('leads.spam_unread_go'))->html();
            expect(srRowOrder($html))->toBe(['all', 'new', 'spam', 'read', 'archived', 'trash'])
                ->and($html)->toMatch('/<span[^>]*data-review[^>]*title="'.preg_quote(e(__('leads.spam_unread_title', ['n' => 2])), '/').'"/')
                ->toMatch(srAmber(2));
        }
        // the band and the count stay off the other groups
        Livewire::actingAs($a)->withQueryParams(['status' => 'read'])->test(Inbox::class)->assertDontSee($band);

        // «Xem Thư rác»: A opens the tab; the count and the band go, the tab goes back to its place
        $page = Livewire::actingAs($a)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee($band)->set('tab', 'spam')->assertDontSee($band);
        expect(srRowOrder($page->html()))->toBe(['all', 'new', 'read', 'archived', 'spam', 'trash'])
            ->and($page->html())->not->toMatch(SR_ANY_AMBER);
        $page->set('tab', 'all')->assertDontSee($band);
        Livewire::actingAs($a)->withQueryParams(['status' => 'new'])->test(Inbox::class)->assertDontSee($band);

        // B, who only reads leads, has not looked yet
        Livewire::actingAs($b)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee($band);
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(0)
            ->and(app(LeadSpamReview::class)->unread($b->id))->toBe(2);
    });

    // a new one comes in: A sees 1, B sees 3
    srSubmit('Phòng kinh doanh Data', spam: true);
    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        Livewire::actingAs($a)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 1]));
        Livewire::actingAs($b)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 3]));

        // A takes an older one out of «Thư rác»: B has only two left to look at, A still the new one
        $older = FormSubmission::query()->where('name', 'SEO VIP 2026')->firstOrFail();
        Livewire::actingAs($a)->test(Inbox::class)->call('setStatus', $older->ulid, 'read')->assertSet('toastMsg', __('leads.toast_not_spam'));
        Livewire::actingAs($b)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 2]));
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(1)
            ->and(app(LeadSpamReview::class)->unread($b->id))->toBe(2);
    });
});

it('never counts past the leads the filter filed that sit in «Thư rác» now, however high the website\'s number', function (): void {
    $a = srMember();
    $b = srMember();
    srSubmit('SEO VIP 2026', spam: true);
    srSubmit('Nhận vay nhanh', spam: true);
    // spam from long ago, purged or moved out since: the website's number is far past what «Thư rác» holds
    app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)->add(LeadSpamReview::ARRIVED, 1530));
    expect(srArrived())->toBe(1532);

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        // A never opened the tab; B opened it long ago (an old mark)
        app(LeadSpamReview::class)->markSeen($b->id);
        LeadSpamSeen::query()->where('user_id', $b->id)->update(['spam_seen_count' => 100]);
        foreach ([$a, $b] as $member) {
            expect(app(LeadSpamReview::class)->unread($member->id))->toBe(2);
            $html = Livewire::actingAs($member)->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 2]))->html();
            // «Khác» carries the count while «Thư rác» sits in its menu (hidden until the row measures), and
            // the menu line reads «2 chưa xem lại»
            expect($html)->toMatch(srAmber(2))->toMatch(srAmber(2, onMore: true))
                ->toMatch('/<span class="shrink-0 text-small text-text-muted">'.preg_quote(e(__('leads.spam_unread_menu', ['n' => 2])), '/').'<\/span>/');
        }
        // a mark close to the website's number counts what came after it
        LeadSpamSeen::query()->where('user_id', $b->id)->update(['spam_seen_count' => 1531]);
        expect(app(LeadSpamReview::class)->unread($b->id))->toBe(1);
    });
});

it('clears the count when the address opens «Thư rác» directly, and never goes below nothing', function (): void {
    $a = srMember();
    srSubmit('SEO VIP 2026', spam: true);

    app(Tenancy::class)->enter(1, function () use ($a): void {
        Livewire::actingAs($a)->withQueryParams(['status' => 'spam'])->test(Inbox::class);
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(0);
        // a mark somehow ahead of the website's number reads as nothing waiting
        LeadSpamSeen::query()->where('user_id', $a->id)->update(['spam_seen_count' => 50]);
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(0);
        Livewire::actingAs($a)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertDontSee('data-state="spam-unread"', false);
    });
});

it('marks «Mới vào» only on the rows filed since the previous look, for that view', function (): void {
    $a = srMember();
    $old = srSubmit('SEO VIP 2026', spam: true);
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($old->id)->update(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()]));

    // the first look ever: everything the filter filed is new to this member
    app(Tenancy::class)->enter(1, function () use ($a, $old): void {
        $html = Livewire::actingAs($a)->test(Inbox::class)->set('tab', 'spam')->html();
        expect(srRow($html, $old->ulid))->toContain('data-fresh')->toContain(__('leads.spam_fresh'));
        // that look was ten minutes ago
        LeadSpamSeen::query()->where('user_id', $a->id)->update(['spam_seen_at' => now()->subMinutes(10)]);
    });

    // filed five minutes ago, after that look
    $new = srSubmit('Nhận vay nhanh', spam: true);
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($new->id)->update(['created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)]));
    // a lead a member moved into spam is never «Mới vào»: the filter did not file it
    $moved = srSubmit('Khách thật', spam: false);
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($moved->id)->update(['status' => 'spam', 'created_at' => now()->subMinutes(5)]));

    app(Tenancy::class)->enter(1, function () use ($a, $old, $new, $moved): void {
        $page = Livewire::actingAs($a)->test(Inbox::class)->set('tab', 'spam');
        $html = $page->html();
        expect(srRow($html, $new->ulid))->toContain('data-fresh')->toContain('title="'.e(__('leads.spam_fresh_title')).'"')
            ->and(srRow($html, $old->ulid))->not->toContain('data-fresh')
            ->and(srRow($html, $moved->ulid))->not->toContain('data-fresh');

        // the label stays for this view, coming back to the tab too; never on another group
        $page->set('tab', 'all');
        expect($page->html())->not->toContain('data-fresh');
        expect(srRow($page->set('tab', 'spam')->html(), $new->ulid))->toContain('data-fresh');

        // the next visit has nothing new
        expect(Livewire::actingAs($a)->test(Inbox::class)->set('tab', 'spam')->html())->not->toContain('data-fresh');
    });
});

it('marks «Mới vào» on no more than the newest leads the member had not seen, a first look included', function (): void {
    $a = srMember();
    // two filed before the website kept its number (they raised nothing), then two the filter filed since
    $before = [srFiled('Quảng cáo cũ', now()->subDays(2)), srFiled('Khuyến mãi cũ', now()->subDay())];
    $since = [srSubmit('SEO VIP 2026', spam: true), srSubmit('Nhận vay nhanh', spam: true)];

    app(Tenancy::class)->enter(1, function () use ($a, $before, $since): void {
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(2);
        $html = Livewire::actingAs($a)->test(Inbox::class)->set('tab', 'spam')->html();
        foreach ($since as $lead) {
            expect(srRow($html, $lead->ulid))->toContain('data-fresh');
        }
        foreach ($before as $lead) {
            expect(srRow($html, $lead->ulid))->not->toContain('data-fresh');
        }
    });
});

it('never reads a flagged lead a member moved into «Thư rác» as filed by the filter', function (): void {
    $a = srMember();
    // an older row: kept past the website's ceiling as «Mới» with the review flag, before leads were held in «Thư rác»
    $form = srForm();
    $held = app(Tenancy::class)->enter(1, fn () => $form->submissions()->create([
        'name' => 'Khách đông giờ cao điểm', 'data' => ['name' => 'Khách đông giờ cao điểm'], 'status' => 'new', 'is_spam' => true,
        'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
    ]));
    $filtered = srFiled('SEO VIP 2026', now()->subHours(2));
    app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)->add(LeadSpamReview::ARRIVED, 1));

    app(Tenancy::class)->enter(1, function () use ($a, $held, $filtered): void {
        Livewire::actingAs($a)->test(Inbox::class)->call('setStatus', $held->ulid, 'spam')->assertSet('toastMsg', __('leads.toast_spam'));
        $moved = FormSubmission::query()->whereKey($held->id)->firstOrFail();
        expect($moved->status)->toBe('spam')->and($moved->is_spam)->toBeTrue()
            ->and(LeadSpamReview::filedForReview($moved))->toBeFalse()
            ->and(LeadSpamReview::filedForReview(FormSubmission::query()->whereKey($filtered->id)->firstOrFail()))->toBeTrue()
            ->and(app(LeadSpamReview::class)->unread($a->id))->toBe(1);

        // the first look: the one the filter filed is «Mới vào», the moved one is not, though newer
        $html = Livewire::actingAs($a)->test(Inbox::class)->set('tab', 'spam')->html();
        expect(srRow($html, $filtered->ulid))->toContain('data-fresh')
            ->and(srRow($html, $held->ulid))->not->toContain('data-fresh');
    });
});

it('counts the filed leads among the newest in «Thư rác» when newer ones there were put by members', function (): void {
    $a = srMember();
    $b = srMember();
    $filed = [srFiled('Quảng cáo cũ', now()->subDays(3)), srFiled('Khuyến mãi cũ', now()->subDays(2))];
    srFiled('Thư rác web khác', now()->subHour(), site: 2);
    $form = srForm();
    app(Tenancy::class)->enter(1, function () use ($form): void {
        $add = fn (string $name, array $values) => $form->submissions()->create(['name' => $name, 'data' => ['name' => $name], 'status' => 'spam'] + $values);
        // newer than the filed ones: leads members moved into «Thư rác» (an older one carried the flag)
        foreach ([1, 2, 3] as $hours) {
            $add('Chuyển tay '.$hours, ['is_spam' => false, 'created_at' => now()->subHours($hours), 'updated_at' => now()->subHours($hours)]);
        }
        $add('Giữ lại rồi chuyển', ['is_spam' => true, 'created_at' => now()->subHours(4), 'updated_at' => now()->subMinutes(30)]);
        // filed by the filter, then put in the Trash: not in «Thư rác» now
        $add('Trong thùng rác', ['is_spam' => true, 'created_at' => now()->subHours(5), 'updated_at' => now()->subHours(5), 'deleted_at' => now()]);
        app(SiteCounters::class)->add(LeadSpamReview::ARRIVED, 50);
    });

    app(Tenancy::class)->enter(1, function () use ($a, $b, $filed): void {
        expect(app(LeadSpamReview::class)->unread($a->id))->toBe(count($filed));
        Livewire::actingAs($a)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 2]));
        // a mark one short of the website's number still counts one
        app(LeadSpamReview::class)->markSeen($b->id);
        LeadSpamSeen::query()->where('user_id', $b->id)->update(['spam_seen_count' => 49]);
        expect(app(LeadSpamReview::class)->unread($b->id))->toBe(1);
    });
});

it('reads at most the newest leads in «Thư rác» for the count and for opening the tab', function (): void {
    $a = srMember();
    srSubmit('SEO VIP 2026', spam: true);
    $bounded = '/limit '.LeadSpamReview::MOST.'\) AS newest/';
    // the statements that read the member's mark: the list's count, then opening «Thư rác»
    $marks = fn (): array => array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'lead_spam_seen')));

    app(Tenancy::class)->enter(1, function () use ($a, $bounded, $marks): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = Livewire::actingAs($a)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 1]));
        $count = $marks();
        DB::flushQueryLog();
        $page->set('tab', 'spam');
        $seen = array_values(array_filter($marks(), fn (string $sql): bool => str_contains($sql, 'INSERT INTO lead_spam_seen')));
        DB::disableQueryLog();

        expect($count)->not->toBeEmpty()->each->toMatch($bounded)
            ->and($seen)->toHaveCount(1)->each->toMatch($bounded);
    });
});

/** Whether $lead, read again, is still one the filter filed: the rule on the model and the one in SQL agree. */
function srStillFiled(FormSubmission $lead): bool
{
    $fresh = FormSubmission::query()->whereKey($lead->id)->firstOrFail();
    $inSql = LeadSpamReview::filed(FormSubmission::query()->whereKey($lead->id))->exists();
    expect($inSql)->toBe(LeadSpamReview::filedForReview($fresh));

    return $inSql;
}

/** As if the lead had not been touched since it was stored, so the next action alone decides. */
function srUntouched(FormSubmission $lead): void
{
    FormSubmission::query()->whereKey($lead->id)->update(['updated_at' => DB::raw('created_at')]);
}

it('keeps a lead filed by the filter only until a member action changes it', function (): void {
    $m = srMember();
    $colleague = srMember();
    $names = ['opened', 'saved', 'undone', 'bulk', 'trashed', 'untrashed'];
    $leads = [];
    foreach ($names as $i => $name) {
        $leads[$name] = srFiled('Thư rác '.$name, now()->subHours($i + 1));
    }
    app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)->add(LeadSpamReview::ARRIVED, count($names)));

    app(Tenancy::class)->enter(1, function () use ($m, $colleague, $leads): void {
        $page = Livewire::actingAs($m)->test(Inbox::class);

        // opening a lead and the bulk actions that skip spam leave it as the filter filed it
        $page->call('openLead', $leads['opened']->ulid)
            ->call('toggleSelect', [$leads['opened']->ulid])->call('bulkRead')->call('bulkDone')->call('clearSelection');
        expect(srStillFiled($leads['opened']))->toBeTrue();

        // a status saved on the lead: out of «Thư rác», then back in
        $page->call('setStatus', $leads['saved']->ulid, 'read')->assertSet('toastMsg', __('leads.toast_not_spam'));
        expect(srStillFiled($leads['saved']))->toBeFalse();
        srUntouched($leads['saved']);
        $page->call('setStatus', $leads['saved']->ulid, 'spam')->assertSet('toastMsg', __('leads.toast_spam'));
        expect(srStillFiled($leads['saved']))->toBeFalse();

        // «Hoàn tác» of a status puts it back in «Thư rác» as a member's move
        $page->call('setStatus', $leads['undone']->ulid, 'read')->assertSet('toastMsg', __('leads.toast_not_spam'));
        srUntouched($leads['undone']);
        $page->call('undoLast')->assertSet('toastMsg', __('leads.toast_undone'));
        expect(FormSubmission::query()->whereKey($leads['undone']->id)->value('status'))->toBe('spam')
            ->and(srStillFiled($leads['undone']))->toBeFalse();

        // «Là thư rác (N)» on a lead taken out of «Thư rác»
        $page->call('setStatus', $leads['bulk']->ulid, 'read')->assertSet('toastMsg', __('leads.toast_not_spam'));
        srUntouched($leads['bulk']);
        $page->call('toggleSelect', [$leads['bulk']->ulid])->call('bulkSpam')->assertSet('toastMsg', __('leads.bulk_done_spam', ['count' => 1]));
        expect(FormSubmission::query()->whereKey($leads['bulk']->id)->value('status'))->toBe('spam')
            ->and(srStillFiled($leads['bulk']))->toBeFalse();

        // the Trash, then «Khôi phục»
        $page->call('moveToTrash', $leads['trashed']->ulid)->assertSet('toastMsg', __('leads.toast_trashed'));
        expect(srStillFiled($leads['trashed']))->toBeFalse();
        srUntouched($leads['trashed']);
        $page->call('restoreLead', $leads['trashed']->ulid)->assertSet('toastMsg', __('leads.toast_restored'));
        expect(FormSubmission::query()->whereKey($leads['trashed']->id)->value('deleted_at'))->toBeNull()
            ->and(srStillFiled($leads['trashed']))->toBeFalse();

        // the Trash, then «Hoàn tác»
        $page->call('moveToTrash', $leads['untrashed']->ulid)->assertSet('toastMsg', __('leads.toast_trashed'));
        srUntouched($leads['untrashed']);
        $page->call('undoLast')->assertSet('toastMsg', __('leads.toast_undone'));
        expect(FormSubmission::query()->whereKey($leads['untrashed']->id)->value('deleted_at'))->toBeNull()
            ->and(srStillFiled($leads['untrashed']))->toBeFalse();

        // a colleague who never opened «Thư rác» has only the untouched one to look at
        expect(app(LeadSpamReview::class)->unread($colleague->id))->toBe(1);
    });
});

it('cannot be told when the previous look was, or what it left unseen, from the browser', function (): void {
    $a = srMember();

    app(Tenancy::class)->enter(1, function () use ($a): void {
        foreach (['spamSince' => '2000-01-01T00:00:00+00:00', 'spamNew' => 99, 'spamFloorAt' => '2000-01-01T00:00:00+00:00', 'spamFloorKey' => '0'] as $property => $value) {
            expect(fn () => Livewire::actingAs($a)->test(Inbox::class)->set($property, $value))
                ->toThrow(CannotUpdateLockedPropertyException::class);
        }
    });
});

it('records no look for a member without the leads permission', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    srSubmit('SEO VIP 2026', spam: true);

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->withQueryParams(['status' => 'spam'])->test(Inbox::class)->assertDontSee('data-state="spam-unread"', false);
        expect(LeadSpamSeen::query()->count())->toBe(0);
    });
});

it('keeps each website\'s marks to itself', function (): void {
    $a = srMember();
    app(Tenancy::class)->enter(1, fn () => app(LeadSpamReview::class)->markSeen($a->id));

    expect(app(Tenancy::class)->enter(1, fn (): int => DB::table('lead_spam_seen')->count()))->toBe(1)
        ->and(app(Tenancy::class)->enter(2, fn (): int => DB::table('lead_spam_seen')->count()))->toBe(0)
        ->and(app(Tenancy::class)->enter(2, fn (): int => LeadSpamSeen::query()->count()))->toBe(0)
        ->and(app(Tenancy::class)->enter(2, fn (): int => app(LeadSpamReview::class)->unread($a->id)))->toBe(0);

    // a row for website 1 cannot be written from website 2
    expect(fn () => app(Tenancy::class)->enter(2, fn () => DB::table('lead_spam_seen')->insert(['site_id' => 1, 'user_id' => $a->id, 'spam_seen_count' => 0, 'spam_seen_at' => now()])))
        ->toThrow(QueryException::class);
});

function lssShape(): array
{
    $db = DB::connection('pgsql_admin');

    return [
        'columns' => collect($db->select("select column_name, data_type, is_nullable from information_schema.columns where table_name = 'lead_spam_seen' order by ordinal_position"))
            ->mapWithKeys(fn ($r): array => [$r->column_name => $r->data_type.($r->is_nullable === 'YES' ? ' null' : '')])->all(),
        'indexes' => collect($db->select("select indexname, indexdef from pg_indexes where tablename = 'lead_spam_seen' order by indexname"))->mapWithKeys(fn ($r): array => [$r->indexname => $r->indexdef])->all(),
        'rls' => (array) $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'lead_spam_seen'"),
        'policies' => collect($db->select("select policyname, qual, with_check from pg_policies where tablename = 'lead_spam_seen'"))->map(fn ($r): array => (array) $r)->all(),
        'fks' => collect($db->select("select confrelid::regclass::text as parent, confdeltype from pg_constraint where conrelid = 'lead_spam_seen'::regclass and contype = 'f' order by 1"))->mapWithKeys(fn ($r): array => [$r->parent => $r->confdeltype])->all(),
        'grants' => collect($db->select("select privilege_type from information_schema.role_table_grants where table_name = 'lead_spam_seen' and grantee = 'app_user' order by privilege_type"))->pluck('privilege_type')->all(),
    ];
}

it('builds the marks table a website keeps to itself, and takes it down and up again', function (): void {
    $migration = require base_path('database/migrations/2160_01_01_000000_create_lead_spam_seen.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $after = lssShape();
        expect($after['columns'])->toBe([
            'id' => 'bigint', 'site_id' => 'bigint', 'user_id' => 'bigint', 'spam_seen_count' => 'bigint',
            'spam_seen_at' => 'timestamp with time zone', 'created_at' => 'timestamp with time zone null', 'updated_at' => 'timestamp with time zone null',
        ])
            ->and($after['indexes']['lead_spam_seen_site_user_unique'])->toContain('(site_id, user_id)')
            ->and($after['indexes']['lead_spam_seen_user_id_idx'])->toContain('(user_id)')
            ->and($after['rls'])->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
            ->and($after['policies'])->toHaveCount(1)
            ->and($after['policies'][0]['qual'])->toContain("current_setting('app.current_site_id'::text, true)")
            ->and($after['policies'][0]['with_check'])->toContain("current_setting('app.current_site_id'::text, true)")
            ->and($after['fks'])->toBe(['sites' => 'c', 'users' => 'c'])
            ->and($after['grants'])->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE']);

        DB::transaction(fn () => $migration->down());
        expect(DB::connection('pgsql_admin')->scalar("select to_regclass('lead_spam_seen')"))->toBeNull();

        DB::transaction(fn () => $migration->up());
        expect(lssShape())->toEqual($after);
    } finally {
        if (DB::connection('pgsql_admin')->scalar("select to_regclass('lead_spam_seen')") === null) {
            DB::transaction(fn () => $migration->up());
        }
        DB::setDefaultConnection($previous);
    }
});
