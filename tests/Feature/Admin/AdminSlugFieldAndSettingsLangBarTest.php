<?php

use App\Modules\Admin\Livewire\Catalog\Editor as ProductEditor;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Admin\Livewire\GeneralSettings;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * One address field in both editors that give content its own address (board 07 «Đường dẫn»): the
 * post/page editor and the product editor draw the same shared slug field, with the whole address
 * visitors open, «Sao chép», «có hiệu lực sau khi đăng» while nothing is published, and the 301
 * notice before and after a published address changes. And the three Settings pages that hold a
 * text per language switch it on the shared language bar.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

function slugBarMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', [
        'entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'catalog.view', 'catalog.manage', 'settings.manage',
    ]));

    return $user->fresh() ?? $user;
}

function slugBarPage(User $by, string $slug, bool $publish = true): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang '.$slug, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
    if ($publish) {
        app(PublishEntry::class)->handle($entry->fresh() ?? $entry, 'vi', $by);
    }

    return $entry->fresh() ?? $entry;
}

function slugBarProduct(string $slug, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now() : null]);
    $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm '.$slug, 'slug' => $slug]);

    return $product->fresh() ?? $product;
}

/** @return array{live: string, saved: string} the slug field's live address and saved slug as drawn */
function slugBarField(string $html): array
{
    preg_match('/<div[^>]*data-slug-field data-live="([^"]*)" data-saved="([^"]*)"/', $html, $m);

    return ['live' => html_entity_decode($m[1] ?? '?', ENT_QUOTES), 'saved' => html_entity_decode($m[2] ?? '?', ENT_QUOTES)];
}

/** The words of the 301 notice before a save, around its two addresses. */
function slugBarTodoWords(): string
{
    return explode("\u{1}", __('entries.ed.slug_301_todo', ['old' => "\u{1}", 'new' => "\u{1}"]))[0];
}

describe('the shared address field', function (): void {
    it('draws the same whole address, «Sao chép» and 301 notice in the post/page editor and the product editor', function (): void {
        $member = slugBarMember();

        app(Tenancy::class)->enter(1, function () use ($member): void {
            $page = slugBarPage($member, 've-chung-toi');
            $product = slugBarProduct('do-ga-han');

            $entryHtml = Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $page->ulid])->html();
            $productEditor = Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid]);
            $productHtml = $productEditor->html();

            $entry = slugBarField($entryHtml);
            $item = slugBarField($productHtml);
            $origin = fn (string $url): string => (string) preg_replace('#^(https://[^/]+).*$#', '$1', $url);

            expect($entry['live'])->toStartWith('https://')->toEndWith('/ve-chung-toi')
                ->and($entry['saved'])->toBe('ve-chung-toi')
                ->and($item['live'])->toBe('https://'.$productEditor->get('liveUrl'))->toEndWith('/do-ga-han')
                ->and($item['saved'])->toBe('do-ga-han')
                ->and($origin($item['live']))->toBe($origin($entry['live']));

            foreach ([[$entryHtml, $entry['live'], 'entry-slug'], [$productHtml, $item['live'], 'catalog-slug']] as [$html, $live, $id]) {
                expect($html)
                    ->toContain('id="'.$id.'-u"')
                    ->toContain('href="'.$live.'" target="_blank" rel="noopener" title="'.e(__('entries.ed.slug_open')).'"')
                    ->toContain('aria-label="'.e(__('entries.ed.slug_copy')).'" x-on:click="copy()"')
                    ->toContain(e(slugBarTodoWords()))
                    ->toContain('x-show="todo"')
                    ->toContain('x-show="moved !== null && ! todo"');
            }
        });
    });

    it('says «có hiệu lực sau khi đăng» while nothing is published, and copies the address it will have', function (): void {
        $member = slugBarMember();

        app(Tenancy::class)->enter(1, function () use ($member): void {
            $page = slugBarPage($member, 'lien-he', publish: false);
            $product = slugBarProduct('mui-khoan', 'draft');

            foreach ([
                Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $page->ulid])->html(),
                Livewire::actingAs($member)->test(ProductEditor::class, ['ulid' => $product->ulid])->html(),
            ] as $html) {
                expect(slugBarField($html)['live'])->toBe('')
                    ->and($html)->toMatch('/<span x-show="live === null"[^>]*>.*?'.preg_quote(e(__('entries.ed.slug_not_live')), '/').'/s')
                    ->and($html)->not->toMatch('/<span x-show="live === null"[^>]*style="display: none"/')
                    ->and($html)->toContain('aria-label="'.e(__('entries.ed.slug_copy')).'"');

                // On a 320px phone at the largest text the label has to wrap instead of squeezing the address to
                // nothing and pushing «Sao chép» past the edge: it may shrink, never forbids a line break.
                preg_match('/<span x-show="live === null" class="([^"]*)"/', $html, $label);
                $classes = explode(' ', $label[1] ?? '');
                expect($label)->not->toBeEmpty()
                    ->and($classes)->not->toContain('shrink-0')
                    ->and($classes)->not->toContain('whitespace-nowrap')
                    ->and($classes)->not->toContain('text-nowrap')
                    ->and($classes)->not->toContain('truncate')
                    ->and($classes)->toContain('min-w-0');
                preg_match('/<span x-show="! open" class="([^"]*)"/', $html, $address);
                expect(explode(' ', $address[1] ?? ''))->toContain('min-w-0');
            }
        });
    });

    it('moves the live address the field watches once a new address is published (the notice after the save)', function (): void {
        $member = slugBarMember();

        app(Tenancy::class)->enter(1, function () use ($member): void {
            $page = slugBarPage($member, 've-chung-toi');
            $c = Livewire::actingAs($member)->test(EntryEditor::class, ['ulid' => $page->ulid]);
            $before = slugBarField($c->html())['live'];

            $c->set('slug', 'gioi-thieu-moi')->call('publish')->assertHasNoErrors();
            $after = slugBarField($c->html());

            expect($after['live'])->toBe(substr($before, 0, -strlen('ve-chung-toi')).'gioi-thieu-moi')
                ->and($after['saved'])->toBe('gioi-thieu-moi');
        });
    });

    it('promises no 301 while the saves go into a pending change, which leaves the live address where it is', function (): void {
        $publisher = slugBarMember();
        // no right to publish: a save on live content goes into its pending change (SaveEntryDraft::holdsBack)
        $writer = User::factory()->create();
        app(Tenancy::class)->enter(1, fn () => grantRole($writer, 'slug-bar-writer', ['entries.view', 'entries.create', 'entries.edit.any']));
        $writer = $writer->fresh() ?? $writer;
        $held = fn (string $html): string => preg_match('/<div[^>]*data-slug-field[^>]*data-held="([01])"/', $html, $m) === 1 ? $m[1] : '?';

        app(Tenancy::class)->enter(1, function () use ($publisher, $writer, $held): void {
            $page = slugBarPage($publisher, 've-chung-toi');

            // a publisher's «Cập nhật» moves the address: the notice before the save is offered
            expect($held(Livewire::actingAs($publisher)->test(EntryEditor::class, ['ulid' => $page->ulid])->html()))->toBe('0');

            $c = Livewire::actingAs($writer)->test(EntryEditor::class, ['ulid' => $page->ulid]);
            $before = slugBarField($c->html())['live'];
            expect($held($c->html()))->toBe('1');

            $c->set('slug', 'gioi-thieu-moi')->call('save')->assertHasNoErrors();
            $after = $c->html();

            expect(slugBarField($after)['live'])->toBe($before)->toEndWith('/ve-chung-toi')
                ->and($held($after))->toBe('1');
        });
    });
});

describe('the Settings pages on the shared language bar', function (): void {
    it('switches the language on the shared bar on each page that keeps a text per language', function (string $page): void {
        $member = slugBarMember();
        DB::connection('pgsql_admin')->table('site_locales')->insert([
            'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(Tenancy::class)->enter(1, function () use ($member, $page): void {
            app(SiteLocale::class)->forget();
            $lw = Livewire::actingAs($member)->test($page);
            $html = $lw->html();

            expect($html)->toContain('data-lang-bar data-current="vi"')
                ->toContain('data-lb-pill="en"')
                ->toMatch('/data-lb-pill="en"[^>]*wire:click="setLang\(/')
                ->not->toMatch('/data-lb-pill="en"[^>]*wire:navigate/');

            $lw->call('setLang', 'en')->assertSet('lang', 'en');
            expect($lw->html())->toContain('data-lang-bar data-current="en"');
        });
    })->with([
        'Thông tin chung' => [GeneralSettings::class],
        'Google & mạng xã hội' => [SeoSettings::class],
        'Nút liên hệ nổi' => [FloatingContactSettings::class],
    ]);

    it('offers «Lưu nháp rồi chuyển» when a version is left with changes', function (): void {
        expect(__('admin.lb.sw_save'))->toBe('Lưu nháp rồi chuyển');
    });
});
