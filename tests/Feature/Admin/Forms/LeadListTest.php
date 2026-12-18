<?php

use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Support\Leads\LeadListQuery;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * "Khách liên hệ" as a list and the lead beside it: the search finds a name without its diacritics
 * and a phone by its digits; the forms and the time window narrow the list; ticked leads change
 * status together and come back with "Hoàn tác"; the rows load further by a cursor, never by an
 * offset. A member who can only read never changes a lead.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    // both websites' plans include the contacts module (a test that needs it off takes it away)
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/**
 * @param  array<string, mixed>  $attrs
 */
function listLead(string $formKey, array $attrs = []): FormSubmission
{
    return app(Tenancy::class)->enter(1, function () use ($formKey, $attrs): FormSubmission {
        $form = Form::query()->firstOrCreate(['key' => $formKey], ['name' => ['vi' => $formKey === 'quote' ? 'Yêu cầu báo giá' : 'Liên hệ'], 'status' => 'active']);

        return FormSubmission::query()->create(array_merge([
            'form_id' => $form->id,
            'data' => ['message' => 'Xin báo giá trục thép'],
            'name' => 'Khách',
            'status' => 'new',
        ], $attrs));
    });
}

function leadManager(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['forms.view', 'forms.manage']));

    return $user->fresh() ?? $user;
}

// read inside the site the test is already in: entering it again would end its context (and the
// member's permissions) for the calls that follow
function leadStatus(FormSubmission $lead): ?string
{
    $status = FormSubmission::query()->whereKey($lead->id)->value('status');

    return is_string($status) ? $status : null;
}

it('finds a name typed without diacritics, and a phone by its digits', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Nguyễn Thị Ánh', 'phone' => '0912 345 678']);
    listLead('contact', ['name' => 'Trần Văn Đức', 'phone' => '0988000111']);

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->set('search', 'nguyen thi anh')
            ->assertSee('Nguyễn Thị Ánh')->assertDontSee('Trần Văn Đức')
            ->set('search', '345678')
            ->assertSee('Nguyễn Thị Ánh')->assertDontSee('Trần Văn Đức')
            ->set('search', 'đức')
            ->assertSee('Trần Văn Đức')->assertDontSee('Nguyễn Thị Ánh');
    });
});

it('narrows the list by form and by time, and says how many of how many it found', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Lê Hoàng Bảo']);
    $quote = listLead('quote', ['name' => 'Phạm Minh Đạt']);
    listLead('contact', ['name' => 'Võ Thành Đông', 'created_at' => now()->subDays(20)]);
    $quoteForm = app(Tenancy::class)->enter(1, fn () => Form::query()->whereKey($quote->form_id)->value('ulid'));

    app(Tenancy::class)->enter(1, function () use ($manager, $quoteForm): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->set('formF', [$quoteForm])
            ->assertSee('Phạm Minh Đạt')->assertDontSee('Lê Hoàng Bảo')
            ->assertSee(__('leads.match_of', ['n' => 1, 'm' => 3]))
            ->call('clearAllFilters')
            ->set('when', '7')
            ->assertSee('Lê Hoàng Bảo')->assertDontSee('Võ Thành Đông')
            ->set('when', 'range')->set('from', now()->subDays(25)->format('Y-m-d'))->set('to', now()->subDays(15)->format('Y-m-d'))
            ->assertSee('Võ Thành Đông')->assertDontSee('Lê Hoàng Bảo');
    });
});

it('changes the ticked leads together, skipping those already there, and undoes it', function (): void {
    $manager = leadManager();
    $a = listLead('contact', ['name' => 'Đặng Thu Hà', 'status' => 'new']);
    $b = listLead('contact', ['name' => 'Bùi Quốc Việt', 'status' => 'archived']);
    $c = listLead('contact', ['name' => 'Hồ Ngọc Ánh', 'status' => 'read']);

    app(Tenancy::class)->enter(1, function () use ($manager, $a, $b, $c): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)
            ->call('toggleSelect', [$a->ulid, $b->ulid, $c->ulid])
            ->assertSee(__('leads.bulk_archived', ['count' => 2]))
            ->call('bulkDone')
            ->assertSee(__('leads.bulk_done_archived', ['count' => 2]));
        expect([leadStatus($a), leadStatus($b), leadStatus($c)])->toBe(['archived', 'archived', 'archived']);

        $page->call('undoLast')->assertSee(__('leads.toast_undone'));
        expect([leadStatus($a), leadStatus($b), leadStatus($c)])->toBe(['new', 'archived', 'read']);
    });
});

it('moves a lead into spam and back, the toast offering undo', function (): void {
    $manager = leadManager();
    $lead = listLead('contact', ['name' => 'Lý Gia Hân', 'status' => 'read']);

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class, ['ulid' => $lead->ulid])
            ->call('setStatus', $lead->ulid, 'spam')
            ->assertSee(__('leads.toast_spam'))
            ->assertSee(__('leads.spam_note'));
        expect(leadStatus($lead))->toBe('spam');

        $page->call('undoLast');
        expect(leadStatus($lead))->toBe('read');
    });
});

it('refuses a status the lead cannot have', function (): void {
    $manager = leadManager();
    $lead = listLead('contact', ['status' => 'new']);

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        Livewire::actingAs($manager)->test(Inbox::class)->call('setStatus', $lead->ulid, 'deleted')->assertStatus(422);
        expect(leadStatus($lead))->toBe('new');
    });
});

it('never lets a view-only member tick leads or change them in bulk', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    $lead = listLead('contact', ['name' => 'Mai Phương Thảo', 'status' => 'new']);

    app(Tenancy::class)->enter(1, function () use ($viewer, $lead): void {
        Livewire::actingAs($viewer->fresh())->test(Inbox::class)
            ->assertSee('Mai Phương Thảo')
            ->assertDontSee(__('leads.select_all'))
            ->set('selected', [$lead->ulid])
            ->call('bulkSpam')
            ->assertForbidden();
        expect(leadStatus($lead))->toBe('new');
    });
});

it('loads further rows down a cursor, newest first', function (): void {
    $manager = leadManager();
    foreach (range(1, 18) as $i) {
        listLead('contact', ['name' => sprintf('Khách số %02d', $i), 'created_at' => now()->subMinutes(100 - $i)]);
    }

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->assertSee('Khách số 18')->assertSee('Khách số 04')->assertDontSee('Khách số 03')
            ->assertSee(__('leads.shown_of', ['n' => 15, 'm' => 18]))
            ->call('loadMore')
            ->assertSee('Khách số 03')->assertSee('Khách số 01')
            ->assertDontSee(__('leads.load_more'));
    });
});

it('flags a lead the automatic filter took for spam, and a blank answer as not filled', function (): void {
    $manager = leadManager();
    $lead = app(Tenancy::class)->enter(1, function (): FormSubmission {
        $form = Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Yêu cầu báo giá'], 'status' => 'active']);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'sort_order' => 1],
            ['key' => 'company', 'type' => 'text', 'label' => ['vi' => 'Tên công ty'], 'sort_order' => 2],
        ]);

        return $form->submissions()->create(['data' => ['name' => 'Ông Đỗ Tiến'], 'name' => 'Ông Đỗ Tiến', 'status' => 'read', 'is_spam' => true]);
    });

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        Livewire::actingAs($manager)->test(Inbox::class, ['ulid' => $lead->ulid])
            ->assertSee(__('leads.flagged_off'))
            ->assertSeeInOrder(['Tên công ty', __('leads.not_filled')])
            ->assertSee(__('leads.no_contact_left'));
    });
});

it('never opens another site\'s lead by its code', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Lâm Khánh Ngọc']);
    $other = app(Tenancy::class)->enter(2, function (): FormSubmission {
        $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);

        return $form->submissions()->create(['data' => [], 'name' => 'Khách của site khác', 'phone' => '0977111222', 'status' => 'new']);
    });

    $this->actingAs($manager)->get('http://a.test/admin/forms/'.$other->ulid)
        ->assertOk()
        ->assertSee('Lâm Khánh Ngọc')
        ->assertDontSee('Khách của site khác')
        ->assertDontSee('0977111222');
    expect(app(Tenancy::class)->enter(2, fn () => FormSubmission::query()->whereKey($other->id)->value('status')))->toBe('new');
});

it('says so when the site has no lead yet', function (): void {
    $manager = leadManager();

    $this->actingAs($manager)->get('http://a.test/admin/forms')
        ->assertOk()
        ->assertSee('data-state="empty"', false)
        ->assertSee(__('leads.empty_title'));
});

/** A published page of site 1 at /$slug showing the contact form (a «Biểu mẫu» block with no key), with its route. */
function leadsContactPage(string $slug, string $status = 'published'): void
{
    app(Tenancy::class)->enter(1, function () use ($slug, $status): void {
        Form::query()->firstOrCreate(['key' => Form::SYSTEM_KEY], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => $slug, 'status' => $status,
            'body' => ['blocks' => [['type' => 'form', 'props' => []]]]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'entry_id' => $entry->id]);
    });
}

/** @return list<Element> the empty card's buttons, in order */
function leadsEmptyButtons(string $html): array
{
    $card = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-state="empty"]');
    expect($card)->toBeInstanceOf(Element::class);
    $row = $card?->querySelector('[data-empty-actions]');

    return $row === null ? [] : array_values(iterator_to_array($row->children));
}

it('offers «Xem trang Liên hệ» (a new tab) and «Đặt biểu mẫu vào trang khác» side by side on the empty card', function (): void {
    $manager = leadManager();
    leadsContactPage('lien-he');

    $buttons = leadsEmptyButtons($this->actingAs($manager)->get('http://a.test/admin/forms')->assertOk()->getContent());

    expect($buttons)->toHaveCount(2);
    [$view, $place] = $buttons;
    expect($view->tagName)->toBe('A')
        ->and($view->getAttribute('href'))->toBe('/lien-he')
        ->and($view->getAttribute('target'))->toBe('_blank')
        ->and((string) $view->getAttribute('rel'))->toContain('noopener')
        ->and($view->textContent)->toContain(__('leads.empty_view_page'))
        ->and($view->querySelector('svg'))->toBeInstanceOf(Element::class)
        ->and($place->tagName)->toBe('A')
        ->and($place->getAttribute('href'))->toBe(route('admin.form-builder.index'))
        ->and($place->textContent)->toContain(__('leads.empty_place_form'));
});

it('leaves «Xem trang Liên hệ» out while no page visitors can open shows the contact form', function (): void {
    $manager = leadManager();
    leadsContactPage('lien-he', 'draft');

    $buttons = leadsEmptyButtons($this->actingAs($manager)->get('http://a.test/admin/forms')->assertOk()->getContent());

    expect($buttons)->toHaveCount(1)
        ->and($buttons[0]->textContent)->toContain(__('leads.empty_place_form'));
});

it('gives a member who only reads leads no way to the forms screen from the empty card', function (): void {
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'editor', ['forms.view']));
    leadsContactPage('lien-he');

    $html = $this->actingAs($viewer->fresh())->get('http://a.test/admin/forms')->assertOk()->getContent();
    $buttons = leadsEmptyButtons($html);

    expect($buttons)->toHaveCount(1)
        ->and($buttons[0]->getAttribute('href'))->toBe('/lien-he')
        ->and($html)->not->toContain(e(__('leads.empty_place_form')));
});

it('names how many leads «Chọn tất cả» picks where it has a row of its own, and keeps the short words beside the search', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Đặng Thu Hà']);
    listLead('contact', ['name' => 'Bùi Quốc Việt']);

    $dom = HTMLDocument::createFromString($this->actingAs($manager)->get('http://a.test/admin/forms')->assertOk()->getContent(), LIBXML_NOERROR);
    $row = $dom->querySelector('[data-lead-pick-all]');
    $box = $row?->querySelector('[role="checkbox"]');
    $long = __('leads.select_all_aria', ['n' => '2']);

    expect($box)->toBeInstanceOf(Element::class)
        // the row of its own begins where the list becomes the column beside the lead
        ->and($row?->classList->contains('@min-[58.75rem]/kl:basis-full'))->toBeTrue()
        ->and($box?->getAttribute('aria-label'))->toBe($long);
    $words = array_values(iterator_to_array($box?->querySelector('.list-ck-label')?->children ?? []));
    expect($words)->toHaveCount(2);
    [$short, $full] = $words;
    expect(trim($short->textContent))->toBe(__('leads.select_all'))
        ->and($short->classList->contains('@min-[58.75rem]/kl:hidden'))->toBeTrue()
        ->and($short->classList->contains('hidden'))->toBeFalse()
        ->and(trim($full->textContent))->toBe($long)
        ->and($full->classList->contains('hidden'))->toBeTrue()
        ->and($full->classList->contains('@min-[58.75rem]/kl:inline'))->toBeTrue();
});

it('shows the plan card, and reads no lead, when the site has no contacts module', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Tạ Minh Khôi']);
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['site_type_id' => null]);
    app()->forgetInstance(Entitlement::class);

    $this->actingAs($manager)->get('http://a.test/admin/forms')
        ->assertOk()
        ->assertSee('data-state="plan"', false)
        ->assertSee(__('leads.plan_title'))
        ->assertDontSee('Tạ Minh Khôi');
});

function otherSiteLead(string $name): FormSubmission
{
    return app(Tenancy::class)->enter(2, function () use ($name): FormSubmission {
        $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);

        return FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['message' => 'x'], 'name' => $name, 'status' => 'new']);
    });
}

function leadStatusOn(int $site, string $ulid): ?string
{
    $status = DB::connection('pgsql_admin')->table('form_submissions')->where('site_id', $site)->where('ulid', $ulid)->value('status');

    return is_string($status) ? $status : null;
}

it('pages by a cursor of time and code, never a raw numeric id', function (): void {
    $manager = leadManager();
    foreach (range(1, 18) as $i) {
        listLead('contact', ['name' => sprintf('Khách số %02d', $i), 'created_at' => now()->subMinutes(100 - $i)]);
    }
    $oldest = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('name', 'Khách số 01')->firstOrFail());

    app(Tenancy::class)->enter(1, function () use ($manager, $oldest): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)->call('loadMore');
        $until = $page->get('until');
        expect($until)->toBeString()->toEndWith('|'.$oldest->ulid)->not->toEndWith('|'.$oldest->id);
        $page->assertSee('Khách số 01');
    });
});

it('leaves a lead alone on undo when a colleague changed it after the action', function (): void {
    $manager = leadManager();
    $a = listLead('contact', ['name' => 'Đặng Thu Hà', 'status' => 'new']);
    $b = listLead('contact', ['name' => 'Bùi Quốc Việt', 'status' => 'new']);

    app(Tenancy::class)->enter(1, function () use ($manager, $a, $b): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)
            ->call('toggleSelect', [$a->ulid, $b->ulid])
            ->call('bulkDone');
        expect([leadStatus($a), leadStatus($b)])->toBe(['archived', 'archived']);

        FormSubmission::query()->whereKey($a->id)->update(['status' => 'spam']);
        $page->call('undoLast')->assertSee(__('leads.undo_partial', ['count' => 1, 'left' => 1]));
        expect([leadStatus($a), leadStatus($b)])->toBe(['spam', 'new']);
    });
});

it('says the undo did nothing when a colleague changed every lead after the action', function (): void {
    $manager = leadManager();
    $a = listLead('contact', ['name' => 'Đặng Thu Hà', 'status' => 'new']);

    app(Tenancy::class)->enter(1, function () use ($manager, $a): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)
            ->call('toggleSelect', [$a->ulid])
            ->call('bulkDone');

        FormSubmission::query()->whereKey($a->id)->update(['status' => 'spam']);
        $page->call('undoLast')
            ->assertSee(__('leads.undo_changed'))
            ->assertDontSee(__('leads.toast_undone'));
        expect(leadStatus($a))->toBe('spam');
    });
});

it('pages leads sent in the same second by their code, none twice and none skipped', function (): void {
    $manager = leadManager();
    $at = now()->subHour()->startOfSecond();
    foreach (range(1, 18) as $i) {
        listLead('contact', ['name' => sprintf('Cùng lúc %02d', $i), 'created_at' => $at]);
    }

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class);
        $first = preg_match_all('/Cùng lúc \d{2}/', $page->html(), $m) ? array_unique($m[0]) : [];
        expect($first)->toHaveCount(15);

        $page->call('loadMore')->assertDontSee(__('leads.load_more'));
        $all = preg_match_all('/Cùng lúc \d{2}/', $page->html(), $m) ? array_values(array_unique($m[0])) : [];
        sort($all);
        expect($all)->toBe(array_map(fn (int $i): string => sprintf('Cùng lúc %02d', $i), range(1, 18)));
    });
});

it('never falls back to the whole list when a form filter names no known form', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Lê Hoàng Bảo']);
    $foreign = app(Tenancy::class)->enter(2, fn () => Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Khác'], 'status' => 'active'])->ulid);

    app(Tenancy::class)->enter(1, function () use ($manager, $foreign): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)
            ->set('formF', [$foreign, '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->assertDontSee('Lê Hoàng Bảo');
        // the filter stays on, so the next request still matches nothing and "clear filters" stays offered
        expect($page->get('formF'))->toHaveCount(2);
        $page->call('clearSelection')->assertDontSee('Lê Hoàng Bảo');
        $page->call('clearAllFilters')->assertSee('Lê Hoàng Bảo');
    });
});

it('counts a time range to the end of its last day in the site zone', function (): void {
    $manager = leadManager();
    // the site zone is Asia/Ho_Chi_Minh (UTC+7)
    listLead('contact', ['name' => 'Trong ngày cuối', 'created_at' => '2026-07-10 16:30:00']);   // 23:30 on 10/07 local
    listLead('contact', ['name' => 'Sang ngày sau', 'created_at' => '2026-07-10 17:30:00']);     // 00:30 on 11/07 local

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->set('from', '2026-07-10')->set('to', '2026-07-10')
            ->assertSee('Trong ngày cuối')->assertDontSee('Sang ngày sau');
    });
});

it('adds the last day in the site zone before turning to UTC across a daylight-saving change', function (): void {
    $zone = 'America/New_York';
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('general', 'timezone', ['tz' => $zone]));
    app(SiteTime::class)->forget();
    $manager = leadManager();
    // 2026-11-01 is 25 hours long in New York: its end is 2026-11-02 05:00 UTC
    listLead('contact', ['name' => 'Cuối ngày đổi giờ', 'created_at' => '2026-11-02 04:30:00']);
    listLead('contact', ['name' => 'Đã sang ngày sau', 'created_at' => '2026-11-02 05:30:00']);

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->set('from', '2026-11-01')->set('to', '2026-11-01')
            ->assertSee('Cuối ngày đổi giờ')->assertDontSee('Đã sang ngày sau');
    });
});

it('puts the address and the subject into the mail link encoded, so no header can be added', function (): void {
    $manager = leadManager();
    $lead = listLead('contact', ['name' => 'Khách thư', 'email' => 'a@b.test?bcc=x@y.test&cc=z']);

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $html = Livewire::actingAs($manager)->test(Inbox::class, ['ulid' => $lead->ulid])->html();
        expect($html)->toContain('mailto:a@b.test%3Fbcc%3Dx@y.test%26cc%3Dz?subject=')
            ->not->toContain('mailto:a@b.test?bcc');
    });
});

it('changes nothing of another site\'s lead from the ticks or the status buttons, and the undo cannot be set from the page', function (): void {
    $manager = leadManager();
    $mine = listLead('contact', ['name' => 'Của tôi', 'status' => 'new']);
    $theirs = otherSiteLead('Của người khác');

    app(Tenancy::class)->enter(1, function () use ($manager, $mine, $theirs): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->call('toggleSelect', [$mine->ulid, $theirs->ulid])
            ->call('bulkSpam')
            ->assertOk()
            ->assertSee(__('leads.bulk_done_spam', ['count' => 1]))
            ->call('setStatus', $theirs->ulid, 'archived')
            ->assertSee(__('leads.gone'))
            ->assertDontSee('Của người khác');
        expect(leadStatus($mine))->toBe('spam');

        // the page cannot hand the undo another website's lead: the undo is filled only by the server
        expect(fn () => Livewire::actingAs($manager)->test(Inbox::class)
            ->set('undoOp', ['set' => 'new', 'items' => [$theirs->ulid => 'archived']]))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });
    expect(leadStatusOn(2, $theirs->ulid))->toBe('new');
});

it('refuses every write once the plan loses the contacts module', function (): void {
    $manager = leadManager();
    $lead = listLead('contact', ['name' => 'Tạ Minh Khôi', 'status' => 'new']);

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $pages = [];
        foreach (range(1, 3) as $i) {
            $pages[] = Livewire::actingAs($manager)->test(Inbox::class)->call('toggleSelect', [$lead->ulid]);
        }
        DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['site_type_id' => null]);
        app()->forgetInstance(Entitlement::class);

        $pages[0]->call('setStatus', $lead->ulid, 'spam')->assertForbidden();
        $pages[1]->call('bulkDone')->assertForbidden();
        $pages[2]->call('toggleSelect', [$lead->ulid])->assertForbidden();
        expect(leadStatus($lead))->toBe('new');
    });
});

it('reads the search text literally: a percent sign or an underscore is no wildcard', function (): void {
    $manager = leadManager();
    listLead('contact', ['name' => 'Giảm 50% hôm nay']);
    listLead('contact', ['name' => 'Giảm 70 hôm nay']);
    listLead('contact', ['name' => 'Mã a_b']);
    listLead('contact', ['name' => 'Mã xyz']);

    // a sign separates words like a space: "50%" asks for a word starting "50", "a_b" for words starting "a" and "b"
    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->set('search', '50%')
            ->assertSee('Giảm 50% hôm nay')->assertDontSee('Giảm 70 hôm nay')
            ->set('search', 'a_b')
            ->assertSee('Mã a_b')->assertDontSee('Mã xyz')
            ->set('search', '%')
            ->assertSee(__('leads.no_match'))->assertDontSee('Mã a_b');
    });
});

it('asks the read permission on every screen-state call, not only on render', function (): void {
    $author = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($author, 'author', ['entries.view']));

    app(Tenancy::class)->enter(1, function () use ($author): void {
        foreach ([['closeLead', []], ['removeForm', ['x']], ['resetFilterGroup', ['form']], ['clearAllFilters', []], ['clearSelection', []], ['closeToast', [1]]] as [$method, $args]) {
            Livewire::actingAs($author)->test(Inbox::class)->call($method, ...$args)->assertForbidden();
        }
    });
});

it('prints no per-form numbers when the site is past the cap, even with a form ticked', function (): void {
    $lead = listLead('contact', ['name' => 'Một']);
    DB::connection('pgsql_admin')->statement(
        "insert into form_submissions (site_id, ulid, form_id, data, status, is_spam, created_at, updated_at)
         select 1, left(md5(g::text), 26), ?, '{}', 'new', false, now(), now() from generate_series(1, ?) g",
        [$lead->form_id, LeadListQuery::CAP + 1],
    );

    app(Tenancy::class)->enter(1, function () use ($lead): void {
        $query = new LeadListQuery('', [$lead->form_id], '', '', '', app(SiteTime::class));
        // the ticked form alone looks small to the caller; the site as a whole is past the cap
        expect($query->formCounts('all', [$lead->form_id], 1))->toBeNull();
    });
});

it('never lists, counts or opens the leads of a form being deleted', function (): void {
    $manager = leadManager();
    $kept = listLead('contact', ['name' => 'Lê Hoàng Bảo']);
    listLead('contact', ['name' => 'Võ Thành Đông', 'status' => 'spam', 'is_spam' => true]);
    $going = listLead('quote', ['name' => 'Phạm Minh Đạt']);
    listLead('quote', ['name' => 'Phạm Văn Đạt', 'status' => 'spam', 'is_spam' => true]);
    // «Xóa» on a form past the inline limit: its leads stay until their batches run
    DB::connection('pgsql_admin')->table('forms')->where('id', $going->form_id)->update(['status' => Form::DELETING]);

    $contactForm = app(Tenancy::class)->enter(1, fn () => Form::query()->whereKey($kept->form_id)->value('ulid'));

    app(Tenancy::class)->enter(1, function () use ($manager, $contactForm): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->assertSee('Lê Hoàng Bảo')->assertDontSee('Phạm Minh Đạt')
            ->assertViewHas('counts', fn (array $counts): bool => $counts['all'] === 1 && $counts['new'] === 1 && $counts['spam'] === 1)
            ->assertViewHas('whenCounts', fn (array $counts): bool => $counts[''] === 1)
            ->set('tab', 'spam')
            ->assertSee('Võ Thành Đông')->assertDontSee('Phạm Văn Đạt')
            ->set('tab', 'all')
            // "N of M": the whole list (M) holds none of the form's leads either
            ->set('formF', [$contactForm])
            ->assertSee(__('leads.match_of', ['n' => 1, 'm' => 1]));
    });

    // nor by its code
    $this->actingAs($manager)->get('http://a.test/admin/forms/'.$going->ulid)
        ->assertOk()->assertSee('Lê Hoàng Bảo')->assertDontSee('Phạm Minh Đạt');
});

it('says the site has no lead yet when the only ones left are a deleting form\'s', function (): void {
    $manager = leadManager();
    $going = listLead('quote', ['name' => 'Phạm Minh Đạt']);
    DB::connection('pgsql_admin')->table('forms')->where('id', $going->form_id)->update(['status' => Form::DELETING]);

    $this->actingAs($manager)->get('http://a.test/admin/forms')
        ->assertOk()
        ->assertSee('data-state="empty"', false)
        ->assertDontSee('Phạm Minh Đạt');
});

it('says a lead is gone, changing nothing, when its form went to deleting while it was open or ticked', function (): void {
    $manager = leadManager();
    $lead = listLead('quote', ['name' => 'Phạm Minh Đạt']);

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)->call('openLead', $lead->ulid)->call('toggleSelect', [$lead->ulid]);
        DB::connection('pgsql_admin')->table('forms')->where('id', $lead->form_id)->update(['status' => Form::DELETING]);

        $page->call('setStatus', $lead->ulid, 'archived')->assertSet('toastMsg', __('leads.gone'))->assertSet('toastTone', 'error')
            ->call('bulkDone');
        expect(leadStatus($lead))->toBe('read');
    });
});

/**
 * Leads for the «Sắp xếp» tests: statuses spread over the groups, sent in the same few minutes so
 * that many share one `created_at`, with codes that do not follow the sending order. Spam, a lead in
 * the Trash and another website's lead are there to be left out. Returns each listed lead's name,
 * its status and sending time and its code, by code.
 *
 * @return array<string, array{name: string, status: string, at: string, ulid: string}>
 */
function sortLeads(): array
{
    $statuses = ['archived', 'new', 'read', 'read', 'new', 'archived', 'spam'];
    $made = [];
    foreach (range(1, 28) as $i) {
        $status = $statuses[$i % count($statuses)];
        // four leads share each minute: ties inside a group and across groups
        $at = Carbon::parse('2026-12-01 08:00:00+00')->addMinutes(intdiv($i, 4));
        $ulid = str_pad((string) (($i * 11) % 29 + 1), 26, '0', STR_PAD_LEFT);
        listLead('contact', ['name' => sprintf('Xếp số %02d', $i), 'status' => $status, 'created_at' => $at, 'ulid' => $ulid]);
        if ($status !== 'spam') {
            $made[$ulid] = ['name' => sprintf('Xếp số %02d', $i), 'status' => $status, 'at' => $at->format('Y-m-d H:i:s'), 'ulid' => $ulid];
        }
    }
    // in the Trash: never listed, in no order
    listLead('contact', ['name' => 'Xếp thùng rác', 'status' => 'new', 'deleted_at' => now(), 'created_at' => now()]);
    // another website's lead
    app(Tenancy::class)->enter(2, function (): void {
        $form = Form::query()->firstOrCreate(['key' => 'contact'], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        FormSubmission::query()->create(['form_id' => $form->id, 'data' => [], 'name' => 'Xếp website khác', 'status' => 'new', 'created_at' => now()]);
    });

    return $made;
}

/**
 * The listed leads' codes in the order a sort promises: for «Cần xử lý trước» the rank of the status
 * first (new, read, then the rest), and newest first, the code deciding a tie, inside each group.
 *
 * @param  array<string, array{name: string, status: string, at: string, ulid: string}>  $made
 * @return list<string>
 */
function sortExpected(array $made, string $sort, string $tab = 'all'): array
{
    $rows = array_values(array_filter($made, fn (array $l): bool => $tab === 'all' || $l['status'] === $tab));
    $rank = fn (array $l): int => $sort === 'todo' ? ['new' => 0, 'read' => 1][$l['status']] ?? 2 : 0;
    usort($rows, function (array $a, array $b) use ($sort, $rank): int {
        $by = $rank($a) <=> $rank($b);
        if ($by !== 0) {
            return $by;
        }
        $by = $sort === 'old' ? $a['at'] <=> $b['at'] : $b['at'] <=> $a['at'];

        return $by !== 0 ? $by : ($sort === 'old' ? strcmp($a['ulid'], $b['ulid']) : strcmp($b['ulid'], $a['ulid']));
    });

    return array_column($rows, 'ulid');
}

function sortQuery(string $sort, string $search = '', int $gather = LeadListQuery::GATHER): LeadListQuery
{
    return new LeadListQuery($search, [], '', '', '', app(SiteTime::class), hiddenFormIds: [], gather: $gather, sort: $sort);
}

/** @return list<string> */
function sortCodes(Collection $rows): array
{
    return array_values($rows->pluck('ulid')->map(fn (mixed $u): string => (string) $u)->all());
}

it('reads the list newest first, oldest first, or the leads to act on first, a tie broken by the code', function (string $sort): void {
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($sort, $made): void {
        expect(sortCodes(sortQuery($sort)->rows('all', null, 100, 300)))->toBe(sortExpected($made, $sort));
    });
})->with(['new', 'old', 'todo']);

it('puts the leads to act on in three groups, and keeps spam and the Trash out of them', function (): void {
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($made): void {
        $rows = sortQuery('todo')->rows('all', null, 100, 300);
        $statuses = $rows->pluck('status')->values()->all();
        expect($rows)->toHaveCount(count($made))
            ->and($statuses)->toBe([...array_filter($statuses, fn ($s) => $s === 'new'), ...array_filter($statuses, fn ($s) => $s === 'read'), ...array_filter($statuses, fn ($s) => $s === 'archived')])
            ->and(array_unique($statuses))->toHaveCount(3)
            ->and($rows->pluck('name')->all())->not->toContain('Xếp thùng rác', 'Xếp website khác');
        // every status but spam has its group, in this order
        expect(LeadListQuery::TODO_GROUPS)->toBe(array_values(array_filter(['new', 'read', 'archived', 'spam'], fn (string $s): bool => $s !== 'spam')))
            ->and([...LeadListQuery::TODO_GROUPS, 'spam'])->toEqualCanonicalizing(LeadListQuery::STATUSES);
    });
});

it('reads «Cần xử lý trước» as newest first inside one status, and in the Trash', function (string $tab): void {
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($tab, $made): void {
        $todo = sortCodes(sortQuery('todo')->rows($tab, null, 100, 300));
        expect($todo)->not->toBeEmpty()
            ->and($todo)->toBe(sortCodes(sortQuery('new')->rows($tab, null, 100, 300)));
        if ($tab !== 'trash') {
            expect($todo)->toBe(sortExpected($made, 'new', $tab));
        }
    });
})->with(['new', 'read', 'archived', 'trash']);

it('pages every order by its cursor with every lead once, in order, in both reading directions', function (string $sort, string $search, int $gather): void {
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($sort, $search, $gather, $made): void {
        $list = sortQuery($sort, $search, $gather);
        $expected = sortExpected($made, $sort);
        $until = null;
        $loaded = 7;
        $steps = 0;
        // as «Tải thêm» does: the list reads down to the cursor of the last row, the cursor moves 7 rows
        while (true) {
            $rows = sortCodes($list->rows('all', $until, 7, 300));
            // the rows read down to the cursor are the head of the whole order, none twice or missing
            expect($rows)->toBe(array_slice($expected, 0, min($loaded, count($expected))));
            $next = $list->nextCursor('all', $until, 7, 7);
            if ($next === $until) {
                break;
            }
            $until = $next;
            $loaded += 7;
            expect(++$steps)->toBeLessThan(10);
        }
        expect($rows)->toBe($expected)->and($steps)->toBe(3);
        // the cursor of the last row read through is the last lead
        $last = $made[$expected[count($expected) - 1]];
        expect($until)->toEndWith('|'.$last['ulid']);
        if ($sort === 'todo') {
            expect($until)->toStartWith('2|');
        }
    });
})->with([
    'newest first' => ['new', '', LeadListQuery::GATHER],
    'oldest first' => ['old', '', LeadListQuery::GATHER],
    'to act on first' => ['todo', '', LeadListQuery::GATHER],
    'oldest first, a search gathering its leads' => ['old', 'xep', LeadListQuery::GATHER],
    'to act on first, a search gathering its leads' => ['todo', 'xep', LeadListQuery::GATHER],
    'to act on first, a search too common to gather' => ['todo', 'xep', 0],
    'newest first, a search too common to gather' => ['new', 'xep', 0],
]);

it('crosses from one group to the next in the middle of a page, and from a page to the next', function (): void {
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($made): void {
        $groups = array_count_values(array_column($made, 'status'));
        $expected = sortExpected($made, 'todo');
        // the first page of 7 takes the leads of `new` and starts the next group
        $page = sortQuery('todo')->rows('all', null, $groups['new'] + 2, 300);
        expect(sortCodes($page))->toBe(array_slice($expected, 0, $groups['new'] + 2))
            ->and($page->pluck('status')->unique()->values()->all())->toBe(['new', 'read']);

        // the cursor of its last row (a `read` lead, rank 1) carries on in that group, then into the last
        $cursor = sortQuery('todo')->nextCursor('all', null, $groups['new'] + 2, 0);
        expect($cursor)->toStartWith('1|')->and($cursor)->toEndWith('|'.$expected[$groups['new'] + 1]);
        $next = sortCodes(sortQuery('todo')->rows('all', $cursor, 1, 300));
        expect($next)->toBe(array_slice($expected, 0, $groups['new'] + 2));

        // a cursor on the last lead of `read` leaves only the last group
        $edge = '1|'.($made[$expected[$groups['new'] + $groups['read'] - 1]]['at']).'.000000+00:00|'.$expected[$groups['new'] + $groups['read'] - 1];
        $after = sortQuery('todo')->nextCursor('all', $edge, 0, 2);
        expect($after)->toStartWith('2|')->and($after)->toEndWith('|'.$expected[$groups['new'] + $groups['read'] + 1]);
    });
});

it('lists the leads in the order asked from the address, and starts again from the top when it changes', function (): void {
    $manager = leadManager();
    $made = sortLeads();
    $names = fn ($page): array => preg_match_all('/Xếp số \d{2}/', $page->html(), $m) ? array_values(array_unique($m[0])) : [];

    app(Tenancy::class)->enter(1, function () use ($manager, $made, $names): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class);
        expect($page->get('sort'))->toBe('new');
        foreach (['old', 'todo'] as $sort) {
            $page->call('loadMore')->call('setSort', $sort);
            expect($page->get('sort'))->toBe($sort)->and($page->get('until'))->toBeNull();
            $expected = array_map(fn (string $u): string => $made[$u]['name'], array_slice(sortExpected($made, $sort), 0, 15));
            expect($names($page))->toBe($expected);
            $page->assertSeeHtml('data-sort="'.$sort.'"');
        }

        // the order set straight on the property (not through setSort) also drops the cursor of the old order
        $page->call('setSort', 'new')->call('loadMore');
        expect($page->get('until'))->not->toBeNull();
        $page->set('sort', 'old');
        expect($page->get('until'))->toBeNull();
        expect($names($page))->toBe(array_map(fn (string $u): string => $made[$u]['name'], array_slice(sortExpected($made, 'old'), 0, 15)));

        // the order is in the address, and only when it is not the default
        $page->call('setSort', 'new')->assertSet('sort', 'new');
        expect($names(Livewire::actingAs($manager)->withQueryParams(['sort' => 'old'])->test(Inbox::class)))
            ->toBe(array_map(fn (string $u): string => $made[$u]['name'], array_slice(sortExpected($made, 'old'), 0, 15)));
    });
});

it('reads an order it does not know as newest first, from the address and from a call', function (): void {
    $manager = leadManager();
    $made = sortLeads();

    app(Tenancy::class)->enter(1, function () use ($manager, $made): void {
        $page = Livewire::actingAs($manager)->withQueryParams(['sort' => 'nonsense'])->test(Inbox::class);
        expect($page->get('sort'))->toBe('new');
        $page->call('setSort', 'old')->call('setSort', '"; drop table form_submissions; --')->assertSet('sort', 'new');
        expect(sortCodes(sortQuery('nonsense')->rows('all', null, 100, 300)))->toBe(sortExpected($made, 'new'));
    });
});

it('reads a list in the same number of statements, whatever its order or its size', function (): void {
    $count = function (string $sort, string $search, int $gather): int {
        $list = sortQuery($sort, $search, $gather);
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $cursor = $list->nextCursor('all', null, 7, 7);
        $list->rows('all', null, 7, 300);
        $list->rows('all', $cursor, 7, 300);
        $list->nextCursor('all', $cursor, 7, 7);

        return $n;
    };
    $all = fn (): array => array_map(
        fn (array $c): int => $count(...$c),
        [['new', '', LeadListQuery::GATHER], ['old', '', LeadListQuery::GATHER], ['todo', '', LeadListQuery::GATHER],
            ['old', 'xep', LeadListQuery::GATHER], ['todo', 'xep', LeadListQuery::GATHER], ['todo', 'xep', 0]],
    );

    foreach (range(1, 6) as $i) {
        listLead('contact', ['name' => "Xếp ít {$i}", 'status' => ['new', 'read', 'archived'][$i % 3]]);
    }
    // the first read of a request loads what every later one reuses (the site's zone): not counted
    app(Tenancy::class)->enter(1, $all);
    $few = app(Tenancy::class)->enter(1, $all);
    sortLeads();
    $many = app(Tenancy::class)->enter(1, $all);

    // an order costs what newest first costs, and more leads cost no more statements
    expect($many)->toBe($few)->and($few[2])->toBe($few[0])->and($few[1])->toBe($few[0])->and($few[4])->toBe($few[3])
        ->and(max($few))->toBeLessThanOrEqual(5);
});

it('reads the first page and each further read as one statement in every order', function (string $sort): void {
    sortLeads();

    app(Tenancy::class)->enter(1, function () use ($sort): void {
        $list = sortQuery($sort);
        $cursor = $list->nextCursor('all', null, 7, 7);
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $list->rows('all', null, 7, 300);
        expect($n)->toBe(1);
        $list->rows('all', $cursor, 7, 300);
        expect($n)->toBe(2);
        $list->nextCursor('all', $cursor, 7, 7);
        expect($n)->toBe(3);
    });
})->with(['new', 'old', 'todo']);

it('draws «Sắp xếp» with the three orders and names the one in force', function (): void {
    $manager = leadManager();
    listLead('contact');

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)
            ->assertSeeHtml('data-sort="new"')->assertSee(__('leads.sort_new'))->assertSee(__('leads.sort_old'))->assertSee(__('leads.sort_todo'))
            ->call('setSort', 'todo')->assertSeeHtml('data-sort="todo"')
            ->assertSeeHtml('aria-label="'.e(__('admin.list.sort_named', ['name' => __('leads.sort_todo')])).'"');
    });
});
