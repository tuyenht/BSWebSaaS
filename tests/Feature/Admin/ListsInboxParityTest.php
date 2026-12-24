<?php

use App\Modules\Admin\Livewire\Catalog\Index as ProductsIndex;
use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Support\Guide\ScreenGuide;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductTrash;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryTrash;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Livewire\Livewire;

/*
 * The shared list pieces as the boards draw them. «Khách liên hệ» (board 16): «Tất cả» without a number,
 * «Mới» always in the row with its number filled while new leads wait, the lead's status as one segmented
 * radio group with steps 44 tall, the search box answering «/», and from 940 the filters folded into the one
 * «Lọc» button beside the lead. A list's Trash tab says when its records go for good (posts and products
 * alike, one strip). A sticky reader sits under the admin top bar. A tab row's line is the strong border.
 * The categories guide tells a member who only sees the tree that its order is not theirs to change.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 1, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

function lipOwner(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    return $user->fresh();
}

function lipLead(string $status = 'new'): FormSubmission
{
    return app(Tenancy::class)->enter(1, function () use ($status): FormSubmission {
        $form = Form::query()->firstOrCreate(['key' => 'contact'], ['name' => ['vi' => 'Liên hệ'], 'status' => 'active']);

        return FormSubmission::query()->create(['form_id' => $form->id, 'data' => ['name' => 'Khách'], 'name' => 'Khách', 'status' => $status]);
    });
}

function lipPage(User $author, string $title): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $author->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'lip-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $entry;
}

/** The path data the shared icon component draws for one icon name. */
function lipIconPath(string $name): string
{
    $html = (string) Blade::render('<x-bs-admin::icon :name="$n" />', ['n' => $name]);
    preg_match('/ d="([^"]+)"/', $html, $m);

    return $m[1] ?? 'none';
}

function lipDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

describe('the leads inbox (board 16)', function (): void {
    it('keeps «Mới» in the row with its number filled, and draws «Tất cả» without a number', function (): void {
        lipLead();
        lipLead();
        lipLead('read');
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        $all = $dom->querySelector('button[data-g="all"]');
        $new = $dom->querySelector('button[data-g="new"]');
        expect($all)->not->toBeNull()
            ->and($all?->querySelector('span[class*="rounded-full"]'))->toBeNull()
            ->and($all?->textContent)->not->toContain('3')
            // pinned: the row's «Khác ▾» never takes it, at 1366 or any width
            ->and($new?->getAttribute('data-pin'))->toBe('1')
            ->and($new?->querySelector('[data-hot]')?->textContent)->toContain('2')
            ->and($new?->querySelector('[data-hot]')?->getAttribute('class'))->toContain('bg-primary text-white');
    });

    it('ends the description with the «Biểu mẫu» link under the board\'s form icon', function (): void {
        lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        $link = $dom->querySelector('a[data-guide="desc-link"]');
        expect(trim((string) $link?->textContent))->toBe(__('form_builder.title'))
            ->and($link?->getAttribute('href'))->toEndWith('/admin/form-builder')
            ->and($link?->innerHTML)->toContain(lipIconPath('ri-survey'));
    });

    it('draws «Mới» with no number and not filled when no lead waits', function (): void {
        lipLead('read');
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        expect($dom->querySelector('button[data-g="new"]')?->getAttribute('data-pin'))->toBe('1')
            ->and($dom->querySelector('button[data-g="new"] [data-hot]'))->toBeNull();
    });

    it('chooses the lead\'s status in one segmented radio group, each step at the shared segment size, one Tab stop', function (): void {
        $lead = lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms/'.$lead->ulid)->assertOk()->getContent());

        $group = $dom->querySelector('[role="radiogroup"][data-lead-status]');
        $radios = $group?->querySelectorAll('[role="radio"]');
        expect($group?->getAttribute('class'))->toContain('seg')
            ->and($group?->getAttribute('aria-labelledby'))->toBe('leads-st-label')
            ->and($group?->getAttribute('x-on:keydown'))->toContain('ArrowRight')
            ->and($radios?->length)->toBe(3);
        $stops = 0;
        foreach ($radios ?? [] as $radio) {
            // the shared `seg` sizes each step (row-control height, 40 / 44 hit area); a height class here would be overridden
            expect($radio->getAttribute('class'))->not->toContain('min-h-');
            $stops += $radio->getAttribute('tabindex') === '0' ? 1 : 0;
        }
        expect($stops)->toBe(1)
            ->and($group?->querySelector('[role="radio"][aria-checked="true"]')?->getAttribute('tabindex'))->toBe('0');
    });

    it('draws the chosen status step through the shared `seg`, which reads a radio\'s aria-checked as it reads aria-pressed', function (): void {
        $lead = lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms/'.$lead->ulid)->assertOk()->getContent());

        foreach ($dom->querySelectorAll('[role="radiogroup"][data-lead-status] [role="radio"]') as $radio) {
            // no chosen look written on the step itself: one shared look for every segmented choice
            expect($radio->getAttribute('class'))->not->toContain('aria-checked:');
        }
        $css = (string) file_get_contents(resource_path('css/app.css'));
        expect(preg_match('/@utility seg \{(.*?)\n\}/s', $css, $m))->toBe(1)
            ->and($m[1] ?? '')->toContain("& > button:is([aria-pressed='true'], [aria-checked='true']) {");
    });

    it('keeps search and «Lọc» on one row in the narrow column beside the lead, «Chọn tất cả» under them', function (): void {
        lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        $pick = $dom->querySelector('[data-lead-pick-all]');
        expect($pick?->querySelector('[role="checkbox"], input[type="checkbox"], button'))->not->toBeNull()
            // from 940 of the screen (the list beside the lead) it goes last and takes a row of its own
            ->and($pick?->getAttribute('class'))->toBe('min-w-0 @min-[58.75rem]/kl:order-last @min-[58.75rem]/kl:basis-full')
            ->and($pick?->parentElement?->querySelector('[data-guide="search"]'))->not->toBeNull()
            ->and($pick?->parentElement?->querySelector('[data-guide="filter-button"] > button[data-lf]'))->not->toBeNull();
    });

    it('answers «/» in the search box and shows the key beside it', function (): void {
        lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        $search = $dom->querySelector('[data-guide="search"]');
        $label = $search?->closest('label') ?? $search?->parentElement?->closest('label');
        expect($dom->querySelector('input[aria-keyshortcuts="/"]'))->not->toBeNull()
            ->and($dom->querySelector('kbd[data-kbd]')?->textContent)->toBe('/')
            ->and($dom->querySelector('kbd[data-kbd]')?->getAttribute('aria-hidden'))->toBe('true')
            ->and($label?->getAttribute('x-on:keydown.slash.window'))->toContain("querySelector('input').focus()")
            // never while typing in another field or with a dialog open
            ->and($label?->getAttribute('x-on:keydown.slash.window'))->toContain('input, textarea, select')
            // nor with Ctrl, Cmd or Alt held: those keys belong to the browser and the screen reader
            ->and($label?->getAttribute('x-on:keydown.slash.window'))->toStartWith('if ($event.ctrlKey || $event.metaKey || $event.altKey) { return; }')
            // any open dialog stops it, not only the first one in the page (the leads screen's hidden filter sheet comes first)
            ->and($label?->getAttribute('x-on:keydown.slash.window'))->toContain("[...document.querySelectorAll('[aria-modal=true]')].some((d) => d.getClientRects().length > 0)")
            ->and($label?->getAttribute('x-on:keydown.slash.window'))->not->toContain("document.querySelector('[aria-modal=true]')");
    });

    it('folds the filters into the one «Lọc» button from 940 of the screen, opening as a panel under it at every width', function (): void {
        lipLead();
        $dom = lipDom((string) $this->actingAs(lipOwner())->get('http://a.test/admin/forms')->assertOk()->getContent());

        $one = $dom->querySelector('[data-guide="filter-button"]:has(> button[data-lf])');
        expect($one?->getAttribute('class'))->toBe('relative shrink-0 min-[900px]:hidden @min-[58.75rem]/kl:block');
        foreach ($dom->querySelectorAll('[data-guide="filter-button"]:not(:has(> button[data-lf]))') as $section) {
            expect($section->getAttribute('class'))->toContain('@min-[58.75rem]/kl:hidden');
        }
        $panel = $one?->querySelector('[role="dialog"]');
        // the board draws the panel under the button at every width, phones included (never the sheet from the bottom)
        expect(explode(' ', (string) $panel?->getAttribute('class')))->toContain('absolute', 'top-full')->not->toContain('fixed')
            ->and($panel?->getAttribute(':aria-modal'))->toBe("wide ? 'false' : 'true'");
    });
});

it('keeps the posts list\'s one filter button to a narrow list, its panel a sheet there and under the button on a wide screen', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        lipPage($user, 'Còn đây');
        $dom = lipDom(Livewire::actingAs($user->fresh())->test(EntriesIndex::class)->html());

        expect($dom->querySelector('[data-guide="filter-button"]:has(> button[data-lf])')?->getAttribute('class'))->toBe('relative shrink-0 @min-[40rem]/lt:hidden')
            ->and(explode(' ', (string) $dom->querySelector('[data-guide="filter-button"] [role="dialog"]')?->getAttribute('class')))
            ->toContain('fixed', 'min-[900px]:absolute')->not->toContain('absolute');
    });
});

describe('the Trash strip', function (): void {
    it('says on the posts and pages Trash when its records go for good', function (): void {
        $user = User::factory()->create();
        app(Tenancy::class)->enter(1, function () use ($user): void {
            grantRole($user, 'editor', ['entries.view', 'entries.delete.any']);
            lipPage($user, 'Còn đây');
            lipPage($user, 'Đã bỏ')->delete();
            $note = __('entries.trash_note', ['days' => Number::format(EntryTrash::days(), locale: 'vi')]);

            $trash = Livewire::actingAs($user->fresh())->test(EntriesIndex::class)->set('tab', 'trash')->html();
            $live = Livewire::actingAs($user->fresh())->test(EntriesIndex::class)->html();

            expect($trash)->toContain('data-trash-note')->toContain(e($note))
                ->and($live)->not->toContain('data-trash-note');
        });
    });

    it('says the same on the products Trash, through the one strip', function (): void {
        $manager = User::factory()->create();
        app(Tenancy::class)->enter(1, function () use ($manager): void {
            grantRole($manager, 'cat-manager', ['catalog.view', 'catalog.manage']);
            $product = Product::query()->create(['status' => 'draft']);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Đã bỏ', 'slug' => 'da-bo']);
            $product->delete();

            $html = Livewire::actingAs($manager->fresh())->test(ProductsIndex::class)->set('tab', 'trash')->html();
            $strip = lipDom($html)->querySelector('[data-trash-note]');

            expect($strip?->getAttribute('class'))->toContain('list-note')
                ->and($strip?->textContent)->toContain(__('catalog.trash_auto_note', ['days' => ProductTrash::DAYS]));
        });
    });
});

it('words the order step as locked for a member who only sees the categories', function (string $screen): void {
    $owner = lipOwner();
    $viewer = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'viewer', ['entries.view']));
    $viewer = $viewer->fresh();
    $order = fn (array $g): array => collect($g['parts'][0]['steps'])->keyBy('id')->all()['order'];

    [$mine, $theirs] = app(Tenancy::class)->enter(1, fn (): array => [
        ScreenGuide::for($screen, $owner, 'X')->toArray($owner, 1),
        ScreenGuide::for($screen, $viewer, 'X')->toArray($viewer, 1),
    ]);

    expect($order($mine)['v'][0]['text'])->toBe(__('guide.cats.order'))
        ->and($order($theirs)['v'][0]['text'])->toBe(__('guide.cats.order_off'));
})->with(['cats', 'catalog_cats']);

it('takes the review inbox\'s keys while the focus is on the page around it, and leaves them to any other control', function (): void {
    $src = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/entries/review-inbox.blade.php'));

    expect($src)->toContain('if (t && ! t.contains($root) && ! $root.contains(t)) { return }');
});

it('places a sticky reader under the admin top bar and a support session\'s bar above it', function (string $view, string $at): void {
    $src = (string) file_get_contents(base_path("app/Modules/Admin/resources/views/livewire/{$view}.blade.php"));

    expect($src)->toContain($at.':sticky '.$at.':top-[calc(var(--topbar-height)+var(--support-bar-h,0px)+1rem)]')
        ->not->toContain('top-[calc(var(--topbar-height)+1rem)]')
        ->not->toContain(':top-4')
        ->not->toContain('100dvh-var(--topbar-height)-2rem');
})->with([['entries/review-inbox', 'lg'], ['forms/editor', 'lg'], ['forms/inbox', '@min-[58.75rem]/kl']]);

it('draws a tab row\'s line in the strong border', function (): void {
    $tabs = (string) $this->blade('<x-bs-admin::tabs :tabs="[\'a\' => \'A\', \'b\' => \'B\']" />');
    $kind = (string) $this->blade('<x-bs-admin::kind-tabs :tabs="[[\'key\' => \'a\', \'label\' => \'A\'], [\'key\' => \'b\', \'label\' => \'B\']]" active="a" model="k" label="L" panel="p" />');

    $count = (string) $this->blade('<x-bs-admin::count-tabs :tabs="[[\'key\' => \'a\', \'label\' => \'A\', \'count\' => 2]]" active="a" model="k" label="L" panel="p" />');

    expect(lipDom($tabs)->querySelector('[role="tablist"]')?->getAttribute('class'))->toContain('border-border-strong')
        ->and(lipDom($kind)->querySelector('[role="tablist"]')?->getAttribute('class'))->toContain('border-border-strong')
        // the count tabs' line is drawn by app.css tab-rows in --color-border: the row reads it as the strong one
        ->and(lipDom($count)->querySelector('[role="tablist"]')?->getAttribute('class'))->toContain('[--color-border:var(--color-border-strong)]');
});

it('borders the ⋮ of a tree row whose buttons are bordered, and shows the block library\'s pencil alone in the table', function (): void {
    $row = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/components/tree/row.blade.php'));
    $library = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/blocks/library.blade.php'));

    expect($row)->toContain('[&:has(>.border-border-input)_.list-more>button]:border [&:has(>.border-border-input)_.list-more>button]:border-border-input')
        ->and(substr_count($row, 'class="tree-c tree-c-act {{ $moreEdge }}"'))->toBe(2)
        ->and($library)->toContain('<span class="@min-[48rem]/list:hidden">{{ __(\'blocks.edit\') }}</span>');
});

it('keeps no «back» words of the no-permission cards that nothing shows (the shared card says admin.state.back)', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        $keys = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (['admin.members.noperm_back', 'leads.noperm_back', 'catalog.noperm_back'] as $gone) {
            expect(array_key_exists($gone, $keys))->toBeFalse();
        }
        expect(array_key_exists('admin.state.back', $keys))->toBeTrue();
    }
});
