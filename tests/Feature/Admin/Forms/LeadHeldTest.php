<?php

use App\Modules\Admin\Livewire\Forms\Inbox;
use App\Modules\Admin\Support\Leads\LeadCsvExport;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\FormFieldTypes;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\LeadSpamReview;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * «Bị giữ lại» on «Khách liên hệ» (board 16): a lead that passed every check but came in past the
 * website's hourly ceiling sits in «Thư rác» with its own chip and band, and «Đưa vào hộp thư»
 * releases it as a new lead. Any status change ends the held state; «Hoàn tác» puts it back exactly.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    Mail::fake();
    $this->freezeSecond();
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 0]); // every counted lead is past it
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** A form of the site; $file: the kind of its one file field, if any. */
function lhForm(int $site = 1, string $key = 'lien-he', ?string $file = null): Form
{
    return app(Tenancy::class)->enter($site, function () use ($key, $file): Form {
        $form = Form::query()->firstOrCreate(['key' => $key], ['name' => ['vi' => 'Liên hệ '.$key], 'status' => 'active']);
        if ($file !== null) {
            FormField::query()->firstOrCreate(['form_id' => $form->id, 'key' => 'tep'], ['type' => FormFieldTypes::FILE, 'label' => ['vi' => 'Tệp'], 'options' => ['accept' => $file], 'sort_order' => 1]);
        }

        return $form->load('fields');
    });
}

/** A lead sent through the form: held (counted past the ceiling), filed by the filter, or a plain one. */
function lhSend(string $name, string $as = 'held', int $site = 1, ?Form $form = null): FormSubmission
{
    $form ??= lhForm($site);

    return app(Tenancy::class)->enter($site, fn () => app(SubmitForm::class)->handle($form, ['name' => $name, 'message' => 'Báo giá'],
        honeypot: $as === 'spam' ? 'bot' : null, ceilingWeight: $as === 'held' ? 1 : 0));
}

function lhMember(string $permission = 'forms.manage'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $permission === 'forms.manage' ? 'admin' : 'editor', array_values(array_unique(['forms.view', $permission]))));

    return $user->fresh() ?? $user;
}

/** @return array{0: string, 1: bool, 2: bool} status, is_spam, is_held as stored */
function lhState(FormSubmission $lead): array
{
    $row = FormSubmission::query()->whereKey($lead->id)->firstOrFail();

    return [$row->status, $row->is_spam, $row->is_held];
}

const LH_HELD = ['spam', true, true];

/** How many «Bị giữ lại» chips a page draws (its help text names the mark too, so the words alone prove nothing). */
function lhHeldChips(string $html): int
{
    // Livewire puts marker comments between the chip's icon and its words
    $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

    return (int) preg_match_all('/rounded-full[^"]*text-warning-text">\s*<[^>]*>(?:(?!<\/span>).)*?'.preg_quote(__('leads.st_held'), '/').'\s*<\/span>/su', $html);
}

/** Today's «Khách liên hệ» number of website 1. */
function lhCounted(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => app(SiteCounters::class)->read([LeadCounts::DAY], subject: app(LeadCounts::class)->today())['values'][LeadCounts::DAY]);
}

it('shows a held lead with its own chip and band in «Thư rác», never as one the filter judged', function (): void {
    $lead = lhSend('Châu Minh Khang');
    $manager = lhMember();

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $page = Livewire::actingAs($manager)->withQueryParams(['status' => 'spam', 'lead' => $lead->ulid])->test(Inbox::class)
            ->assertSeeHtml('data-state="held"')
            ->assertSee(__('leads.held_title'))
            ->assertSee(__('leads.held_files_again'))
            ->assertSee(__('leads.held_release'))
            ->assertDontSee(__('leads.spam_note'))
            ->assertDontSee(__('leads.flagged'));
        // on its row and on the lead being read
        expect(lhHeldChips($page->html()))->toBe(2);
        // the band's button and both ⋮ menus release it into the inbox; none offers «Không phải thư rác»
        preg_match_all('/setStatus\([^,]+, (?:\'|&#0?39;)([a-z]+)/', $page->html(), $calls);
        expect($calls[1])->toBe(['new', 'new', 'new']);
        // in no other group
        Livewire::actingAs($manager)->withQueryParams(['status' => 'all'])->test(Inbox::class)->assertDontSeeHtml('data-lead="'.$lead->ulid.'"');
    });
});

it('asks for the CV again only on a form that takes one, whatever the form is called', function (): void {
    $manager = lhMember();
    $cv = lhSend('Lý Thị Hồng Nhung', form: lhForm(key: 'tuyen-tho', file: 'cv'));
    $drawing = lhSend('Phạm Văn Đạt', form: lhForm(key: 'application', file: 'cad'));

    app(Tenancy::class)->enter(1, function () use ($manager, $cv, $drawing): void {
        Livewire::actingAs($manager)->withQueryParams(['status' => 'spam', 'lead' => $cv->ulid])->test(Inbox::class)
            ->assertSee(__('leads.held_files_cv'))->assertDontSee(__('leads.held_files_again'));
        Livewire::actingAs($manager)->withQueryParams(['status' => 'spam', 'lead' => $drawing->ulid])->test(Inbox::class)
            ->assertSee(__('leads.held_files_again'))->assertDontSee(__('leads.held_files_cv'));
    });
});

it('releases a held lead as a new one counted on the day it was sent, and «Hoàn tác» holds it again', function (): void {
    $lead = lhSend('Châu Minh Khang');
    $manager = lhMember();
    expect(lhCounted())->toBe(0);

    $page = null;
    app(Tenancy::class)->enter(1, function () use ($manager, $lead, &$page): void {
        $page = Livewire::actingAs($manager)->withQueryParams(['status' => 'spam'])->test(Inbox::class)
            ->call('setStatus', $lead->ulid, 'new')->assertSet('toastMsg', __('leads.toast_released'));
        expect(lhState($lead))->toBe(['new', false, false]);
    });
    expect(lhCounted())->toBe(1);

    app(Tenancy::class)->enter(1, function () use ($page, $lead): void {
        $page->call('undoLast')->assertSet('toastMsg', __('leads.toast_undone'));
        expect(lhState($lead))->toBe(LH_HELD);
    });
    expect(lhCounted())->toBe(0);
});

it('ends the held state on any status change, and leaves the filter\'s flag on a lead the filter judged', function (string $to): void {
    $held = lhSend('Châu Minh Khang');
    $spam = lhSend('SEO VIP 2026', 'spam');
    $manager = lhMember();

    app(Tenancy::class)->enter(1, function () use ($manager, $held, $spam, $to): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)->call('setStatus', $held->ulid, $to);
        expect(lhState($held))->toBe([$to, false, false]);
        $page->call('undoLast');
        expect(lhState($held))->toBe(LH_HELD);

        $page->call('setStatus', $spam->ulid, $to);
        expect(lhState($spam))->toBe([$to, true, false]);
        $page->call('undoLast');
        expect(lhState($spam))->toBe(['spam', true, false]);
    });
})->with(['new', 'read', 'archived']);

it('holds nothing after a bulk change, and a lead moved into «Thư rác» by hand reads as plain spam', function (): void {
    $manager = lhMember();
    $lead = lhSend('Châu Minh Khang');

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        $page = Livewire::actingAs($manager)->test(Inbox::class)->call('setStatus', $lead->ulid, 'new')
            ->set('tab', 'new')->call('toggleSelect', [$lead->ulid])->call('bulkSpam')
            ->assertSet('toastMsg', __('leads.bulk_done_spam', ['count' => 1]));
        expect(lhState($lead))->toBe(['spam', false, false]);
        $page->call('undoLast');
        expect(lhState($lead))->toBe(['new', false, false]);

        // a row still marked held outside «Thư rác» loses the mark with the next change
        FormSubmission::query()->whereKey($lead->id)->update(['is_held' => true]);
        $page->call('toggleSelect', [$lead->ulid])->call('bulkDone');
        expect(lhState($lead))->toBe(['archived', false, false]);
    });
});

it('undoes a change only for a lead still in the state the action gave it', function (): void {
    $a = lhMember();
    $b = lhMember();
    $lead = lhSend('Châu Minh Khang');

    app(Tenancy::class)->enter(1, function () use ($a, $b, $lead): void {
        $pageA = Livewire::actingAs($a)->test(Inbox::class)->call('setStatus', $lead->ulid, 'new');
        // a colleague files it as spam, then puts it back: their own undo must not touch a held lead
        $pageB = Livewire::actingAs($b)->test(Inbox::class)->call('setStatus', $lead->ulid, 'spam');
        FormSubmission::query()->whereKey($lead->id)->update(['status' => 'new']);
        Livewire::actingAs($a);
        $pageA->call('undoLast')->assertSet('toastMsg', __('leads.toast_undone'));
        expect(lhState($lead))->toBe(LH_HELD);
        Livewire::actingAs($b);
        $pageB->call('undoLast')->assertSet('toastMsg', __('leads.undo_changed'));
        expect(lhState($lead))->toBe(LH_HELD);

        // released, then opened by a colleague: it stays read
        $page = Livewire::actingAs($a)->test(Inbox::class)->call('setStatus', $lead->ulid, 'new');
        FormSubmission::query()->whereKey($lead->id)->update(['status' => 'read']);
        $page->call('undoLast')->assertSet('toastMsg', __('leads.undo_changed'));
        expect(lhState($lead))->toBe(['read', false, false]);
    });
});

it('keeps the held state through the Trash and back', function (): void {
    $manager = lhMember();
    $lead = lhSend('Châu Minh Khang');

    app(Tenancy::class)->enter(1, function () use ($manager, $lead): void {
        Livewire::actingAs($manager)->test(Inbox::class)->call('moveToTrash', $lead->ulid);
        expect(lhState($lead))->toBe(LH_HELD);
        Livewire::actingAs($manager)->withQueryParams(['status' => 'trash', 'lead' => $lead->ulid])->test(Inbox::class)
            ->assertDontSeeHtml('data-state="held"')->assertDontSee(__('leads.flagged'))
            ->call('restoreLead', $lead->ulid);
        expect(lhState($lead))->toBe(LH_HELD);
    });
});

it('offers the release only to a member who manages leads', function (): void {
    $reader = lhMember('forms.view');
    $lead = lhSend('Châu Minh Khang');

    app(Tenancy::class)->enter(1, function () use ($reader, $lead): void {
        Livewire::actingAs($reader)->withQueryParams(['status' => 'spam', 'lead' => $lead->ulid])->test(Inbox::class)
            ->assertSeeHtml('data-state="held"')
            ->assertDontSeeHtml('setStatus(')
            ->call('setStatus', $lead->ulid, 'new')->assertForbidden();
        expect(lhState($lead))->toBe(LH_HELD);
    });
});

it('counts held leads in the band with both numbers, and marks them «Mới vào»', function (): void {
    $manager = lhMember();
    lhSend('Khách giữ 1');
    $held = lhSend('Khách giữ 2');

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)->assertSee(__('leads.spam_unread_band_held', ['n' => 2, 'held' => 2]));
    });
    lhSend('SEO VIP 2026', 'spam');
    app(Tenancy::class)->enter(1, function () use ($manager, $held): void {
        expect(app(LeadSpamReview::class)->unread($manager->id))->toBe(3);
        Livewire::actingAs($manager)->test(Inbox::class)
            ->assertSee(__('leads.spam_unread_band_both', ['n' => 3, 'held' => 2, 'bot' => 1]))
            ->set('tab', 'spam')->assertSeeHtml('data-fresh')->assertDontSeeHtml('data-state="spam-unread"');
        expect($held->is_held)->toBeTrue();
    });

    // only the newest ones the member has not seen decide which wording shows
    $this->travel(5)->minutes();
    lhSend('Nhận vay nhanh', 'spam');
    app(Tenancy::class)->enter(1, function () use ($manager): void {
        Livewire::actingAs($manager)->test(Inbox::class)->assertSee(__('leads.spam_unread_band', ['n' => 1]));
    });
});

it('says on «Thư rác» how many were held in the last hour, until they are released or the hour passes', function (): void {
    $manager = lhMember();
    $first = lhSend('Khách giữ 1');
    lhSend('Khách giữ 2');
    lhSend('SEO VIP 2026', 'spam');
    lhSend('Khách web khác', site: 2);
    $at = fn (int $n): string => __('leads.held_band', ['n' => $n]);

    app(Tenancy::class)->enter(1, function () use ($manager, $first, $at): void {
        Livewire::actingAs($manager)->test(Inbox::class)->assertDontSeeHtml('data-state="leads-held"');
        Livewire::actingAs($manager)->withQueryParams(['status' => 'spam'])->test(Inbox::class)
            ->assertSee($at(2))->call('setStatus', $first->ulid, 'new')->assertSee($at(1));
    });

    $this->travel(3600)->seconds();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($manager)->withQueryParams(['status' => 'spam'])->test(Inbox::class)->assertSee($at(1)));
    $this->travel(1)->seconds();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($manager)->withQueryParams(['status' => 'spam'])->test(Inbox::class)->assertDontSeeHtml('data-state="leads-held"'));
});

it('asks a member who may only view to have a manager release the held leads, and says when they go', function (): void {
    [$reader, $manager] = [lhMember('forms.view'), lhMember()];
    lhSend('Khách giữ 1');
    $release = __('leads.held_band', ['n' => 1]);
    $ask = __('leads.held_band_view', ['n' => 1, 'days' => LeadRetention::SPAM_DAYS]);
    expect($ask)->toContain((string) LeadRetention::SPAM_DAYS)->not->toContain(':days');

    app(Tenancy::class)->enter(1, function () use ($reader, $manager, $release, $ask): void {
        Livewire::actingAs($reader)->withQueryParams(['status' => 'spam'])->test(Inbox::class)->assertSee($ask)->assertDontSee($release);
        Livewire::actingAs($manager)->withQueryParams(['status' => 'spam'])->test(Inbox::class)->assertSee($release)->assertDontSee($ask);
    });
});

it('reads the held numbers in the statement of the group counts, bounded like the spam count', function (): void {
    $manager = lhMember();
    lhSend('Khách giữ 1');

    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $queries = function (string $tab) use ($manager): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($manager)->withQueryParams(['status' => $tab])->test(Inbox::class);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $log;
        };
        $queries('spam'); // warm the per-request reads
        $held = array_values(array_filter($queries('spam'), fn (string $sql): bool => str_contains($sql, 'is_held') && str_contains($sql, 'AS newest')));
        expect($held)->toHaveCount(1)
            ->and(substr_count($held[0], 'limit '.LeadSpamReview::MOST.') AS newest'))->toBe(2);
    });
});

it('names the held state in the downloaded list', function (): void {
    lhSend('Châu Minh Khang');
    lhSend('SEO VIP 2026', 'spam');
    $out = fopen('php://memory', 'w+b');
    app(LeadCsvExport::class)->write(1, ['tab' => 'spam', 'search' => '', 'forms' => [], 'when' => '', 'from' => '', 'to' => ''], 'vi', $out);
    rewind($out);
    $lines = explode("\r\n", mb_convert_encoding(substr((string) stream_get_contents($out), 2), 'UTF-8', 'UTF-16LE'));

    $line = fn (string $name): string => implode('', array_filter($lines, fn (string $l): bool => str_contains($l, $name)));
    expect($line('Châu Minh Khang'))->toContain("\t".__('leads.st_held'))
        ->and($line('SEO VIP 2026'))->toContain("\t".__('leads.st_spam'));
});

it('keeps an older lead flagged in the inbox as it was shown, with no held mark', function (): void {
    $manager = lhMember();
    $form = lhForm();
    $old = app(Tenancy::class)->enter(1, fn () => $form->submissions()->create(['name' => 'Khách cũ', 'data' => ['name' => 'Khách cũ'], 'status' => 'new', 'is_spam' => true]));

    app(Tenancy::class)->enter(1, function () use ($manager, $old): void {
        expect(lhState($old))->toBe(['new', true, false]);
        $page = Livewire::actingAs($manager)->test(Inbox::class)->assertSee(__('leads.flagged_off'));
        expect(lhHeldChips($page->html()))->toBe(0);
        $page->call('setStatus', $old->ulid, 'archived');
        expect(lhState($old))->toBe(['archived', true, false]);
    });
});

it('adds the mark as a plain column that is false unless a lead is held', function (): void {
    $column = DB::connection('pgsql_admin')->selectOne("select data_type, is_nullable, column_default from information_schema.columns where table_name = 'form_submissions' and column_name = 'is_held'");
    expect((array) $column)->toBe(['data_type' => 'boolean', 'is_nullable' => 'NO', 'column_default' => 'false']);
});
