<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\ButtonActions;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\ButtonLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The editor's "Khi bấm nút" control on every block button, as the page builder design draws it:
 * the current kind in one button, the list of seven kinds (no "Mở biểu mẫu" yet), the field of the
 * chosen kind, a problem shown once the field is left (at once for an unsafe link or a page that
 * has gone), an older address sorted into a kind with a note, and a page or file taken only from
 * this site.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function actionEditor(array $permissions = ['entries.create', 'entries.edit.any', 'media.view']): User
{
    $user = User::factory()->create();
    grantRole($user, 'editor', $permissions);

    return $user->fresh();
}

/**
 * The editor of a new page, saved under a title of its own and opened in the builder: a block's forms (the
 * button control among them) are drawn in the builder's right panel, never under the editor's rows (board 07).
 */
function actionBuilder(): Testable
{
    return Livewire::actingAs(actionEditor())->test(Editor::class)
        ->set('title', 'Trang nút '.Str::lower(Str::random(8)))
        ->call('openBuilder')
        ->assertSet('builderOpen', true);
}

function actionPage(string $title, string $path, string $type = 'page'): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'published', 'published_at' => now()]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => ltrim($path, '/'), 'status' => 'published', 'body' => ['blocks' => []]]);
    SiteRoute::query()->create(['locale' => 'vi', 'path' => $path, 'entry_id' => $entry->id]);

    return $entry;
}

function actionDoc(string $key, string $name = 'Hồ sơ năng lực.pdf'): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => 'ho-so', 'hash' => hash('sha256', $key),
        'storage_key' => $key, 'disk' => 'r2', 'mime' => 'application/pdf', 'size' => 2_516_582, 'original_filename' => $name,
    ]);
}

it('draws the control in place of the bare address field, for every button of the block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'hero', 'props' => ['heading' => 'Xin chào', 'cta_label' => 'Liên hệ', 'cta2_label' => 'Gọi ngay']]])
            ->assertSeeHtml('id="pb-btn-act-0-props-cta_url"')
            ->assertSeeHtml('id="pb-btn-act-0-props-cta2_url"')
            ->assertSee('Khi bấm nút “Liên hệ”')
            ->assertSee('Khi bấm nút “Gọi ngay”')
            ->assertDontSeeHtml('wire:model="blocks.0.props.cta_url"');
    });
});

it('opens the list of the seven kinds, the current one checked; the form kind is not offered until forms ship', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Báo giá', 'button_url_do' => ['k' => 'tel', 'phone' => '0915668383']]]])
            ->call('toggleButtonKinds', '0.props.button_url')
            ->assertSeeHtml('role="radiogroup" aria-label="Nút “Báo giá” làm gì khi bấm"')
            ->assertSeeHtml('aria-expanded="true"');

        foreach (['Mở trang trong website', 'Mở liên kết ngoài', 'Cuộn tới phần', 'Gọi điện', 'Nhắn Zalo', 'Gửi thư', 'Tải tệp'] as $kind) {
            $c->assertSee($kind);
        }
        $c->assertDontSee('Mở biểu mẫu');
        expect(substr_count($c->html(), 'role="radio"'))->toBe(7)
            ->and(substr_count($c->html(), 'aria-checked="true"'))->toBe(1);
    });
});

it('takes one line for a button with no link, and lists the seven kinds only once one is asked for', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Báo giá']]])
            ->assertSee('Chưa gắn liên kết')
            ->assertSee('Gắn liên kết')
            ->assertSee('Nút này chưa hiện trên website.')
            ->assertSeeHtml('data-pb-unset')
            ->assertDontSee('Khách bấm là gọi tới số của bạn')
            ->assertDontSee('Gỡ liên kết')
            ->call('editButton', '0.props.button_url')
            ->assertSet('blocks.0.props', ['button_label' => 'Báo giá'])
            ->assertSee('Hủy');
        expect(substr_count($c->html(), 'setButtonKind('))->toBe(7);

        $c->call('closeButton', '0.props.button_url')
            ->assertSet('blocks.0.props', ['button_label' => 'Báo giá'])
            ->assertDontSeeHtml('setButtonKind(')
            ->assertSee('Chưa gắn liên kết')
            // nothing opens for a path that is no button of the block
            ->call('editButton', '0.props.button_label')->assertSet('buttonEditing', null);
    });
});

it('shows in one line where a button leads, opens its value with «Đổi» and takes the link off with «Gỡ liên kết»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Gọi ngay', 'button_url_do' => ['k' => 'tel', 'phone' => '0915668383'], 'button2_label' => 'Xem', 'button2_url' => 'https://example.com/bang-gia']]])
            ->assertSeeHtml('<span class="btn-act__meta">Gọi điện</span>')
            ->assertSee('https://example.com/bang-gia')
            ->assertDontSeeHtml('class="btn-act__cur"')
            ->assertDontSeeHtml('data-pb-unset')
            ->call('editButton', '0.props.button_url')
            ->assertSeeHtml('value="0915668383"');
        // the other button stays in its one line
        expect(substr_count($c->html(), 'class="btn-act__cur"'))->toBe(1);

        $c->call('closeButton', '0.props.button_url')
            ->assertDontSeeHtml('class="btn-act__cur"')
            ->call('unlinkButton', '0.props.button_url')
            ->assertSet('blocks.0.props.button_url', null)
            ->assertSee('Chưa gắn liên kết')
            ->call('unlinkButton', '0.props.button2_url')
            ->assertSet('blocks.0.props.button2_url', null)
            ->assertDontSee('https://example.com/bang-gia')
            ->call('unlinkButton', '0.props.button_label')
            ->assertSet('blocks.0.props.button_label', 'Gọi ngay');
        expect($c->get('blocks.0.props'))->not->toHaveKey('button_url_do');
    });
});

it('moves on to the chosen kind for a button that leads nowhere yet, whichever kind it is', function (string $kind): void {
    app(Tenancy::class)->enter(1, function () use ($kind): void {
        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Xem']]])
            ->call('editButton', '0.props.button_url')
            ->assertDontSeeHtml('class="btn-act__cur"')
            ->call('setButtonKind', '0.props.button_url', $kind)
            ->assertSet('blocks.0.props.button_url_do', ['k' => $kind])
            ->assertSeeHtml('class="btn-act__cur"');
    });
})->with(ButtonLink::KINDS);

it('switches kind, writes the typed value and clears the older address', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Livewire::actingAs(actionEditor())->test(Editor::class)
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url' => 'https://example.com']]])
            ->call('setButtonKind', '0.props.button_url', 'mail')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'mail'])
            ->assertSet('blocks.0.props.button_url', null)
            ->call('setButtonField', '0.props.button_url', 'email', ' lienhe@tencongty.vn ')
            ->call('setButtonField', '0.props.button_url', 'subject', 'Hỏi báo giá gia công')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'mail', 'email' => 'lienhe@tencongty.vn', 'subject' => 'Hỏi báo giá gia công'])
            // a field the kind does not have, a kind that does not exist, a path that is no button
            ->call('setButtonField', '0.props.button_url', 'url', 'https://x.vn')
            ->call('setButtonKind', '0.props.button_url', 'form')
            ->call('setButtonKind', '0.props.heading', 'url')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'mail', 'email' => 'lienhe@tencongty.vn', 'subject' => 'Hỏi báo giá gia công'])
            ->assertSet('blocks.0.props.heading_do', null);
    });
});

it('shows a problem only once the field is left, and an unsafe link at once', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A']]])
            ->call('setButtonKind', '0.props.button_url', 'url')
            ->assertDontSee('Hãy dán địa chỉ liên kết')
            ->call('touchButton', '0.props.button_url')
            ->assertSee('Hãy dán địa chỉ liên kết, ví dụ https://facebook.com/tencongty.')
            ->assertSeeHtml('aria-invalid="true"')
            ->call('setButtonField', '0.props.button_url', 'url', 'facebook')
            ->assertSee('Liên kết chưa đúng: cần bắt đầu bằng https://')
            ->call('setButtonField', '0.props.button_url', 'url', 'javascript:alert(1)')
            ->assertSee('Địa chỉ này không dùng được. Hãy dán địa chỉ bắt đầu bằng https://')
            ->call('setButtonField', '0.props.button_url', 'url', 'https://facebook.com/tencongty')
            // no problem left under the control (the builder around it holds live lines of its own)
            ->assertDontSeeHtml('class="btn-act__err"')
            ->assertSeeHtml('aria-checked="true"')
            ->call('toggleButtonBlank', '0.props.button_url')
            ->assertSet('blocks.0.props.button_url_do.blank', false);

        $c->call('setButtonKind', '0.props.button_url', 'tel')
            ->call('setButtonField', '0.props.button_url', 'phone', '0915')
            ->assertSee('Số điện thoại chưa đúng: cần 10 chữ số, bắt đầu bằng 0, ví dụ 0915 668 383.');
    });
});

it('sorts an older address into its kind without a word, and keeps it until changed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = actionPage('Liên hệ', '/lien-he');

        $c = actionBuilder()
            ->set('blocks', [['type' => 'hero', 'props' => ['cta_label' => 'Liên hệ', 'cta_url' => '/lien-he', 'cta2_label' => 'Zalo', 'cta2_url' => 'https://zalo.me/0915668383']]])
            ->assertSeeHtml('<span class="btn-act__name">Liên hệ</span><span class="btn-act__meta">Trang · /lien-he</span>')
            ->assertSee('Nhắn Zalo')
            ->assertDontSee('Nút này có liên kết cũ');

        // confirming the sorted kind keeps the address, now as the page it opens
        $c->call('setButtonKind', '0.props.cta_url', 'page')
            ->assertSet('blocks.0.props.cta_url_do', ['k' => 'page', 'page' => $page->ulid])
            ->assertSet('blocks.0.props.cta_url', null)
            ->assertDontSee('Nút này có liên kết cũ');
    });
});

it('says once that the page an older address named is gone, without the note on how it was sorted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionPage('Liên hệ', '/lien-he');

        actionBuilder()
            ->set('blocks', [['type' => 'hero', 'props' => ['cta_label' => 'Bảng giá', 'cta_url' => '/bang-gia-cu']]])
            ->assertSee(__('entries.btn_err_page_gone', ['page' => '/bang-gia-cu']))
            ->assertDontSee('Nút này có liên kết cũ');
    });
});

it('finds a page or post by name, ignoring marks, and takes only one of this site', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => (string) actionPage('Ở mục Liên hệ', '/lien-he')->ulid);

    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $page = actionPage('Liên hệ', '/lien-he');
        actionPage('Tin công ty', '/tin-cong-ty', 'post');

        actionBuilder()
            // The second button is set to a phone call: an unset page button opens its own search, which lists the posts too.
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'page'], 'button2_label' => 'B', 'button2_url_do' => ['k' => 'tel']]]])
            ->set('buttonEditing', '0.props.button_url')
            ->assertSee('Tìm trang hoặc bài viết theo tên')
            ->set('buttonQueries.0-props-button_url', 'lien he')
            ->assertSee('Trang · /lien-he')
            ->assertDontSee('Ở mục Liên hệ')
            ->assertDontSee('Tin công ty')
            ->set('buttonQueries.0-props-button_url', 'không có')
            ->assertSee('Không thấy trang hay bài viết nào có tên “không có”. Thử gõ ngắn hơn, ví dụ “liên hệ”.')
            ->call('pickButtonPage', '0.props.button_url', $foreign)
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'page'])
            ->call('pickButtonPage', '0.props.button_url', $page->ulid)
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'page', 'page' => $page->ulid])
            ->assertSet('buttonEditing', null)
            ->assertSeeHtml('<span class="btn-act__name">Liên hệ</span>')
            ->assertDontSee('Tìm trang hoặc bài viết theo tên')
            ->call('searchButtonPage', '0.props.button_url')
            ->assertSee('Giữ trang đang chọn')
            ->assertSee('Địa chỉ trang tự cập nhật khi trang đổi tên, nút không bị hỏng.')
            ->call('keepButtonPage', '0.props.button_url')
            ->assertDontSee('Giữ trang đang chọn');
    });
});

it('offers only the pages and posts whose version in this language visitors may read', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $open = actionPage('Trang đã đăng', '/da-dang');
        $draft = actionPage('Thông báo nội bộ', '/thong-bao-noi-bo', 'post');
        $draft->translations()->update(['status' => 'draft']);
        // the page itself is taken down; its text still says published
        $down = actionPage('Trang đã gỡ', '/da-go');
        $down->update(['status' => 'draft']);
        expect($down->translations()->pluck('status')->all())->toBe(['published'])
            ->and(app(ButtonActions::class)->mayPick((string) $down->ulid, 'vi'))->toBeFalse();

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'page'], 'button2_label' => 'B', 'button2_url_do' => ['k' => 'tel']]]])
            ->set('buttonEditing', '0.props.button_url')
            ->assertSee('Trang đã đăng')
            ->assertDontSee('Thông báo nội bộ')
            ->assertDontSee('Trang đã gỡ')
            ->call('pickButtonPage', '0.props.button_url', $draft->ulid)
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'page'])
            ->call('pickButtonPage', '0.props.button_url', $open->ulid)
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'page', 'page' => $open->ulid]);
    });
});

it('offers no document of a section the plan has closed, and keeps showing the one a button already leads to', function (): void {
    $plan = static fn (string $on) => DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on, 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    $plan('true');
    $ulid = app(Tenancy::class)->enter(1, function (): string {
        app(OpenLegalDocumentSection::class)->handle();
        $document = actionPage('Nghị định mẫu', '/nghi-dinh-mau', 'post');
        $document->assignCategories([(int) ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id]);
        expect(app(ButtonActions::class)->mayPick((string) $document->ulid, 'vi'))->toBeTrue()
            // written in one language only: a page in another has no such document to lead to
            ->and(app(ButtonActions::class)->mayPick((string) $document->ulid, 'en'))->toBeFalse();

        return (string) $document->ulid;
    });

    $plan('false');
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($ulid): void {
        expect(app(ButtonActions::class)->mayPick($ulid, 'vi'))->toBeFalse();

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'page', 'page' => $ulid]]]])
            ->assertSee('Nghị định mẫu')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'page', 'page' => $ulid]);
    });
});

it('says at once when the chosen page has gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = actionPage('Liên hệ', '/lien-he');
        $page->delete();

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'page', 'page' => $page->ulid]]]])
            ->assertSee('Trang không còn trong website')
            ->assertSee('không còn trong website (có thể đã bị xóa hoặc đổi địa chỉ). Hãy chọn trang khác.');
    });
});

it('lists the parts with an anchor, or says how to add one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'anchor']]]])
            ->set('buttonEditing', '0.props.button_url')
            ->assertSee('Trang này chưa có phần nào điền ô Neo liên kết.')
            ->set('blocks', [
                ['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'anchor']]],
                ['type' => 'faq', 'props' => ['heading' => 'Hỏi đáp', 'anchor_id' => 'hoi-dap']],
            ])
            ->assertSee('tên: hoi-dap')
            ->call('pickButtonAnchor', '0.props.button_url', 'hoi-dap')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'anchor', 'anchor' => 'hoi-dap'])
            ->call('pickButtonAnchor', '0.props.button_url', 'Không hợp lệ')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'anchor', 'anchor' => 'hoi-dap']);
    });
});

it("picks a document of this site's library in the file dialog by its row, never another site's", function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => actionDoc('b/library/ho-so-bbbbbbbbbbbb.pdf', 'Ấn phẩm bên ấy')->ulid);

    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $doc = actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf');

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file']]]])
            ->set('buttonEditing', '0.props.button_url')
            ->assertSee('Chưa chọn tệp. Khách bấm nút sẽ tải tệp này về máy.')
            ->call('openButtonFilePicker', '0.props.button_url')
            ->assertSet('showButtonFilePicker', true)
            ->assertSee('Chọn tệp cho khách tải')
            ->assertSee('Hồ sơ năng lực.pdf')
            ->assertSee('PDF · 2,4 MB')
            ->assertDontSee('Ấn phẩm bên ấy')
            ->assertSeeHtml("pickButtonFile('{$doc->ulid}')")
            ->assertDontSeeHtml($doc->storage_key)
            ->call('pickButtonFile', $foreign)
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'file'])
            ->call('openButtonFilePicker', '0.props.button_url')
            ->call('pickButtonFile', strtolower($doc->ulid))
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'file', 'media' => $doc->ulid])
            ->assertSet('showButtonFilePicker', false)
            ->assertSee('Hồ sơ năng lực.pdf')
            ->assertSee('Đổi tệp')
            ->call('clearButtonFile', '0.props.button_url')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'file']);
    });
});

it('takes from the file dialog only a well formed ulid of a document of this site outside the Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $doc = actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf');
        $image = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh', 'hash' => hash('sha256', 'anh'),
            'storage_key' => 'a/library/anh-aaaaaaaaaaaa.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1000,
        ]);
        $trashed = actionDoc('a/library/ho-so-dddddddddddd.pdf');
        $trashed->delete();

        $c = Livewire::actingAs(actionEditor())->test(Editor::class)
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file']]]]);
        foreach ([$doc->storage_key, $image->ulid, $trashed->ulid, $doc->ulid.'x', '01J0000000000000000000000B'] as $sent) {
            $c->call('openButtonFilePicker', '0.props.button_url')
                ->call('pickButtonFile', $sent)
                ->assertSet('blocks.0.props.button_url_do', ['k' => 'file']);
        }
    });
});

// The older file key used to show its document; it names nothing now, and the panel says so at once.
it('marks a button\'s document as the current one in the dialog, and shows an older file key as a file that is gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $doc = actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf');
        actionDoc('a/library/ho-so-cccccccccccc.pdf', 'Bảng giá.pdf');

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file', 'file' => $doc->storage_key]]]])
            ->assertDontSee('Hồ sơ năng lực.pdf')
            ->assertSee('Tệp đã chọn không còn trong thư viện. Hãy chọn tệp khác.');

        foreach ([['k' => 'file', 'media' => $doc->ulid], ['k' => 'file', 'media' => strtolower($doc->ulid)]] as $do) {
            $html = actionBuilder()
                ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Tải hồ sơ', 'button_url_do' => $do]]])
                ->assertSee('Hồ sơ năng lực.pdf')
                ->call('editButton', '0.props.button_url')
                ->assertSee('Đổi tệp')
                ->call('openButtonFilePicker', '0.props.button_url')
                ->html();

            expect(substr_count($html, 'aria-pressed="true" wire:click="pickButtonFile('))->toBe(1)
                ->and($html)->toMatch('~aria-pressed="true" wire:click="pickButtonFile\(\''.$doc->ulid.'\'\)"~');
        }
    });
});

it('refuses to save a file button whose ulid in the blocks is not a document of this site', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => actionDoc('b/library/ho-so-bbbbbbbbbbbb.pdf')->ulid);

    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $doc = actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf');
        $image = Media::query()->create([
            'collection' => 'library', 'slug' => 'anh', 'hash' => hash('sha256', 'anh'),
            'storage_key' => 'a/library/anh-aaaaaaaaaaaa.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1000,
        ]);
        $save = static fn (string $slug, array $do) => Livewire::actingAs(actionEditor())->test(Editor::class)
            ->set('title', 'Trang chủ')
            ->set('slug', $slug)
            ->set('blocks', [['type' => 'cta', 'props' => ['heading' => 'Tải', 'button_label' => 'Tải hồ sơ', 'button_url_do' => $do]]])
            ->call('save');

        foreach (['another site' => $foreign, 'an image' => $image->ulid, 'unknown' => '01J0000000000000000000000B', 'malformed' => 'not-a-ulid'] as $case => $ulid) {
            $save('trang-'.strtolower(str_replace(' ', '-', $case)), ['k' => 'file', 'media' => $ulid])->assertHasErrors('blocks');
        }
        $save('trang-hai-dang', ['k' => 'file', 'media' => $doc->ulid, 'file' => $doc->storage_key])->assertHasErrors('blocks');
        expect(EntryTranslation::query()->where('slug', 'like', 'trang-%')->count())->toBe(0);

        $save('trang-dung', ['k' => 'file', 'media' => $doc->ulid])->assertHasNoErrors();
        expect(EntryTranslation::query()->where('slug', 'trang-dung')->value('body')['blocks'][0]['props']['button_url_do'])
            ->toBe(['k' => 'file', 'media' => $doc->ulid]);
    });
});

it('says how to fill an empty library, and opens no file dialog without the library permission', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Livewire::actingAs(actionEditor())->test(Editor::class)
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'file']]]])
            ->call('openButtonFilePicker', '0.props.button_url')
            ->assertSee('Thư viện chưa có tài liệu nào.')
            ->assertSee('Mở Thư viện ảnh & tệp');

        Livewire::actingAs(actionEditor(['entries.create', 'entries.edit.any']))->test(Editor::class)
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A', 'button_url_do' => ['k' => 'file']]]])
            ->assertDontSee('Chọn tệp trong thư viện')
            ->call('openButtonFilePicker', '0.props.button_url')
            ->assertForbidden();
    });
});

it('works on the buttons of list items too', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'quick_links', 'props' => ['items' => [['icon' => 'phone', 'label' => 'Gọi', 'url' => 'tel:0915668383']]]]])
            ->assertSee('Gọi điện')
            ->assertDontSee('Nút này có liên kết cũ')
            ->call('setButtonField', '0.props.items.0.url', 'phone', '0915 668 383')
            ->assertSet('blocks.0.props.items.0.url_do', ['k' => 'tel', 'phone' => '0915 668 383'])
            ->assertSet('blocks.0.props.items.0.url', null)
            ->call('setButtonKind', '0.props.items.5.url', 'tel')
            ->assertSet('blocks.0.props.items.5', null);
    });
});

it('writes a button\'s icon and its place, for a slide and for a second button too', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $blocks = [
            ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => 'Xem', 'cta2_label' => 'Gọi']]]],
            ['type' => 'cta', 'props' => ['button_label' => 'A', 'button2_label' => 'B']],
        ];

        $c = actionBuilder()->set('blocks', $blocks)->assertSeeHtml('data-icon-pos="before"')->assertSeeHtml('data-icon-remove')
            ->call('setButtonIcon', '0.props.slides.1.cta2_url', 'icon', 'phone');
        // one call writes that one key and nothing else: one step to undo
        $blocks[0]['props']['slides'][1]['cta2_icon'] = 'phone';
        expect($c->get('blocks'))->toBe($blocks);

        $c->call('setButtonIcon', '0.props.slides.1.cta2_url', 'pos', 'before')
            ->assertSet('blocks.0.props.slides.1.cta2_icon_pos', 'before')
            ->call('setButtonIcon', '1.props.button2_url', 'icon', 'arrow-right')
            ->assertSet('blocks.1.props.button2_icon', 'arrow-right')
            ->assertSet('blocks.1.props.button_icon', null)
            ->call('setButtonIcon', '1.props.button2_url', 'icon', '');
        expect($c->get('blocks')[1]['props'])->not->toHaveKey('button2_icon');
    });
});

it('writes no icon for a path without such a button or a value outside the set', function (string $path, string $field, string $value): void {
    app(Tenancy::class)->enter(1, function () use ($path, $field, $value): void {
        $blocks = [
            ['type' => 'cta', 'props' => ['button_label' => 'A']],
            ['type' => 'quick_links', 'props' => ['items' => [['label' => 'B', 'url' => '/b']]]],
            ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một']]]],
        ];

        $c = actionBuilder()->set('blocks', $blocks)->call('setButtonIcon', $path, $field, $value);

        expect($c->get('blocks'))->toBe($blocks);
    });
})->with([
    'unknown icon' => ['0.props.button_url', 'icon', 'ri-khong-co'],
    'unknown place' => ['0.props.button_url', 'pos', 'above'],
    'unknown field' => ['0.props.button_url', 'label', 'phone'],
    'a prop that is no link' => ['0.props.button_label', 'icon', 'phone'],
    'a key outside the props' => ['0.type', 'icon', 'phone'],
    'no such block' => ['9.props.button_url', 'icon', 'phone'],
    'no such slide' => ['2.props.slides.4.cta_url', 'icon', 'phone'],
    'a link that is no button' => ['1.props.items.0.url', 'icon', 'phone'],
]);

it('saves the typed value with the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = actionPage('Liên hệ', '/lien-he');

        Livewire::actingAs(actionEditor())->test(Editor::class)
            ->set('title', 'Trang chủ')
            ->set('slug', 'trang-chu-moi')
            ->set('blocks', [['type' => 'cta', 'props' => ['heading' => 'Liên hệ', 'button_label' => 'Liên hệ', 'button_url' => '']]])
            ->call('setButtonKind', '0.props.button_url', 'page')
            ->call('pickButtonPage', '0.props.button_url', $page->ulid)
            ->call('save')
            ->assertHasNoErrors();

        $body = EntryTranslation::query()->where('slug', 'trang-chu-moi')->value('body');
        expect($body['blocks'][0]['props']['button_url_do'])->toBe(['k' => 'page', 'page' => $page->ulid]);
    });
});

it('refuses every button call to a member who may not edit the page', function (string $method, array $args): void {
    app(Tenancy::class)->enter(1, function () use ($method, $args): void {
        $page = actionPage('Ảnh hồ sơ', '/anh-ho-so');
        $c = Livewire::actingAs(actionEditor())->test(Editor::class, ['ulid' => $page->ulid])
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Ấn gọi cô Hà', 'button_url_do' => ['k' => 'tel', 'phone' => '0915668383']]]]);

        $viewer = User::factory()->create();
        grantRole($viewer, 'viewer', ['media.view']);
        $viewer = $viewer->fresh();
        Livewire::actingAs($viewer);
        $this->actingAs($viewer);

        $c->call($method, ...$args)->assertForbidden();
    });
})->with([
    'toggleButtonKinds' => ['toggleButtonKinds', ['0.props.button_url']],
    'editButton' => ['editButton', ['0.props.button_url']],
    'closeButton' => ['closeButton', ['0.props.button_url']],
    'unlinkButton' => ['unlinkButton', ['0.props.button_url']],
    'setButtonKind' => ['setButtonKind', ['0.props.button_url', 'url']],
    'setButtonField' => ['setButtonField', ['0.props.button_url', 'phone', '0912345678']],
    'toggleButtonBlank' => ['toggleButtonBlank', ['0.props.button_url']],
    'setButtonIcon' => ['setButtonIcon', ['0.props.button_url', 'icon', 'phone']],
    'touchButton' => ['touchButton', ['0.props.button_url']],
    'pickButtonPage' => ['pickButtonPage', ['0.props.button_url', '01J0000000000000000000000A']],
    'searchButtonPage' => ['searchButtonPage', ['0.props.button_url']],
    'keepButtonPage' => ['keepButtonPage', ['0.props.button_url']],
    'pickButtonAnchor' => ['pickButtonAnchor', ['0.props.button_url', 'hoi-dap']],
    'useSitePhone' => ['useSitePhone', ['0.props.button_url']],
    'openButtonFilePicker' => ['openButtonFilePicker', ['0.props.button_url']],
    'closeButtonFilePicker' => ['closeButtonFilePicker', []],
    'pickButtonFile' => ['pickButtonFile', ['01J0000000000000000000000B']],
    'clearButtonFile' => ['clearButtonFile', ['0.props.button_url']],
]);

it('says what is wrong with a Zalo number or link, an internal address or an email', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'A']]])
            ->call('setButtonKind', '0.props.button_url', 'zalo')
            ->call('setButtonField', '0.props.button_url', 'phone', 'zalo.me/abc')
            ->assertSee('Liên kết Zalo chưa đúng: cần có dạng https://zalo.me/0915668383.')
            ->call('setButtonField', '0.props.button_url', 'phone', '0915')
            ->assertSee('Số Zalo chưa đúng: cần 10 chữ số, bắt đầu bằng 0, ví dụ 0915 668 383. Hoặc dán liên kết zalo.me của bạn.')
            ->call('setButtonKind', '0.props.button_url', 'url')
            ->call('setButtonField', '0.props.button_url', 'url', '/lien-he')
            ->assertSee('Đây là một trang trong website của bạn. Hãy chọn kiểu “Mở trang trong website” để nút không bị hỏng khi trang đổi địa chỉ.')
            ->call('setButtonKind', '0.props.button_url', 'mail')
            ->call('setButtonField', '0.props.button_url', 'email', 'lienhe@')
            ->assertSee('Email chưa đúng: cần có dạng ten@tencongty.vn.')
            ->call('setButtonField', '0.props.button_url', 'email', 'x?cc=evil@b.com')
            ->assertSee('Email chưa đúng: cần có dạng ten@tencongty.vn.');
    });
});

it("takes the site's number for a phone button, and says when it is in use", function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Ấn phẩm mẫu số', 'phone' => '0915668383']]);

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Ấn gọi cô Hà', 'button_url_do' => ['k' => 'tel']]]])
            ->set('buttonEditing', '0.props.button_url')
            ->assertSee('Lấy số của website: 0915 668 383')
            ->assertDontSee('Đang dùng số của website')
            ->call('useSitePhone', '0.props.button_url')
            ->assertSet('blocks.0.props.button_url_do', ['k' => 'tel', 'phone' => '0915668383'])
            ->assertSee('Đang dùng số của website (Cài đặt › Thông tin chung).');
    });
});

it('says at once when the chosen file or part has gone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $doc = actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf');
        $doc->delete();

        actionBuilder()
            ->set('blocks', [
                ['type' => 'cta', 'props' => ['button_label' => 'Ấn tải hồ sơ', 'button_url_do' => ['k' => 'file', 'file' => $doc->storage_key]]],
                ['type' => 'cta', 'props' => ['button_label' => 'Đọc câu hỏi đáp nhé', 'button_url_do' => ['k' => 'anchor', 'anchor' => 'hoi-dap']]],
            ])
            ->assertSee('Tệp đã chọn không còn trong thư viện. Hãy chọn tệp khác.')
            ->assertSee('Phần có Neo liên kết “hoi-dap” không còn trên trang này (Neo liên kết đã đổi hoặc phần đã bị xóa). Hãy chọn lại một phần khác.');

        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Ấn tải hồ sơ', 'button_url_do' => ['k' => 'file', 'media' => $doc->ulid]]]])
            ->assertSee('Tệp đã chọn không còn trong thư viện. Hãy chọn tệp khác.');
    });
});

it('opens the editor on the same number of queries however many buttons of each kind the page holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = actionEditor();
        $pages = [actionPage('Ấn liên hệ', '/lien-he'), actionPage('Ảnh hồ sơ', '/anh-ho-so')];
        $docs = [actionDoc('a/library/ho-so-aaaaaaaaaaaa.pdf'), actionDoc('a/library/ho-so-cccccccccccc.pdf')];
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Ấn phẩm mẫu số', 'phone' => '0915668383']]);

        $edited = static function (int $copies) use ($pages, $docs): Entry {
            $blocks = [['type' => 'faq', 'props' => ['heading' => 'Ừ hỏi đáp đó', 'anchor_id' => 'hoi-dap']]];
            for ($i = 0; $i < $copies; $i++) {
                $page = $pages[$i % 2];
                $doc = $docs[$i % 2];
                foreach ([
                    ['k' => 'page', 'page' => $page->ulid], ['k' => 'page'], ['k' => 'url', 'url' => 'https://facebook.com/tencongty'],
                    ['k' => 'anchor', 'anchor' => 'hoi-dap'], ['k' => 'tel', 'phone' => '0915668383'], ['k' => 'zalo', 'phone' => '0915668383'],
                    ['k' => 'mail', 'email' => 'lienhe@tencongty.vn'], ['k' => 'file', 'file' => $doc->storage_key], ['k' => 'file', 'media' => $doc->ulid],
                ] as $do) {
                    $blocks[] = ['type' => 'cta', 'props' => ['button_label' => 'Ấn thử nhé', 'button_url_do' => $do]];
                }
                $blocks[] = ['type' => 'hero', 'props' => ['cta_label' => 'Ấn liên hệ', 'cta_url' => $i % 2 === 0 ? '/lien-he' : '/anh-ho-so']];
            }
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Ảnh trang chủ', 'slug' => 'trang-chu-'.$copies, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

            return $entry;
        };
        $none = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $none->translations()->create(['locale' => 'vi', 'title' => 'Ảnh để trống ở đó', 'slug' => 'trang-trong', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'faq', 'props' => ['heading' => 'Ừ hỏi đáp đó']]]]]);
        $one = $edited(1);
        $two = $edited(2);

        Livewire::actingAs($user)->test(Editor::class, ['ulid' => $none->ulid]);   // warm up
        $open = static fn (Entry $entry): int => countQueries(fn () => Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid]));
        $base = $open($none);
        $withOne = $open($one);
        $withTwo = $open($two);

        expect($withTwo)->toBe($withOne)
            ->and($withOne - $base)->toBeLessThanOrEqual(BUTTON_ACTIONS_OPEN_EXTRA);
    });
});

it('searches pages only when the search text changes, not on every redraw', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionPage('Ấn liên hệ', '/lien-he');
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Ấn thử nhé', 'button_url_do' => ['k' => 'page']]]])
            ->call('editButton', '0.props.button_url');

        $searches = static function (Closure $redraw): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $redraw();
            $n = count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], "entries.type = 'page' desc")));
            DB::disableQueryLog();

            return $n;
        };

        expect($searches(fn () => $c->set('title', 'Ảnh trang chủ')))->toBe(0)
            ->and($searches(fn () => $c->call('touchButton', '0.props.button_url')))->toBe(0)
            ->and($searches(fn () => $c->set('buttonQueries.0-props-button_url', 'liên hệ')))->toBe(1)
            ->and($c->html())->toContain('Trang · /lien-he');
    });
});

/** Opening the editor with buttons of every kind: pages by ulid and by older address, which of them visitors can open, files, the site's phone. */
const BUTTON_ACTIONS_OPEN_EXTRA = 5;

it('keeps the search of one button apart from the second button of the same block', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionPage('Liên hệ', '/lien-he');

        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => [
                'button_label' => 'A', 'button_url_do' => ['k' => 'page'],
                'button2_label' => 'B', 'button2_url_do' => ['k' => 'page'],
            ]]])
            ->set('buttonEditing', '0.props.button_url')
            ->set('buttonQueries.0-props-button_url', 'lien he')
            ->assertSee('Trang · /lien-he');

        expect($c->get('buttonQueries'))->toHaveKey('0-props-button_url')->not->toHaveKey('0-props-button2_url');
    });
});

it('names each button control by its path, and gives the page the words of its bar', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => 'Xem máy']]]], ['type' => 'hero', 'props' => ['heading' => 'Xin chào', 'cta2_label' => 'Gọi ngay']]])
            ->assertSeeHtml('data-pb-btn="0.props.slides.1.cta_url"')
            ->assertSeeHtml('data-pb-btn="1.props.cta2_url"')
            ->assertSeeHtml(array_map(
                static fn (string $key, string $words): string => '\u0022'.$key.'\u0022:\u0022'.__($words).'\u0022',
                ['ie_link', 'ie_icon', 'ie_done', 'ie_done_tip', 'tx_tools'],
                ['entries.pb.ie_link', 'entries.prop.icon', 'entries.filter_done', 'entries.pb.ie_done_tip', 'entries.pb.tx_tools'],
            ));
    });
});

it('has the words of the bar over a button’s words in every language', function (string $locale): void {
    foreach (['entries.pb.ie_link', 'entries.prop.icon', 'entries.icon_button_title', 'entries.icon_place', 'entries.icon_before', 'entries.icon_after', 'entries.icon_remove', 'entries.pb.ie_done_tip', 'entries.pb.tx_tools', 'entries.filter_done'] as $key) {
        expect(__($key, [], $locale))->not->toBe($key);
    }
})->with(['vi', 'en', 'ja', 'zh']);

it('ties the notice of a gone product to its field in plain text, not as an alert', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV']]]])
            ->assertSeeHtml('aria-describedby="pb-gone-0-0"')
            ->assertSeeHtml('<span class="error" id="pb-gone-0-0">')
            ->assertDontSeeHtml('id="pb-gone-0-0" role="alert"');
    });
});

it('closes the list of kinds in the browser: the server is told with the next request and draws the value again', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Báo giá', 'button_url_do' => ['k' => 'tel', 'phone' => '0915668383']]]])
            ->call('editButton', '0.props.button_url')
            ->assertDontSeeHtml('wire:click="toggleButtonKinds')
            ->assertDontSeeHtml('role="radiogroup"');
        $html = fn (): string => html_entity_decode($c->html(), ENT_QUOTES | ENT_HTML5);
        $valuePart = '~<div class="contents" x-show="! open"\s*(style="display: none")?\s*>~';
        expect($html())->toContain("get open() { return this.\$wire.buttonOpen === '0.props.button_url'; }")
            ->toContain("x-on:click=\"open ? \$wire.\$set('buttonOpen', null, false) : \$wire.toggleButtonKinds('0.props.button_url')\"")
            ->toContain("x-bind:aria-expanded=\"open ? 'true' : 'false'\"")
            ->and(preg_match($valuePart, $html(), $m))->toBe(1)
            ->and($m[1] ?? '')->toBe('');

        // opening draws the list on the server; the value part stays on the page, hidden, so closing needs no request
        $c->call('toggleButtonKinds', '0.props.button_url')
            ->assertSet('buttonOpen', '0.props.button_url')
            ->assertSeeHtml('aria-expanded="true"')
            ->assertSeeHtml('value="0915668383"');
        expect($html())->toMatch('~role="radiogroup" aria-label="[^"]+" x-show="open"~')
            ->and(preg_match($valuePart, $html(), $m))->toBe(1)
            ->and($m[1] ?? '')->toBe('style="display: none"');

        // the browser set the flag back without a request; the next request carries it and draws the list away
        $c->set('buttonOpen', null)
            ->assertDontSeeHtml('role="radiogroup"')
            ->assertSeeHtml('aria-expanded="false"');
        expect(preg_match($valuePart, $html(), $m))->toBe(1)
            ->and($m[1] ?? '')->toBe('');

        // a path that is no button of the block opens nothing
        $c->call('toggleButtonKinds', '0.props.button_label')->assertSet('buttonOpen', null);
    });
});

it('hides the file dialog in the browser first, then clears it without drawing and puts the focus back on the button', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionDoc('a/library/ho-so-cccccccccccc.pdf');

        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Tải hồ sơ', 'button_url_do' => ['k' => 'file']]]])
            ->call('openButtonFilePicker', '0.props.button_url')
            ->assertSet('showButtonFilePicker', true)
            ->assertSet('buttonFilePath', '0.props.button_url')
            ->assertSeeHtml('this.open = false; this.$wire.closeButtonFilePicker(); }')
            ->assertDontSeeHtml('wire:click="closeButtonFilePicker"');
        expect(html_entity_decode($c->html(), ENT_QUOTES | ENT_HTML5))
            ->toMatch('~<button[^>]*x-on:click="hide\(\)"[^>]*>(?:\s|<[^>]+>)*'.preg_quote(__('entries.btn_file_dialog_cancel'), '~').'~u');

        $c->call('closeButtonFilePicker')
            ->assertSet('showButtonFilePicker', false)
            ->assertSet('buttonFilePath', '');
        expect($c->effects)->not->toHaveKey('html')
            ->and(json_encode($c->effects['xjs'] ?? []))->toContain('btn-act-0-props-button_url-file');
    });
});

it('encodes every value the panel writes into a call', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $this->actingAs(actionEditor());
        $path = "0.props.items.a'\"<b>.cta_url";
        $name = "x'\"<b>&#039;y";
        $row = ['label' => 'Nhãn', 'title' => 'Tên', 'meta' => '', 'icon' => 'ri-hashtag'];
        $page = ['page' => null, 'pageShown' => '', 'query' => '', 'results' => [$row + ['ulid' => $name]]];
        $phone = ['sitePhone' => '0915 668 383', 'siteSame' => false];
        $calls = [];
        foreach ([
            ['kind' => 'url', 'editing' => false, 'shown' => ['name' => 'N', 'meta' => 'M', 'icon' => 'ri-link']],
            ['kind' => 'page', 'editing' => false],
            ['kind' => 'page', 'chosen' => false],
            ['kind' => 'page', 'searching' => false] + $page,
            ['kind' => 'page', 'searching' => true, 'value' => ['page' => 'P']] + $page,
            ['kind' => 'url'],
            ['kind' => 'anchor', 'anchors' => [$row + ['id' => $name]]],
            ['kind' => 'tel'] + $phone,
            ['kind' => 'zalo'] + $phone,
            ['kind' => 'mail'],
            ['kind' => 'file', 'file' => null],
            ['kind' => 'file', 'file' => null, 'value' => ['media' => 'M']],
        ] as $view) {
            $html = view('admin::livewire.entries.partials.button-action', ['button' => $view + [
                'path' => $path, 'fid' => 'f', 'id' => 'btn-act-f', 'label' => 'A', 'icon' => 'ri-link', 'open' => true,
                'auto' => false, 'raw' => '', 'value' => [], 'error' => null, 'editing' => true, 'chosen' => true, 'alone' => false, 'shown' => null,
            ]])->render();
            preg_match_all('~\swire:(?:click|blur)="([^"]*)"~', $html, $found);
            foreach ($found[1] as $value) {
                $calls[] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
            }
        }

        $names = [];
        foreach ($calls as $call) {
            // with its quoted texts taken out, a call is its name and the places of its values
            $bare = preg_replace("~'(?:[^'\\\\]|\\\\.)*'~", '§', $call);
            expect($bare)->toMatch('~\A\w+\(§(?:, (?:§|\$event\.target\.value))*\)\z~u')
                ->and($call)->toContain('('.Js::from($path));
            $names[] = Str::before($call, '(');
        }
        expect(array_values(array_unique($names)))->toEqualCanonicalizing([
            'setButtonKind', 'searchButtonPage', 'touchButton', 'pickButtonPage', 'keepButtonPage', 'setButtonField',
            'toggleButtonBlank', 'pickButtonAnchor', 'useSitePhone', 'openButtonFilePicker', 'clearButtonFile',
            'editButton', 'closeButton', 'unlinkButton',
        ])
            ->and($calls)->toContain('pickButtonAnchor('.Js::from($path).', '.Js::from($name).')')
            ->toContain('pickButtonPage('.Js::from($path).', '.Js::from($name).')');
    });
});

it('changes no block for a button path whose index has a leading zero', function (string $path): void {
    app(Tenancy::class)->enter(1, function () use ($path): void {
        $c = Livewire::actingAs(actionEditor())->test(Editor::class)->set('blocks', [
            ['type' => 'cta', 'props' => ['button_label' => 'Gọi']],
            ['type' => 'quick_links', 'props' => ['items' => [['icon' => 'link', 'label' => 'Gọi', 'url' => '']]]],
        ]);
        $before = $c->get('blocks');

        $c->call('setButtonKind', $path, 'tel')->call('setButtonField', $path, 'phone', '0915668383');

        expect($c->get('blocks'))->toBe($before);
    });
})->with([
    'the block' => ['00.props.button_url'],
    'the block of an item' => ['01.props.items.0.url'],
    'the item' => ['1.props.items.00.url'],
]);

it('gives the "view all" button of a list block the same control, its words typed once', function (string $type): void {
    app(Tenancy::class)->enter(1, function () use ($type): void {
        $c = actionBuilder()
            ->set('blocks', [['type' => $type, 'props' => ['view_all_label' => 'Xem tất cả', 'view_all_url' => 'https://example.com/a']]])
            ->assertSeeHtml('id="pb-btn-act-0-props-view_all_url"')
            ->assertSee('Khi bấm nút “Xem tất cả”')
            ->assertDontSeeHtml('wire:model="blocks.0.props.view_all_url"');

        expect(substr_count($c->html(), '="blocks.0.props.view_all_label"'))->toBe(1);

        $c->call('setButtonKind', '0.props.view_all_url', 'tel')
            ->call('setButtonField', '0.props.view_all_url', 'phone', '0915668383')
            ->assertSet('blocks.0.props.view_all_url_do', ['k' => 'tel', 'phone' => '0915668383'])
            ->assertSet('blocks.0.props.view_all_url', null);
    });
})->with(['entry_grid', 'product_grid']);

it('says of a button to a page visitors cannot open that they cannot press it yet, once the page is open no longer', function (string $part): void {
    app(Tenancy::class)->enter(1, function () use ($part): void {
        $page = actionPage('Liên hệ', '/lien-he');
        $say = 'Trang này chưa mở cho khách xem';
        $c = actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Hỏi giá', 'button_url_do' => ['k' => 'page', 'page' => $page->ulid]]]])
            ->assertSee('Trang · /lien-he')
            ->assertDontSee($say);
        $part === 'page' ? $page->update(['status' => 'draft']) : $page->translations()->update(['status' => 'draft']);

        $c->set('title', 'Trang khác')->assertSee('Trang · /lien-he')->assertSee($say)
            ->call('toggleButtonKinds', '0.props.button_url')->assertSee($say);
    });
})->with(['the page' => 'page', 'its words in this language' => 'words']);

it('shows an older address that is only a # as it stands, to be taken off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        actionBuilder()
            ->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Xem', 'button_url' => '#', 'button2_label' => 'Gọi', 'button2_url' => 'tel:0915668383']]])
            ->assertSeeHtml('<span class="btn-act__name">#</span>')
            ->assertDontSee('Nút này chưa hiện trên website.')
            ->call('unlinkButton', '0.props.button_url')
            ->assertSet('blocks.0.props.button_url', null)
            ->assertSee('Chưa gắn liên kết');
    });
});

it('closes the link being set when another button comes to stand in its place, and only then', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $tile = static fn (string $label): array => ['label' => $label, 'url_do' => ['k' => 'tel', 'phone' => '0915668383']];
        $blocks = [
            ['id' => 'khoi-mot', 'type' => 'cta', 'props' => ['button_label' => 'Một', 'button_url_do' => ['k' => 'tel', 'phone' => '0915668383']]],
            ['id' => 'khoi-hai', 'type' => 'cta', 'props' => ['button_label' => 'Hai', 'button_url_do' => ['k' => 'mail', 'email' => 'a@example.com']]],
            ['id' => 'khoi-ba', 'type' => 'quick_links', 'props' => ['items' => [$tile('A'), $tile('B'), $tile('C')]]],
        ];
        $open = static fn (string $path) => actionBuilder()->set('blocks', $blocks)->call('editButton', $path)->call('touchButton', $path)->assertSet('buttonEditing', $path);
        $cta = '0.props.button_url';
        $item = '2.props.items.1.url';

        foreach ([[$cta, 'moveDown', [0]], [$cta, 'moveUp', [1]], [$cta, 'sortBlocks', [1, 0]], [$cta, 'removeBlock', [0]],
            [$item, 'moveItemUp', [2, 'items', 1]], [$item, 'moveItemDown', [2, 'items', 0]], [$item, 'removeItem', [2, 'items', 0]], [$item, 'moveUp', [2]]] as [$path, $move, $with]) {
            $c = $open($path)->call($move, ...$with)->assertSet('buttonEditing', null)->assertSet('buttonTouched', []);
            expect($c->html())->not->toContain('class="btn-act__cur"', "{$move} on {$path}");
        }
        // what leaves the button where it was leaves it open
        foreach ([[$cta, 'setButtonField', [$cta, 'phone', '0911222333']], [$cta, 'moveDown', [1]], [$item, 'addItem', [2, 'items']]] as [$path, $call, $with]) {
            $open($path)->call($call, ...$with)->assertSet('buttonEditing', $path);
        }
        $open($item)->set('blocks.2.props.items.1.label', 'Bê')->assertSet('buttonEditing', $item);
        // the words of two items in one request, alone or with a move: only the move closes it
        $words = ['blocks.2.props.items.0.label' => 'A mới', 'blocks.2.props.items.1.label' => 'B mới'];
        $open($item)->update(updates: $words)->assertSet('buttonEditing', $item);
        foreach ([['moveItemUp', [2, 'items', 1]], ['removeItem', [2, 'items', 0]]] as [$move, $with]) {
            $open($item)->update(calls: [['method' => $move, 'params' => $with, 'path' => '']], updates: $words)
                ->assertSet('blocks.2.props.items.0.label', 'B mới')
                ->assertSet('buttonEditing', null);
        }
    });
});

it('tells an item that moved from one written in where it stands', function (array $was, array $now, bool $stays): void {
    $blocks = static fn (array $labels): array => [['id' => 'khoi', 'type' => 'quick_links', 'props' => ['items' => array_map(static fn (string $label): array => ['label' => $label], $labels)]]];

    expect(ButtonActions::stands('0.props.items.1.url', $blocks($was), $blocks($now)))->toBe($stays);
})->with([
    'the one taken out before it is back' => [['B', 'C'], ['A', 'B', 'C'], false],
    'another is back in its place' => [['A', 'C'], ['A', 'B', 'C'], false],
    'one before it taken out' => [['A', 'B', 'C'], ['B', 'C'], false],
    'written in, and the one before it taken out' => [['A', 'B'], ['B2'], false],
    'the next one written in, and one before it taken out' => [['A', 'B', 'C'], ['B', 'C2'], false],
    'the one there taken out, and the next one written in' => [['A', 'B', 'C'], ['A', 'C2'], false],
    'the last one, taken out' => [['A', 'B'], ['A'], false],
    'two that changed places' => [['A', 'B', 'C'], ['A', 'C', 'B'], false],
    'two others that did' => [['A', 'B', 'C', 'D'], ['A', 'B', 'D', 'C'], true],
    'the words of two written at once' => [['', '', 'C'], ['A', 'B', 'C'], true],
    'its own words, now as those of another' => [['A', 'B', 'C'], ['A', 'C', 'C'], true],
    'one more after it' => [['A', 'B'], ['A', 'B', ''], true],
]);

it('says at once of an older address that the page does not draw what is wrong with it, and nothing of one it draws', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $say = 'Liên kết chưa đúng: cần bắt đầu bằng https://';
        $list = static fn (string $url): array => [['type' => 'entry_grid', 'props' => ['variant' => 'news-cards', 'layout' => 'grid', 'view_all' => 'show', 'view_all_label' => 'Xem tất cả', 'view_all_url' => $url]]];
        actionBuilder()->set('blocks', $list('www.example.com'))->assertSee($say);
        actionBuilder()->set('blocks', $list('https://example.com/a'))->assertDontSee($say);
        // a button's own older address of that shape is drawn as it always was
        actionBuilder()->set('blocks', [['type' => 'cta', 'props' => ['button_label' => 'Xem', 'button_url' => 'www.example.com']]])->assertDontSee($say);
    });
});
