<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\SeoSettings;
use App\Modules\Admin\Livewire\Settings\AiVoice;
use App\Modules\Admin\Livewire\Settings\Permalinks as PermalinkSettings;
use App\Modules\Admin\Livewire\Settings\Redirects as RedirectSettings;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\Settings\SetBrandImages;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\AiCrawlerCheck;
use Dom\HTMLDocument;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

/** «Dữ liệu & Phục hồi» of website 1 in the states of its action row, each to its file; no export stays. */
function renderDataExportPreview(string $dir, User $owner): void
{
    $rows = fn (): Builder => DB::connection('pgsql_admin')->table('site_exports')->where('site_id', 1);
    $ready = ['finished_at' => now(), 'expires_at' => now()->addDay(), 'storage_key' => 'exports/preview', 'bytes' => 2048];
    $file = static fn (int $pictures): array => ['bytes' => 521_000_000, 'pictures' => $pictures];
    $counts = static fn (int $done, int $unread = 0): array => ['pictures' => $done, 'pictures_total' => 3860, 'pictures_unread' => $unread];
    // the name of each picture => the state it shows and what its row holds
    foreach (['none' => ['none', []], 'queued' => ['queued', []], 'running' => ['running', ['started_at' => now()]],
        'running-files' => ['running', ['scope' => 'site', 'started_at' => now(), 'files' => [$file(620), $file(620)], 'counts' => $counts(1240)]],
        'ready' => ['ready', $ready],
        'ready-files' => ['ready', [...$ready, 'scope' => 'site', 'files' => [$file(900), $file(1200), $file(1200), $file(560)], 'counts' => $counts(3860)]],
        'ready-left-out' => ['ready', [...$ready, 'scope' => 'media', 'files' => [$file(3857)], 'counts' => $counts(3857, 3)]],
        'failed' => ['failed', ['finished_at' => now(), 'error_code' => 'size']],
        'library-failed' => ['failed', ['scope' => 'media', 'finished_at' => now(), 'error_code' => 'time']],
        'expired' => ['expired', ['day' => now()->subDays(3)->toDateString(), 'requested_at' => now()->subDays(3), 'expires_at' => now()->subDays(2)]]] as $name => [$state, $with]) {
        $rows()->delete();
        if ($name !== 'none') {
            app(Tenancy::class)->enter(1, fn () => SiteExport::query()->create(['scope' => 'content', 'format' => 'archive', 'status' => $state, 'locale' => 'vi',
                'day' => now()->toDateString(), 'requested_at' => now(), ...$with]));
        }
        test()->flushSession();
        $html = (string) test()->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/backup')->assertOk()->getContent();
        expect($html)->toContain('data-export-state="'.$state.'"');
        file_put_contents($dir.'/settings-backup'.($name === 'none' ? '' : '-'.$name).'.html', $html);
    }
    $rows()->delete();
}

/** «Văn phong thương hiệu» of website 1 in its states, each to its file; its posts, its row and the switch go back as they were. */
function renderBrandVoicePreview(string $dir, User $owner): void
{
    $had = [];
    foreach (['ai.providers.anthropic.key', 'bs-ai.write_post.enabled', 'bs-ai.learn_voice.enabled'] as $key) {
        $had[$key] = config($key);
    }
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true, 'bs-ai.learn_voice.enabled' => true]);
    $features = DB::connection('pgsql_admin')->table('site_features');
    $feature = (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->value('value');
    (clone $features)->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
    cache()->flush();
    $made = [];
    $post = function (string $title, int $words, string $status = 'published') use (&$made): string {
        return app(Tenancy::class)->enter(1, function () use ($title, $words, $status, &$made): string {
            $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => now()->subDays(count($made) + 1), 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'van-phong-mau-'.(count($made) + 1), 'status' => 'published',
                'body' => ['blocks' => [['type' => 'richtext', 'props' => ['paragraphs' => [trim(str_repeat('chữ ', $words))]]]]]]);
            $made[] = $entry->id;

            return $entry->ulid;
        });
    };
    $three = [$post('5 dấu hiệu nước nhà bạn nhiễm phèn', 1240), $post('Câu chuyện khách hàng — quán cà phê Đo Đo', 860), $post('Hướng dẫn thay lõi lọc tại nhà', 1050)];
    $off = $post('Bảng giá lắp đặt cũ', 700, 'draft');
    $post('Thông báo lịch nghỉ Tết Dương lịch', 180);
    $row = ['on' => true, 'notes' => ['Xưng «chúng tôi», gọi khách là «anh/chị».', 'Câu ngắn, mỗi đoạn một ý; có ví dụ thật của công ty.', 'Không dùng «tốt nhất», «hàng đầu».'], 'from' => $three,
        'made_at' => null, 'made_by' => null, 'learned' => ['at' => now()->toIso8601String(), 'posts' => 3, 'manner' => [VoiceManner::ListsOften->value]]];
    $states = [
        '' => $row,
        '-none' => null,
        '-learning' => [...$row, 'run' => ['id' => (string) Str::ulid(), 'state' => 'learning', 'at' => now()->toIso8601String(), 'by' => $owner->id, 'posts' => $three]],
        '-gone' => [...$row, 'from' => [$three[0], $off, $three[1], (string) Str::ulid()]],
        '-picker' => $row,
    ];
    foreach ($states as $name => $value) {
        app(Tenancy::class)->enter(1, function () use ($value): void {
            SiteSetting::query()->where('group_name', 'ai')->where('key', 'voice')->delete();
            if ($value !== null) {
                SiteSetting::query()->create(['group_name' => 'ai', 'key' => 'voice', 'value' => $value]);
            }
        });
        test()->flushSession();
        $html = (string) test()->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/ai-voice')->assertOk()->getContent();
        expect($html)->toContain('data-ai-voice', $value === null ? 'id="sv-start"' : 'id="sv-relearn"');
        if ($name === '-picker') {
            // the list comes with a request of the browser: a still picture gets its rows here
            $list = app(Tenancy::class)->enter(1, function () use ($owner): array {
                test()->actingAs($owner);

                return Livewire::test(AiVoice::class)->instance()->posts();
            });
            $start = "pk: false, mode: 'load', q: '', list: [], sel: []";
            expect($html)->toContain($start);
            $html = str_replace($start, "pk: true, mode: 'list', q: '', list: ".e(json_encode($list['posts'])).', sel: '.e(json_encode($three)), $html);
        }
        file_put_contents($dir.'/settings-ai-voice'.$name.'.html', $html);
    }
    app(Tenancy::class)->enter(1, function () use ($made): void {
        SiteSetting::query()->where('group_name', 'ai')->where('key', 'voice')->delete();
        Entry::withTrashed()->whereIn('id', $made)->get()->each->forceDelete();
    });
    $feature === null
        ? (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->delete()
        : (clone $features)->where(['site_id' => 1, 'feature_key' => 'ai.write_post'])->update(['value' => $feature]);
    config($had);
    cache()->flush();
}

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // "Chuyển hướng": rows the system made and rows added by hand, a temporary one, a loop pair and a
    // long address; the add dialog open with a field error; and the Trash with one row.
    app(Tenancy::class)->enter(1, function (): void {
        $page = Entry::query()->where('type', 'page')->firstOrFail();
        foreach ([
            ['/san-pham/do-ga-phay-cnc-5-truc-cho-chi-tiet-hang-khong-va-y-te', '/san-pham/do-ga-cnc-5-truc', 301, 'manual', null],
            ['/tin-tuc/khai-truong-xuong-moi', '/tin-tuc/xuong-moi-tai-phu-nghia', 301, 'auto', $page->id],
            ['/khuyen-mai-tet', '/bang-gia', 302, 'manual', null],
            ['/vong-a', '/vong-b', 301, 'manual', null],
            ['/vong-b', '/vong-a', 301, 'manual', null],
            // another website's address, with the website's switch off: listed with its host, marked not running
            ['/doi-tac', 'https://doitac.example/gioi-thieu', 302, 'manual', null],
        ] as [$from, $to, $code, $source, $entryId]) {
            Redirect::query()->create(['locale' => 'vi', 'from_path' => $from, 'to_path' => $to, 'status_code' => $code, 'source' => $source, 'entry_id' => $entryId]);
        }
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/trang-cu-da-xoa', 'to_path' => '/lien-he', 'status_code' => 301, 'source' => 'manual'])->delete();
    });
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/redirects')->assertOk()->getContent();
    expect($page)->toContain('/khuyen-mai-tet', 'Chuyển tạm', 'Đi tới website khác: doitac.example');
    file_put_contents($dir.'/redirects.html', $page);
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(RedirectSettings::class)
        ->call('openAdd')->set('edFrom', '/gioi-thieu-cu')->set('edTo', 'https://trang-khac.example/x')->assertHasErrors(['edTo'])->html());
    file_put_contents($dir.'/redirects-add.html', str_replace('</body>', $open.'</body>', $page));
    $this->flushSession();
    $trash = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/redirects?tab=trash')->assertOk()->getContent();
    expect($trash)->toContain('/trang-cu-da-xoa');
    file_put_contents($dir.'/redirects-trash.html', $trash);

    // "Đường dẫn": the cards as stored; a drafted change with its preview of the addresses that move;
    // a change still being applied (read-only cards, the notice that refreshes itself); and the
    // addresses a finished run could not move, each with what to do, «Thử lại» and «Đã hiểu».
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($page)->toContain('Khuyên dùng', 'Phẳng');
    file_put_contents($dir.'/permalinks.html', $page);
    $draft = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(PermalinkSettings::class)
        ->set('draft.pages.pattern', 'base')->set('draft.pages.base', 'trang-moi')->html());
    expect($draft)->toContain('/trang-moi/lien-he');
    file_put_contents($dir.'/permalinks-change.html', str_replace('</body>', $draft.'</body>', $page));
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->stage(['pages' => ['pattern' => 'base', 'base' => 'trang']], now()->utc()->toIso8601String()));
    $this->flushSession();
    $pending = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($pending)->toContain('Đang đổi đường dẫn');
    file_put_contents($dir.'/permalinks-pending.html', $pending);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'permalinks')->delete());
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->saveRun([
        'phase' => PermalinkConfig::RUN_DONE, 'sections' => ['pages'], 'kind' => 1, 'after' => 0, 'beat' => now()->utc()->toIso8601String(), 'failed' => 1,
        'failures' => [['section' => 'pages', 'type' => 'page', 'title' => 'Chính sách bảo hành và đổi trả sản phẩm', 'locale' => 'vi', 'old' => '/chinh-sach-bao-hanh-va-doi-tra-san-pham', 'new' => '/trang/chinh-sach-bao-hanh-va-doi-tra-san-pham', 'reason' => 'too_long']],
    ]));
    $this->flushSession();
    $failedRun = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/permalinks')->assertOk()->getContent();
    expect($failedRun)->toContain('1 địa chỉ chưa đổi được', 'Đã hiểu');
    file_put_contents($dir.'/permalinks-failed.html', $failedRun);
    app(Tenancy::class)->enter(1, fn () => app(PermalinkConfig::class)->saveRun(null));
    app(PermalinkConfig::class)->flush();

    // "Thông tin chung" filled from the older brand setting, as a site has it before its first save
    // (long names, so a clipped label or a sideways scroll shows up).
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => [
        'name' => 'Công ty Demo', 'legal_name' => 'Công ty Trách nhiệm Hữu hạn Cơ khí Chính xác Demo Việt Nam',
        'address' => 'Lô CN-07, Khu công nghiệp Phú Nghĩa, Chương Mỹ, Hà Nội', 'phone' => '0912 345 678',
        'email' => 'lienhe@congtydemo.vn', 'tax_id' => '0109876543', 'license' => '0109876543',
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/general')->assertOk()->getContent();
    expect($html)->toContain('Tên pháp lý đầy đủ (theo giấy phép)', 'wire:model.live.blur="form.legalName"');   // the values ride in the Livewire snapshot
    file_put_contents($dir.'/general.html', $html);

    // "Sản phẩm" as a site that presents its products and as one that sells them (the fields differ); the
    // mode goes back afterwards, the screens below read it.
    foreach (['brochure' => 'settings-catalog', 'commerce' => 'settings-catalog-selling'] as $mode => $screen) {
        $before = app(Tenancy::class)->enter(1, function () use ($mode): ?array {
            $row = SiteSetting::query()->where('group_name', 'catalog')->where('key', 'mode')->first();
            SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => $mode]]);

            return $row?->value;
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/catalog')->assertOk()->getContent();
        expect($html)->toContain(__('catalog.contact_label_label'), __($mode === 'commerce' ? 'catalog.out_of_stock_label' : 'catalog.reference_price_label'));
        file_put_contents($dir.'/'.$screen.'.html', $html);
        app(Tenancy::class)->enter(1, function () use ($before): void {
            $row = SiteSetting::query()->where('group_name', 'catalog')->where('key', 'mode')->firstOrFail();
            $before === null ? $row->delete() : $row->update(['value' => $before]);
        });
    }

    renderBrandVoicePreview($dir, $owner);
    renderDataExportPreview($dir, $owner);

    // "Google & mạng xã hội" with long default texts and a custom robots.txt (the Google
    // preview shows where it cuts), and again with the "hide from Google" question open.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => [
        'titles' => ['vi' => 'Công ty Demo — gia công cơ khí chính xác CNC 5 trục cho ngành ô tô, điện tử và khuôn mẫu'],
        'descriptions' => ['vi' => 'Gia công CNC 5 trục, tiện, phay, mài chính xác đến 0,005 mm cho khách hàng trong nước và xuất khẩu sang Nhật Bản, Hàn Quốc, châu Âu. Giao hàng đúng hẹn, báo giá trong 24 giờ.'],
        'template' => '%tieu-de% | %ten-website%', 'robots' => "User-agent: *\nDisallow: /gio-hang\nDisallow: /tim-kiem",
    ]]));
    // Its AI bot card reads a kept check: no request leaves the machine (the site answers through
    // Http::fake, the check is queued nowhere). This text blocks some pages for every bot, so the
    // card says so and the note under robots.txt names them.
    Queue::fake();
    app()->instance(SafeHttp::class, new SafeHttp(static fn (string $host): array => ['93.184.216.34']));
    $served = "User-agent: *\nDisallow:";
    Http::fake(static function (Request $request) use (&$served) {
        return str_ends_with($request->url(), '/robots.txt') ? Http::response($served, 200) : Http::response('<!doctype html><title>Trang chủ</title>', 200);
    });
    app(AiCrawlerCheck::class)->run(1);
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/seo')->assertOk()->getContent();
    expect($page)->toContain('wire:model.live.blur="form.template"', 'data-template-insert', 'data-share-change', 'bsSeoFields(', 'data-ai-check', 'data-robots-note');
    file_put_contents($dir.'/seo.html', $page);
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(SeoSettings::class)
        ->call('toggleIndexable')->assertSet('confirmHide', true)->html());
    expect($open)->toContain('role="alertdialog"', 'Google sẽ gỡ website');
    file_put_contents($dir.'/seo-hide.html', str_replace('</body>', $open.'</body>', $page));

    // The card in its other states, the robots.txt text cleared: all clear; a check under way; and
    // a service in front adding a block, just checked (the button waits for the minute).
    app(Tenancy::class)->enter(1, function (): void {
        $seo = SiteSetting::query()->where('group_name', 'seo')->where('key', 'config')->firstOrFail();
        $seo->update(['value' => ['robots' => ''] + (array) $seo->value]);
    });
    $aiShot = function (string $name, string $expect) use ($owner, $dir): void {
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/seo')->assertOk()->getContent();
        expect($html)->toContain($expect)->not->toContain('data-robots-note');
        file_put_contents($dir.'/'.$name.'.html', $html);
    };
    $aiShot('seo-ai-ok', 'data-tone="done"');
    app(AiCrawlerCheck::class)->markRunning(1);
    $aiShot('seo-ai-busy', 'data-tone="wait"');
    app(AiCrawlerCheck::class)->clearRunning(1);
    $served = "User-agent: *\nDisallow:\n\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: ClaudeBot\nDisallow: /";
    app(AiCrawlerCheck::class)->run(1);
    RateLimiter::hit('seo-ai-check:1', 60);
    $aiShot('seo-ai-warn', 'Mỗi phút chỉ kiểm được 1 lần.');

    // The share image slot holding a picture from the library, its long file name wrapped, never clipped.
    $shareHash = hash('sha256', random_bytes(16));
    $share = app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => 'anh-chia-se', 'hash' => $shareHash,
        'original_filename' => 'anh-chia-se-facebook-zalo-nha-xuong-gia-cong-co-khi-chinh-xac-phu-nghia-2026.jpg',
        'storage_key' => 's/library/anh-chia-se-'.substr($shareHash, 0, 12).'.jpg',
        'mime' => 'image/jpeg', 'size' => 182_000, 'width' => 1200, 'height' => 630,
    ]));
    app(Tenancy::class)->enter(1, fn () => app(SetBrandImages::class)->handle(['og_image' => $share->storage_key]));
    $aiShot('seo-image', 'aria-label="Gỡ ảnh"');

    // «Đưa website lên Google» with its four tasks: for these two shots the website has its own
    // primary domain (the platform address is never on Google) and a Google code; first one main task
    // done, then all three (with «Ẩn danh sách này»). Everything is put back afterwards.
    $ggDb = DB::connection('pgsql_admin');
    $ggPrimary = $ggDb->table('domains')->where('site_id', 1)->where('is_primary', true)->pluck('id')->all();
    $ggDb->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    $ggDomain = $ggDb->table('domains')->insertGetId(['site_id' => 1, 'hostname' => 'congtydemo-google.vn', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $ggCodes = app(Tenancy::class)->enter(1, fn (): mixed => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'verification')->first()?->value);
    $ggSet = fn (string $group, string $key, array $value) => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]));
    $ggSet('storefront', 'verification', ['google' => ['on' => true, 'token' => str_repeat('a', 24)]]);
    $aiShot('seo-gg', 'data-google-step="s" data-done="false"');
    $ggSet('seo', 'google_steps', ['marks' => ['s' => true, 'g' => true], 'hidden' => false]);
    $aiShot('seo-gg-done', 'Ẩn danh sách này');
    app(Tenancy::class)->enter(1, function () use ($ggCodes): void {
        SiteSetting::query()->where('group_name', 'seo')->where('key', 'google_steps')->delete();
        $codes = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'verification')->first();
        if (is_array($ggCodes)) {
            $codes?->update(['value' => $ggCodes]);
        } else {
            $codes?->delete();
        }
    });
    $ggDb->table('domains')->where('id', $ggDomain)->delete();
    $ggDb->table('domains')->whereIn('id', $ggPrimary)->update(['is_primary' => true]);

    // "Giao diện website": a logo from the library with a long file name (wrapped, never clipped),
    // the dark logo and the favicon still empty, and the row saying who saved last.
    $logoHash = hash('sha256', random_bytes(16));
    $logo = app(Tenancy::class)->enter(1, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => 'logo-cong-ty', 'hash' => $logoHash,
        'original_filename' => 'logo-cong-ty-co-khi-chinh-xac-demo-viet-nam-ban-ngang-nen-trong-suot-2026.png',
        'storage_key' => 's/library/logo-cong-ty-'.substr($logoHash, 0, 12).'.png',
        'mime' => 'image/png', 'size' => 24_000, 'width' => 640, 'height' => 160,
    ]));
    $this->actingAs($owner);
    app(Tenancy::class)->enter(1, fn () => app(SetBrandImages::class)->handle(['logo' => $logo->storage_key]));
    // A header setting, so the phone menu card is drawn too (tone dark, brand accent: the swatch shows).
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['drawer_tone' => 'dark', 'drawer_accent' => 'brand']]));
    // The notice bar switched on, so its text field is drawn too.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ 2/9: nhận yêu cầu báo giá, trả lời từ ngày 3/9.']]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/appearance')->assertOk()->getContent();
    expect($html)->toContain('data-look-slot="logo"', 'data-set-stamp', 'data-look-share', 'Cập nhật lần cuối', 'Màu nhấn của menu', 'data-look-search', 'Có tìm kiếm');
    file_put_contents($dir.'/appearance.html', $html);

    // "Ngôn ngữ website": Vietnamese the default, English public, Japanese written but hidden (its
    // sub-line names the /ja/ address), the rest off; then the question before changing the default.
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['enabled' => true, 'is_public' => false, 'is_default' => false]));
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/languages')->assertOk()->getContent();
    expect($page)->toContain('data-lng-row="vi"', 'data-lng-row="ja"', 'role="switch"', 'Chỉ soạn nội bộ');
    file_put_contents($dir.'/langs.html', $page);
    $ask = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(LanguageSettings::class)
        ->call('chooseDefault', 'en')->assertSet('asking', true)->html());
    expect($ask)->toContain('role="alertdialog"', 'Đổi ngôn ngữ mặc định sang English?');
    file_put_contents($dir.'/langs-ask.html', str_replace('</body>', $ask.'</body>', $page));

    // The post editor with its short description and Google title and description filled, long
    // enough that the meters show their bands and the Google preview shows where it cuts the text; a
    // featured image with its «Mô tả ảnh» under it.
    $post = app(Tenancy::class)->enter(1, function () use ($owner, $logo): Entry {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $owner->id, 'cover_media_id' => $logo->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Khánh thành nhà xưởng gia công cơ khí chính xác mới tại Khu công nghiệp Phú Nghĩa', 'slug' => 'khanh-thanh-nha-xuong', 'status' => 'draft',
            'excerpt' => 'Nhà xưởng mới rộng 5.000 m² với dây chuyền CNC 5 trục giúp rút ngắn thời gian giao hàng còn một nửa cho khách hàng trong nước và xuất khẩu.',
            'seo_title' => 'Khánh thành nhà xưởng cơ khí chính xác mới tại Phú Nghĩa, Hà Nội năm 2026',
            'seo_description' => 'Nhà xưởng mới rộng 5.000 m² với dây chuyền CNC 5 trục, rút ngắn thời gian giao hàng còn một nửa cho khách hàng trong nước và xuất khẩu sang Nhật Bản, Hàn Quốc.',
            'cover_alt' => 'Thợ đứng máy phay CNC 5 trục trong nhà xưởng mới',
            'body' => ['blocks' => []]]);
        // «Thẻ» (board 07): two tags, so «Thêm tùy chọn» opens on its cards
        app(EntryTags::class)->assign($entry, 'vi', ['Máy phay 5 trục', 'CNC']);

        return $entry;
    });
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$post->ulid.'/edit')->assertOk()->getContent();
    expect($html)->toContain('data-seo-fields', 'wire:model="excerpt"', 'id="entry-cover-alt"', 'data-post-tags', 'Bỏ thẻ CNC');
    file_put_contents($dir.'/post-editor.html', $html);
    // The language bar (board 07) on the English version: written in part (title, link and short
    // description), Japanese not written yet (switched on above: the test's app keeps the site's
    // languages read before that), Vietnamese the source.
    app(Tenancy::class)->enter(1, fn () => app(App\Modules\Tenancy\Context\SiteLocale::class)->forget());
    app(Tenancy::class)->enter(1, fn () => $post->translations()->create(['locale' => 'en', 'title' => 'New precision machining plant opens in Phu Nghia Industrial Park',
        'slug' => 'new-precision-plant', 'status' => 'draft', 'excerpt' => 'A 5,000 m² plant with 5-axis CNC lines halves delivery times.', 'body' => ['blocks' => []]]));
    $en = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$post->ulid.'/edit?locale=en')->assertOk()->getContent();
    file_put_contents($dir.'/post-editor-en.html', $en);
    expect($html)->toContain('data-lang-bar', 'data-lb-pill="en"')
        ->and($en)->toContain('data-lang-bar', 'data-current="en"', 'data-lb-pill="ja" data-k="empty"', 'data-lb-pill="en" data-k="partial"');
    // «Ảnh đại diện» (board 07): «Đổi ảnh» opens the shared «Chọn ảnh» dialog for one picture, and
    // «Bỏ ảnh» says «Đã gỡ ảnh đại diện» with «Hoàn tác».
    expect($html)->toContain('aria-controls="entry-cover-where"', e(__('entries.ed.cover_change')));
    $coverPick = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $post->ulid])
        ->call('openCoverPicker')->assertSet('imagePickerMode', 'single')->html());
    expect($coverPick)->toContain('role="dialog"', e(__('media.picker_note_cover')));
    file_put_contents($dir.'/post-editor-cover-picker.html', str_replace('</body>', $coverPick.'</body>', $html));
    // «Chụp ảnh» (board 13): one camera state shows at a time and the rest carry `hidden`, which axe
    // skips; the dump shows every state, the failed-send line and the taken photos at once.
    $camera = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $post->ulid])
        ->call('openCoverPicker')->call('setPickerTab', 'upload')->call('openPickerSource', 'camera')->assertSet('pickerSource', 'camera')->html());
    $cameraDoc = HTMLDocument::createFromString(str_replace('</body>', $camera.'</body>', $html), LIBXML_NOERROR);
    $cameraPane = $cameraDoc->querySelector('[data-picker-camera]');
    expect($cameraPane)->not->toBeNull();
    $cameraStates = [];
    foreach ($cameraPane->querySelectorAll('[data-cam-state]') as $state) {
        $cameraStates[] = $state->getAttribute('data-cam-state');
    }
    foreach ($cameraPane->querySelectorAll('[hidden]') as $part) {
        $part->removeAttribute('hidden');
    }
    expect($cameraStates)->toBe(['live', 'shot', 'denied', 'busy', 'none'])
        ->and($cameraPane->querySelector('[data-cam-send-err][role="alert"]'))->not->toBeNull()
        ->and($cameraPane->querySelector('[hidden]'))->toBeNull();
    file_put_contents($dir.'/media-picker-camera.html', $cameraDoc->saveHtml());
    // «Google Drive» (board 13), with the platform's picture keys set: the sources with its tile open, then the
    // pane with its three states and the sentence of a pick that ended without files. The rows of the files are
    // drawn by media-picker-gdrive.js and are not in the page the server sends.
    app(PlatformSettings::class)->put('picture_sources', 'google', ['client_id' => 'preview-pictures.apps.googleusercontent.com',
        'client_secret' => SecretCipher::encrypt('preview-only-not-a-secret'), 'drive' => true]);
    $picker = fn () => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $post->ulid])->call('openCoverPicker')->call('setPickerTab', 'upload');
    $sources = app(Tenancy::class)->enter(1, fn (): string => $picker()->html());
    expect($sources)->toContain("openPickerSource('gdrive')");
    file_put_contents($dir.'/media-picker-sources-drive.html', str_replace('</body>', $sources.'</body>', $html));
    $drive = app(Tenancy::class)->enter(1, fn (): string => $picker()->call('openPickerSource', 'gdrive')->assertSet('pickerSource', 'gdrive')->html());
    $driveDoc = HTMLDocument::createFromString(str_replace('</body>', $drive.'</body>', $html), LIBXML_NOERROR);
    $drivePane = $driveDoc->querySelector('[data-picker-gdrive]');
    expect($drivePane)->not->toBeNull();
    $driveStates = [];
    foreach ($drivePane->querySelectorAll('[data-gd-state]') as $state) {
        $driveStates[] = $state->getAttribute('data-gd-state');
    }
    $driveLabels = json_decode((string) $drivePane->getAttribute('data-labels'), true, flags: JSON_THROW_ON_ERROR);
    $driveNote = $drivePane->querySelector('[data-gd-note]');
    $driveNote->setAttribute('data-k', 'warn');
    $driveNote->setAttribute('role', 'alert');
    $driveNote->querySelector('[data-gd-note-text]')->textContent = $driveLabels['blocked'];
    $driveNote->querySelector('[data-gd-note-icon]')->innerHTML = $drivePane->querySelector('template[data-icon="warn"]')->innerHTML;
    expect($driveNote->querySelector('[data-gd-note-icon] svg'))->not->toBeNull();
    $drivePane->querySelector('[data-gd-head]')->textContent = strtr($driveLabels['headDone'], [':n' => '3', ':ok' => '2']);
    foreach ($drivePane->querySelectorAll('[hidden]') as $part) {
        // the start button shows one of its two icons at a time
        if (! $part->hasAttribute('data-gd-start-icon')) {
            $part->removeAttribute('hidden');
        }
    }
    expect($driveStates)->toBe(['start', 'wait', 'list'])
        ->and($drivePane->querySelectorAll('[hidden]')->length)->toBe(1);
    file_put_contents($dir.'/media-picker-drive.html', $driveDoc->saveHtml());
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'picture_sources')->delete();
    $coverGone = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $post->ulid])
        ->call('clearCover')->html());
    expect($coverGone)->toContain(e(__('entries.ed.cover_removed')), 'wire:click="undoCoverRemoval"', 'border-dashed');
    file_put_contents($dir.'/post-editor-cover-removed.html', str_replace('</body>', $coverGone.'</body>', $html));
    // A new post: the frame's header says «Thêm mới», Xem trước waits for the first save, no Trash.
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/create?section=posts')->assertOk()->getContent();
    expect($html)->toContain('data-child-screen', 'data-guide="preview"')->not->toContain('wire:click="trash"');
    file_put_contents($dir.'/post-new.html', $html);
};
