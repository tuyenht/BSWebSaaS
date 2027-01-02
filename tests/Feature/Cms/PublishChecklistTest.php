<?php

use App\Modules\Admin\Livewire\Blocks\Library;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Support\ButtonActions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\ContentBlocks\CreateContentBlock;
use App\Modules\Cms\Actions\ContentBlocks\PublishContentBlock;
use App\Modules\Cms\Actions\ContentBlocks\SaveContentBlockBody;
use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\ContentBlocks\ContentBlockVersion;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\TemplateSamples;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\ContentSectionCategory;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * «Kiểm tra trước khi đăng» (board 27, owner 01/12): content that still holds a template's sample text,
 * a placeholder to fill in or a reference that leads nowhere never goes live — published now, scheduled,
 * sent for review, approved, approved for later, put up from the list or by the scheduler (taken off the
 * schedule, its author and scheduler told once). Saving it is never refused. Vietnamese left in another
 * language's version, a picture with no description, a button with nowhere to go… are reminders only.
 */

const PUBCHECK_SAMPLE = '08:30 — Đón khách';           // a whole text a template invents (sample-registry `err`)
const PUBCHECK_SLOT = '[Mã số doanh nghiệp]';          // a placeholder (sample-registry `placeholders`)
const PUBCHECK_PUBLISHER = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish'];
const PUBCHECK_AUTHOR = ['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit'];

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Cache::flush();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'));
    // the refusals are what is tested here; the shipped default (off) has a test of its own below
    config(['cms.publish_check.enforce' => true]);
});

function pubCheckMember(int $siteId, array $permissions = PUBCHECK_PUBLISHER): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($user, 'pf-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A news post of $siteId whose vi body is $blocks (and other languages' bodies in $more: locale → blocks). */
function pubCheckPost(int $siteId, array $blocks, string $status = 'draft', ?User $author = null, array $more = []): Entry
{
    return app(Tenancy::class)->enter($siteId, function () use ($blocks, $status, $author, $more): Entry {
        $post = StorefrontCards::post(StorefrontCards::news(), 'Giới thiệu xưởng', 'gioi-thieu-xuong-'.str()->lower(str()->random(6)));
        $post->forceFill(['status' => $status, 'author_id' => $author?->id] + ($status === 'published' ? [] : ['published_at' => null]))->save();
        $post->translations()->update(['status' => $status === 'published' ? 'published' : 'draft', 'body' => json_encode(['blocks' => $blocks])]);
        foreach ($more as $locale => $body) {
            $post->translations()->create(['locale' => $locale, 'title' => 'About the workshop '.$locale, 'slug' => 'about-'.$locale.'-'.$post->id, 'status' => 'draft', 'body' => ['blocks' => $body]]);
        }

        return $post->refresh();
    });
}

function pubCheckCta(string $heading, array $more = []): array
{
    return ['type' => 'cta', 'props' => ['heading' => $heading] + $more];
}

function pubCheckBody(Entry $entry, string $locale = 'vi'): array
{
    return EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $locale)->firstOrFail()->body['blocks'] ?? [];
}

function pubCheckNewsSection(): string
{
    $news = StorefrontCards::news()->id;
    $key = ContentSection::query()
        ->whereIn('id', ContentSectionCategory::query()->where('taxonomy_id', $news)->select('content_section_id'))
        ->value('key');
    if ($key !== null) {
        return Cast::string($key);
    }
    ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $news]);

    return 'tin-tuc';
}

it('refuses to publish a template\'s sample text still word for word, and publishes it once a word changed', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        try {
            app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
            $this->fail('published with a sample text');
        } catch (PublishBlockedException $blocked) {
            expect($blocked->errors)->toHaveCount(1)
                ->and($blocked->errors[0])->toMatchArray(['level' => 'err', 'locale' => 'vi', 'index' => 0])
                ->and($blocked->errors[0]['text'])->toContain('«'.PUBCHECK_SAMPLE.'»')->toContain(__('entries.block.cta'))
                ->and($blocked->getMessage())->toContain('1 lỗi phải sửa');
        }
        expect($post->fresh()->status)->toBe('draft');

        EntryTranslation::query()->where('entry_id', $post->id)->update(['body' => json_encode(['blocks' => [pubCheckCta('08:30 — Đón khách hàng')]])]);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published');
    });
});

it('refuses a placeholder still to fill in, anywhere in a text', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Công ty TNHH Cơ khí An Phú · MST '.PUBCHECK_SLOT)]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        expect(fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $member))
            ->toThrow(PublishBlockedException::class, PUBCHECK_SLOT);
        expect($post->fresh()->status)->toBe('draft');
    });
});

it('only reminds about Vietnamese left in another language\'s version, and a place name is not one', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí chính xác')], more: [
        'en' => [pubCheckCta('Chúng tôi là công ty sản xuất cơ khí hàng đầu tại Việt Nam'), pubCheckCta('Our office in Hà Nội')],
    ]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $checklist = app(PublishChecklist::class);
        $bodies = PublishChecklist::bodiesOf($post->fresh());
        $items = $checklist->check($bodies);

        expect($checklist->errors($bodies))->toBe([])
            ->and(collect($items)->where('locale', 'en')->where('index', 0)->first())->toMatchArray(['level' => 'warn'])
            ->and(collect($items)->where('level', 'err'))->toHaveCount(0);

        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published');
    });
});

it('never takes the setting of a block in another language for a template\'s text left in Vietnamese', function (): void {
    $siteId = StorefrontCards::site();
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí chính xác')], more: ['en' => [
        ['type' => 'stats', 'props' => ['variant' => 'floating', 'items' => [['kind' => 'number', 'label' => 'Factory floor space', 'value' => 7300, 'suffix' => 'm²']]]],
        ['type' => 'features', 'props' => ['variant' => 'icon-head', 'heading' => 'Development direction', 'items' => [['icon' => 'eye', 'title' => 'Vision', 'text' => 'A precise workshop.']]]],
        ['type' => 'features', 'props' => ['variant' => 'top-rule', 'heading' => 'Core values', 'items' => [['icon' => 'check', 'title' => 'Trust', 'text' => 'Trust comes first.']]]],
        ['type' => 'about', 'props' => ['variant' => 'showcase', 'heading' => 'Factories and equipment', 'paragraphs' => ['Three factories in Hà Nội.']]],
        ['type' => 'about', 'props' => ['anchor_id' => 'chung-chi', 'heading' => 'Quality commitment', 'paragraphs' => ['Certified to ISO 9001:2015.']]],
        pubCheckCta('Visit our factory', ['extra_style' => ['pattern-cross']]),
        // a template's own text, word for word: still said, once
        pubCheckCta('Visit our factory', ['variant' => 'rounded', 'text' => 'Dịch vụ của chúng tôi']),
    ]]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        $items = collect(app(PublishChecklist::class)->check(PublishChecklist::bodiesOf($post->fresh())))
            ->where('locale', 'en')->filter(fn (array $item): bool => str_contains($item['text'], 'tiếng Việt'));

        expect($items->pluck('index')->all())->toBe([6])
            ->and($items->first()['text'])->toContain('(1 đoạn chữ của mẫu chưa dịch)');
    });
});

it('knows no choice of a block setting as a text of a template', function (): void {
    $components = app(ComponentRegistry::class);
    $choices = [];
    $collect = function (array $schema) use (&$collect, &$choices): void {
        foreach ($schema as $spec) {
            if (is_array($spec)) {
                $choices = [...$choices, ...array_filter(is_array($spec['options'] ?? null) ? $spec['options'] : [], is_string(...))];
                $collect(is_array($spec['of'] ?? null) ? $spec['of'] : []);
            }
        }
    };
    foreach ($components->types() as $type) {
        $choices[] = $type;
        $collect($components->schemaFor($type));
    }

    expect($choices)->toContain('floating', 'icon-head', 'top-rule', 'showcase', 'page_header')
        ->and(array_values(array_unique(array_filter($choices, app(TemplateSamples::class)->isTemplateText(...)))))->toBe([]);
});

it('never refuses for the items to look at: a picture with no description, a button with nowhere to go, a dead link, two heroes', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [
        ['type' => 'hero', 'props' => ['heading' => 'Xưởng cơ khí An Phú', 'cta_label' => 'Xem thêm', 'cta_url' => '']],
        ['type' => 'hero', 'props' => ['heading' => 'Gia công CNC', 'cta_label' => 'Liên hệ', 'cta_url' => '/khong-co-trang-nay']],
        pubCheckCta('10:30 – 14:00'),
    ]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $items = app(PublishChecklist::class)->check(PublishChecklist::bodiesOf($post->fresh()));
        $texts = collect($items)->pluck('text')->implode("\n");

        expect(collect($items)->pluck('level')->unique()->all())->toBe(['warn'])
            ->and($texts)->toContain('“Xem thêm”')
            ->and($texts)->toContain('/khong-co-trang-nay')
            ->and($texts)->toContain(__('entries.pf.two_heroes'))
            ->and($texts)->toContain('«10:30 – 14:00»');

        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published');
    });
});

it('refuses a form, a category, a shared block or a map that leads nowhere, and lets the same blocks through once they lead somewhere', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [
        ['type' => 'form', 'props' => ['form_key' => 'bao-gia-cu']],
        ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'khong-con']],
        ['type' => 'reusable_ref', 'props' => ['block' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']],
        ['type' => 'contact', 'props' => ['map_embed' => 'https://example.com/ban-do']],
        ['type' => 'contact', 'props' => ['map_embed' => 'https://maps.app.goo.gl/abc123']],
    ]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $errors = app(PublishChecklist::class)->errors(PublishChecklist::bodiesOf($post->fresh()));
        expect(collect($errors)->pluck('index')->all())->toBe([0, 1, 2, 3, 4])
            ->and(collect($errors)->pluck('text')->all())->toBe([
                __('entries.pf.form_gone', ['block' => __('entries.block.form')]),
                __('entries.pf.category_gone', ['block' => __('entries.block.entry_grid')]),
                __('entries.pf.shared_gone'),
                __('entries.pf.map', ['block' => __('entries.block.contact')]),
                __('entries.pf.map', ['block' => __('entries.block.contact')]),
            ]);

        Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        $shared = ContentBlock::query()->create(['key' => 'chan-trang', 'name' => 'Chân trang', 'region' => 'inline', 'status' => 'published']);
        EntryTranslation::query()->where('entry_id', $post->id)->update(['body' => json_encode(['blocks' => [
            ['type' => 'form', 'props' => ['form_key' => 'bao-gia', 'map_source' => 'branches', 'map_embed' => 'https://example.com/ban-do']],
            ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc']],
            ['type' => 'reusable_ref', 'props' => ['block' => strtoupper($shared->ulid)]],
            ['type' => 'contact', 'props' => ['map_embed' => 'https://www.google.com/maps/embed?pb=!1m18']],
        ]])]);
        expect(app(PublishChecklist::class)->errors(PublishChecklist::bodiesOf($post->fresh())))->toBe([]);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published');
    });
});

it('does not send content that could not go live for review either', function (): void {
    $siteId = StorefrontCards::site();
    $author = pubCheckMember($siteId, PUBCHECK_AUTHOR);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $author);

    app(Tenancy::class)->enter($siteId, function () use ($post, $author): void {
        expect(fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $author))->toThrow(PublishBlockedException::class);
        expect($post->fresh()->status)->toBe('draft');
    });
});

it('refuses a schedule, and takes a due post whose content went wrong since off the schedule, telling its author once', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        expect(fn () => app(TransitionEntryStatus::class)->handle($post->fresh(), EntryStatus::Scheduled, $member, now()->addHour()))
            ->toThrow(PublishBlockedException::class);
        expect($post->fresh()->status)->toBe('draft');

        // scheduled before the template's text came back (written straight, as an old schedule would be)
        $post->forceFill(['status' => 'scheduled', 'published_at' => now()->addMinute()])->save();
    });
    $this->travel(2)->minutes();

    $this->artisan('entries:publish-due')->assertSuccessful()
        ->expectsOutputToContain("1 entr(y/ies) not published because their content still holds a template's sample text");
    $this->artisan('entries:publish-due')->assertSuccessful();

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        expect($post->fresh())->status->toBe('draft')->published_at->toBeNull();
        $told = SiteNotification::query()->where('kind', 'workflow.scheduled')->get();
        expect($told)->toHaveCount(1)
            ->and($told[0]->data['sentence'])->toBe('failed_blocked')
            ->and($told[0]->data['n'])->toBe(1)
            ->and($told[0]->summary())->toContain('1 lỗi phải sửa');
        expect(AuditLog::query()->where('action', EntryStatusAudit::ACTION)->latest('id')->firstOrFail()->meta)
            ->toMatchArray(['held' => ApproveEntryForLater::HELD_BLOCKED, 'errors' => 1]);
    });
});

it('refuses an approver\'s publish move and an approval for later under a workflow', function (): void {
    $siteId = StorefrontCards::site();
    $approver = pubCheckMember($siteId, ['entries.view', 'entries.edit.any', 'entries.review', 'entries.approve']);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)]);
    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        app(InstantiateWorkflow::class)->handle('admin_approval', pubCheckNewsSection(), active: true);
        $post->forceFill(['status' => 'pending', 'workflow_state' => 'pending'])->save();
    });

    app(Tenancy::class)->enter($siteId, function () use ($post, $approver): void {
        expect(fn () => app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $approver, 'approve'))
            ->toThrow(PublishBlockedException::class)
            ->and(fn () => app(ApproveEntryForLater::class)->approve($post->fresh(), 'vi', $approver, 'approve', now()->addDay()))
            ->toThrow(PublishBlockedException::class);
        expect($post->fresh()->status)->toBe('pending')
            ->and(WorkflowLog::query()->where('entry_id', $post->id)->exists())->toBeFalse();

        // sending it back to its author is always allowed
        app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $approver, 'reject', 'Còn chữ mẫu');
        expect($post->fresh()->status)->toBe('draft');
    });
});

it('saves a draft with sample text in the editor, and answers «Đăng» with «Chưa đăng được»', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí')], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('blocks', [pubCheckCta(PUBCHECK_SAMPLE)])
            ->call('save')
            ->assertHasNoErrors();
        expect(pubCheckBody($post)[0]['props']['heading'])->toBe(PUBCHECK_SAMPLE);

        $editor->call('publish')
            ->assertSet('refusal.title', __('entries.pf.dlg_title'))
            ->assertSee(__('entries.pf.dlg_where'));
        expect(Cast::string($editor->get('refusal.text')))->toContain(__('entries.lang_short_vi').' · '.__('entries.block.cta'))
            ->and($post->fresh()->status)->toBe('draft');
    });
});

it('refuses «Cập nhật» of live content before anything is written, the form kept as typed', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí')], 'published', $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('blocks', [pubCheckCta('MST '.PUBCHECK_SLOT)])
            ->call('publish')
            ->assertSet('refusal.title', __('entries.pf.dlg_title'))
            ->assertSet('blocks.0.props.heading', 'MST '.PUBCHECK_SLOT);
        expect(pubCheckBody($post)[0]['props']['heading'])->toBe('Xưởng cơ khí')
            ->and($post->fresh()->status)->toBe('published');
    });
});

it('refuses putting it live from the list, saying why', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        Livewire::actingAs($member)->test(Index::class)
            ->call('changeStatus', $post->ulid, 'published')
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains(Cast::string($params['text'] ?? ''), PUBCHECK_SAMPLE));
        expect($post->fresh()->status)->toBe('draft');
    });
});

it('asks for words of a picture in a column only where a visitor needs them, and finds its link to a place that is gone', function (): void {
    $siteId = StorefrontCards::site();
    $picture = app(Tenancy::class)->enter($siteId, fn (): int => StorefrontCards::media('anh-chua-mo-ta')->id);
    $part = fn (array $more): array => $more + ['kind' => 'image', 'image' => $picture];
    $post = pubCheckPost($siteId, [['type' => 'columns', 'props' => ['items' => [
        $part([]), // only decorates
        $part(['alt' => 'Máy phay', 'url' => '/']),
        $part(['kind' => 'heading', 'text' => 'Xưởng An Phú', 'url_do' => ['k' => 'anchor', 'anchor' => 'khong-ve'], 'label' => 'Cũ']),
        $part(['url_do' => ['k' => 'anchor', 'anchor' => 'da-xoa']]),
    ]]]]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        $texts = array_column(app(PublishChecklist::class)->check(PublishChecklist::bodiesOf($post->fresh())), 'text');
        $name = __('entries.block.columns');

        expect($texts)->toContain(__('entries.pf.alt_item', ['block' => $name, 'n' => 4]))
            ->toContain(__('entries.pf.anchor_gone_bare', ['block' => $name, 'anchor' => 'da-xoa']))
            ->and(implode("\n", $texts))->not->toContain('khong-ve')
            ->and(array_filter(array_map(fn (int $n): bool => in_array(__('entries.pf.alt_item', ['block' => $name, 'n' => $n]), $texts, true), [1, 2, 3])))->toBe([]);
    });
});

it('says nothing about what a part of a column keeps and does not draw', function (array $kept, array $drawn, string $words): void {
    config(['cms.publish_check.enforce' => true]);
    $siteId = StorefrontCards::site();
    $texts = fn (array $part): array => app(Tenancy::class)->enter($siteId, fn (): array => array_column(app(PublishChecklist::class)->check([
        'vi' => [pubCheckCta('Xưởng An Phú')],
        'en' => [['type' => 'columns', 'props' => ['items' => [$part]]]],
    ]), 'text'));

    expect(implode("\n", $texts($drawn)))->toContain($words)
        ->and(implode("\n", $texts($kept)))->not->toContain($words);
})->with([
    'a placeholder in the label of an older kind' => [
        ['kind' => 'heading', 'text' => 'Our workshop', 'label' => PUBCHECK_SLOT],
        ['kind' => 'button', 'text' => 'Our workshop', 'label' => PUBCHECK_SLOT, 'url' => '/'],
        PUBCHECK_SLOT,
    ],
    'a dead address of an older kind' => [
        ['kind' => 'heading', 'text' => 'Our workshop', 'label' => 'Go', 'url' => '/da-xoa'],
        ['kind' => 'button', 'text' => 'Our workshop', 'label' => 'Go', 'url' => '/da-xoa'],
        '/da-xoa',
    ],
    'words of an older kind in the first language' => [
        ['kind' => 'heading', 'text' => 'Our own workshop', 'title' => 'Xưởng cơ khí chính xác của chúng tôi ở Hải Phòng'],
        ['kind' => 'icon_box', 'text' => 'Our own workshop', 'title' => 'Xưởng cơ khí chính xác của chúng tôi ở Hải Phòng'],
        'tiếng Việt',
    ],
    'the link of a picture part without a picture' => [
        ['kind' => 'image', 'url_do' => ['k' => 'anchor', 'anchor' => 'da-xoa']],
        ['kind' => 'image', 'image' => 1, 'url_do' => ['k' => 'anchor', 'anchor' => 'da-xoa']],
        'da-xoa',
    ],
]);

it('reminds about a button leading to a place no block of the page has, in each language on its own', function (): void {
    $siteId = StorefrontCards::site();
    $shared = app(Tenancy::class)->enter($siteId, function (): ContentBlock {
        $block = ContentBlock::query()->create(['key' => 'lien-he', 'name' => 'Liên hệ', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [pubCheckCta('Gọi', ['anchor_id' => 'trong-khoi-chung'])]]]);

        return $block;
    });
    $to = fn (string $anchor, string $label = 'Xem'): array => pubCheckCta('Xưởng An Phú', ['button_label' => $label, 'button_url_do' => ['k' => 'anchor', 'anchor' => $anchor]]);
    $ref = ['type' => 'reusable_ref', 'props' => ['block' => $shared->ulid]];
    $post = pubCheckPost($siteId, [
        pubCheckCta('Mở đầu', ['anchor_id' => 'bao-gia']),
        $to('bao-gia'),
        $to('trong-khoi-chung'),
        $to('noi-dung'),
        $to('da-xoa', 'Nhận báo giá'),
        ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một', 'cta_label' => 'Đi', 'cta_url_do' => ['k' => 'anchor', 'anchor' => 'o-slide']]]]],
        pubCheckCta('Liên kết cũ', ['button_label' => 'Cũ', 'button_url' => '#cu']),
        $ref,
    ], more: ['en' => [$to('bao-gia', 'Quote'), $to('trong-khoi-chung', 'Call'), $ref]]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        $bodies = PublishChecklist::bodiesOf($post->fresh());
        $checklist = app(PublishChecklist::class);
        $items = collect($checklist->check($bodies));
        $gone = fn (string $locale): array => $items->where('locale', $locale)->filter(fn (array $i): bool => str_contains($i['text'], '(#'))->values()->all();
        $name = __('entries.block.cta');

        expect(array_column($gone('vi'), 'text'))->toBe([
            __('entries.pf.anchor_gone', ['block' => $name, 'label' => 'Nhận báo giá', 'anchor' => 'da-xoa']),
            __('entries.pf.anchor_gone', ['block' => __('entries.block.hero_slider'), 'label' => 'Đi', 'anchor' => 'o-slide']),
            __('entries.pf.anchor_gone', ['block' => $name, 'label' => 'Cũ', 'anchor' => 'cu']),
        ])
            // the Vietnamese page's anchor is no place of the English one; a shared block shows the default language there
            ->and(array_column($gone('en'), 'text'))->toBe([__('entries.pf.anchor_gone', ['block' => $name, 'label' => 'Quote', 'anchor' => 'bao-gia'])])
            ->and(collect($gone('vi'))->pluck('level')->unique()->all())->toBe(['warn'])
            ->and($checklist->errors($bodies))->toBe([]);

        // the places cost no query while the page's own blocks answer; a lost one adds, per language, one
        // read of the shared blocks' bodies here (and one of the posts' slugs on a page with the
        // alternating list of posts, as below)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $checklist->check($bodies);
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(5);
        DB::disableQueryLog();
    });
});

it('has no reminder for a place the page gets when it is published, and one for a place only a draft has', function (): void {
    $siteId = StorefrontCards::site();
    $shared = app(Tenancy::class)->enter($siteId, function (): array {
        $made = [];
        foreach (['published', 'draft'] as $status) {
            $block = ContentBlock::query()->create(['key' => 'khoi-'.$status, 'name' => 'Khối '.$status, 'region' => 'inline', 'status' => $status]);
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [pubCheckCta('Gọi', ['anchor_id' => 'khoi-chung-'.$status])]]]);
            $made[] = ['type' => 'reusable_ref', 'props' => ['block' => $block->ulid]];
        }
        StorefrontCards::news()->update(['meta' => ['layout_blocks' => ['after_post' => ['vi' => ['blocks' => [pubCheckCta('Dưới bài', ['anchor_id' => 'duoi-bai'])]]]]]]);

        return $made;
    });
    $to = fn (string $anchor, string $label = 'Xem'): array => pubCheckCta('Xưởng', ['button_label' => $label, 'button_url_do' => ['k' => 'anchor', 'anchor' => $anchor]]);
    $post = pubCheckPost($siteId, [
        ...$shared,
        $to('khoi-chung-published'),
        $to('khoi-chung-draft'),
        $to('duoi-bai'),
        $to('bai-viet-lien-quan'),
        $to('du-an-khac'),
        $to('muc-gioi-thieu'),
        $to('top'),
        // a button with no words is not drawn, nor is a slider's older band button once each slide has its own
        $to('mat-roi', ' '),
        ['type' => 'hero_slider', 'props' => ['cta_label' => 'Cũ', 'cta_url' => '#mat-roi', 'slides' => [['heading' => 'Một', 'cta_label' => 'Đi', 'cta_url' => '/']]]],
        // an anchor the website would not print is no place
        pubCheckCta('Sai', ['anchor_id' => 'Sai Neo']),
        $to('Sai Neo'),
        ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc', 'view_all_label' => 'Tất cả', 'view_all_url' => '#tat-ca']],
        // a link field that is no button has no words to quote
        ['type' => 'contact', 'props' => ['map_embed' => '#ban-do']],
    ]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        $blocks = pubCheckBody($post);
        $host = AnchorHost::post(fn (): ?Taxonomy => $post->fresh()->primaryCategory());
        $told = fn (?AnchorHost $in): array => collect(app(PublishChecklist::class)->check(['vi' => $blocks], $in))->pluck('text')->filter(fn (string $t): bool => str_contains($t, '(#'))->values()->all();
        $gone = fn (string $anchor): string => __('entries.pf.anchor_gone', ['block' => __('entries.block.cta'), 'label' => 'Xem', 'anchor' => $anchor]);
        $all = __('entries.pf.anchor_gone', ['block' => __('entries.block.entry_grid'), 'label' => 'Tất cả', 'anchor' => 'tat-ca']);
        $bare = __('entries.pf.anchor_gone_bare', ['block' => __('entries.block.contact'), 'anchor' => 'ban-do']);

        expect($told($host))->toBe([$gone('khoi-chung-draft'), $gone('Sai Neo'), $all, $bare])
            // a plain page has none of a post's own places
            ->and($told(null))->toBe([$gone('khoi-chung-draft'), $gone('duoi-bai'), $gone('bai-viet-lien-quan'), $gone('du-an-khac'), $gone('muc-gioi-thieu'), $gone('Sai Neo'), $all, $bare])
            // a legal page numbers its headings too
            ->and($told(AnchorHost::page(PageKind::Legal)))->not->toContain($gone('muc-gioi-thieu'));

        // the button's own panel gives the same answer for each of them
        $registry = app(ComponentRegistry::class);
        $views = app(ButtonActions::class)->views($blocks, ['cta' => $registry->schemaFor('cta')], ['open' => null, 'editing' => null, 'touched' => [], 'searching' => [], 'queries' => [], 'results' => []], 'vi', fn (): string => '', $host);
        $wrong = collect($views)->filter(fn (array $v): bool => $v['kind'] === 'anchor' && $v['error'] !== null)->pluck('value.anchor')->values()->all();
        expect($wrong)->toBe(['khoi-chung-draft', 'mat-roi', 'Sai Neo']);

        // a place in use that no block of the page holds is in the button's list, so it shows as chosen:
        // a shared block's by the block's name, any other by the place's own; a lost one is not listed
        $chosen = fn (string $anchor): ?array => collect(collect($views)->firstWhere('value.anchor', $anchor)['anchors'] ?? [])->firstWhere('id', $anchor);
        $named = fn (string $anchor): string => __('entries.btn_anchor_name', ['id' => $anchor]);
        expect($chosen('khoi-chung-published'))->toBe(['id' => 'khoi-chung-published', 'label' => 'Khối published', 'meta' => $named('khoi-chung-published'), 'icon' => 'ri-hashtag'])
            ->and($chosen('duoi-bai'))->toBe(['id' => 'duoi-bai', 'label' => $named('duoi-bai'), 'meta' => '', 'icon' => 'ri-hashtag'])
            ->and($chosen('khoi-chung-draft'))->toBeNull();
    });
});

it('offers an address as a place only when the whole of it is a valid place name', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    // saved long ago as plain addresses: the first starts like a heading's, the rest of it is no name
    $odd = 'muc-gia\'+("<i>Bảng giá</i>")+\'';
    $to = fn (string $anchor): array => pubCheckCta('Xưởng', ['button_label' => 'Xem', 'button_url' => '#'.$anchor]);
    $post = pubCheckPost($siteId, [$to($odd), $to('muc-gioi-thieu'), $to('lien-he'), pubCheckCta('Liên hệ', ['anchor_id' => 'lien-he'])], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member, $odd): void {
        $host = AnchorHost::post(fn (): ?Taxonomy => null);
        $told = collect(app(PublishChecklist::class)->check(['vi' => pubCheckBody($post)], $host))->pluck('text')->filter(fn (string $t): bool => str_contains($t, '(#'))->values()->all();
        expect($told)->toBe([__('entries.pf.anchor_gone', ['block' => __('entries.block.cta'), 'label' => 'Xem', 'anchor' => $odd])]);

        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('openBuilder')
            ->assertSee(__('entries.btn_err_anchor_gone', ['anchor' => $odd]));

        // the expressions as the browser reads them, each button opened in turn
        $html = $editor->html();
        foreach ([0, 1, 2] as $i) {
            $html .= $editor->call('editButton', $i.'.props.button_url')->html();
        }
        preg_match_all('~\s(?:wire:(?:click|blur|change)|x-on:[\w.:-]+|x-bind:[\w.:-]+|x-show|x-text)="([^"]*)"~', $html, $found);
        $expressions = array_map(fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5), $found[1]);
        $picks = array_values(array_filter($expressions, fn (string $e): bool => str_starts_with($e, 'pickButtonAnchor(')));
        expect(array_filter($expressions, fn (string $e): bool => str_contains($e, 'muc-gia')))->toBe([])
            // each button lists the page's own place; the second also the heading it leads to
            ->and($picks)->toBe([
                "pickButtonAnchor('0.props.button_url', 'lien-he')",
                "pickButtonAnchor('1.props.button_url', 'lien-he')",
                "pickButtonAnchor('1.props.button_url', 'muc-gioi-thieu')",
                "pickButtonAnchor('2.props.button_url', 'lien-he')",
            ]);
    });
});

it('reads the bodies of shared blocks only for a link the page\'s own blocks do not answer', function (): void {
    $siteId = StorefrontCards::site();
    $ref = app(Tenancy::class)->enter($siteId, function (): array {
        $block = ContentBlock::query()->create(['key' => 'lien-he', 'name' => 'Liên hệ', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [pubCheckCta('Gọi', ['anchor_id' => 'trong-khoi'])]]]);

        return ['type' => 'reusable_ref', 'props' => ['block' => $block->ulid]];
    });
    $to = fn (string $anchor): array => pubCheckCta('A', ['anchor_id' => 'dau-trang', 'button_label' => 'Xem', 'button_url_do' => ['k' => 'anchor', 'anchor' => $anchor]]);

    app(Tenancy::class)->enter($siteId, function () use ($ref, $to): void {
        $checklist = app(PublishChecklist::class);
        $checklist->errors([]);
        $bodies = function (string $anchor) use ($checklist, $ref, $to): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $checklist->check(['vi' => [$ref, $to($anchor)], 'en' => [$ref, $to('dau-trang')]]);
            $read = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'content_block_translations') && str_contains($q['query'], 'body'));
            DB::disableQueryLog();

            return count($read);
        };
        // the page's own anchor: none; the Vietnamese page's link into the shared block: one read, for that language
        expect($bodies('dau-trang'))->toBe(0)->and($bodies('trong-khoi'))->toBe(1);
    });
});

it('has no reminder for the id a form block prints, or a row of the alternating list of posts', function (): void {
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function (): void {
        StorefrontCards::post(StorefrontCards::news(), 'Bài đã đăng', 'bai-da-dang');
        $draft = StorefrontCards::post(StorefrontCards::news(), 'Bài nháp', 'bai-nhap');
        $draft->forceFill(['status' => 'draft', 'published_at' => null])->save();
    });
    $to = fn (string $anchor): array => pubCheckCta('A', ['button_label' => 'Xem', 'button_url' => '#'.$anchor]);
    $grid = fn (string $variant): array => ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc', 'variant' => $variant]];
    $form = ['type' => 'form', 'props' => ['form_key' => 'contact']];

    app(Tenancy::class)->enter($siteId, function () use ($to, $grid, $form): void {
        $checklist = app(PublishChecklist::class);
        $checklist->errors([]);
        $lost = fn (array $blocks): array => collect($checklist->check(['vi' => $blocks]))->pluck('text')
            ->map(fn (string $text): ?string => preg_match('/\(#([^)]+)\)/', $text, $m) === 1 ? $m[1] : null)->filter()->values()->all();

        // a second copy of a form numbers its id; there is no third here
        expect($lost([$form, $form, $to('lf-contact'), $to('lf-contact--2'), $to('lf-contact--3')]))->toBe(['lf-contact--3'])
            ->and($lost([$grid('zigzag'), $to('bai-da-dang'), $to('bai-nhap'), $to('khong-co')]))->toBe(['bai-nhap', 'khong-co'])
            // another look prints no row id
            ->and($lost([$grid('list'), $to('bai-da-dang')]))->toBe(['bai-da-dang']);

        // what the check of places costs: nothing while each is found; with a lost one, one read of the
        // posts' slugs for a page that has the alternating list, and nothing for a page without it
        $queries = function (array $blocks) use ($checklist): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $checklist->check(['vi' => $blocks]);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $own = pubCheckCta('Đầu', ['anchor_id' => 'dau']);
        // a link to a form's id: one read of the forms that are on
        expect($queries([$own, $form, $to('lf-contact')]) - $queries([$own, $form, $to('dau')]))->toBe(1);
        foreach (['zigzag' => 1, 'list' => 0] as $variant => $more) {
            expect($queries([$own, $grid($variant), $to('mat')]) - $queries([$own, $grid($variant), $to('dau')]))->toBe($more);
        }
    });
});

it('reminds about a link to the id of a form that is switched off, which the page does not draw', function (): void {
    $siteId = StorefrontCards::site();
    app(Tenancy::class)->enter($siteId, function (): void {
        Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);
        // two keys with one id: the page numbers only the forms it draws
        Form::query()->create(['key' => 'mau', 'name' => ['vi' => 'Mẫu cũ'], 'status' => 'disabled']);
        Form::query()->create(['key' => 'Mau', 'name' => ['vi' => 'Mẫu mới'], 'status' => 'active']);
        $form = fn (string $key): array => ['type' => 'form', 'props' => ['form_key' => $key]];
        $to = fn (string $anchor): array => pubCheckCta('A', ['button_label' => 'Xem', 'button_url' => '#'.$anchor]);
        $lost = fn (array $blocks): array => collect(app(PublishChecklist::class)->check(['vi' => $blocks]))->pluck('text')
            ->map(fn (string $text): ?string => preg_match('/\(#([^)]+)\)/', $text, $m) === 1 ? $m[1] : null)->filter()->values()->all();

        expect($lost([$form('mau'), $to('lf-mau')]))->toBe(['lf-mau'])
            ->and($lost([$form('mau'), $form('Mau'), $to('lf-mau'), $to('lf-mau--2')]))->toBe(['lf-mau--2'])
            ->and($lost([$form('Mau'), $form('khong-co'), $to('lf-mau')]))->toBe([])
            // the id of a key with a dash is a place too
            ->and($lost([$form('bao-gia'), $to('lf-bao_gia')]))->toBe([]);
    });
});

it('reads a post\'s category once for the places of every language and panel', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->instance();
        $host = fn (): AnchorHost => (fn (): AnchorHost => $this->anchorHost())->call($editor);

        DB::flushQueryLog();
        DB::enableQueryLog();
        expect($host()->category())->not->toBeNull();
        $host()->category();
        $host()->category();
        expect(count(DB::getQueryLog()))->toBe(1);
        DB::disableQueryLog();
    });
});

it('reads what it needs in at most eight queries whatever the page holds, four for the errors alone', function (): void {
    $siteId = StorefrontCards::site();
    $shared = app(Tenancy::class)->enter($siteId, fn (): string => (string) ContentBlock::query()->create(['key' => 'dung-chung', 'name' => 'Dùng chung', 'region' => 'inline', 'status' => 'published'])->ulid);
    $blocks = [['type' => 'reusable_ref', 'props' => ['block' => $shared]]];
    foreach (range(1, 12) as $n) {
        $blocks[] = ['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => [sprintf('01JZZZZZZZZZZZZZZZZZZZZZ%02d', $n)]]];
        $blocks[] = ['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => [sprintf('01JZZZZZZZZZZZZZZZZZZZZZ%02d', $n)]]];
        $blocks[] = ['type' => 'form', 'props' => ['form_key' => 'f'.$n]];
        $blocks[] = ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'c'.$n]];
        $blocks[] = ['type' => 'entry_grid', 'props' => ['taxonomy_key' => sprintf('01JZZZZZZZZZZZZZZZZZZZZZ%02d', $n)]];
        $blocks[] = ['type' => 'reusable_ref', 'props' => ['block' => sprintf('01JZZZZZZZZZZZZZZZZZZZZZ%02d', $n)]];
        $blocks[] = ['type' => 'hero', 'props' => ['heading' => 'H'.$n, 'image_url' => 1000 + $n, 'cta_label' => 'Xem', 'cta_url' => '/trang-'.$n]];
    }
    $post = pubCheckPost($siteId, $blocks, more: ['en' => $blocks]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        $bodies = PublishChecklist::bodiesOf($post->fresh());
        $checklist = app(PublishChecklist::class);
        $checklist->errors([]);   // the template pack read once per worker, as in production
        warmPlatformBrand();      // and the platform's name, shared by every request
        $checklist->check($bodies);   // the website's settings, read once per request

        DB::flushQueryLog();
        DB::enableQueryLog();
        $checklist->check($bodies);
        $all = count(DB::getQueryLog());
        DB::flushQueryLog();
        $checklist->errors($bodies);
        $errors = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($all)->toBe(8)->and($errors)->toBe(4);
    });
});

it('shows «Trước khi đăng» atop «Bố cục» with its count on the tab while the builder is open, and «Sẵn sàng đăng» once fixed', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE), pubCheckCta('10:30 – 14:00')], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->assertDontSeeHtml('class="pb-pf"');
        $editor->call('openBuilder')
            ->assertSeeHtml('data-pf="err"')
            ->assertSee('Trước khi đăng: 1 lỗi phải sửa · 1 mục nên xem')
            ->assertSeeHtml('aria-label="1 lỗi trước khi đăng"')
            ->assertSeeHtml('x-on:click="pfGo(0)"')
            ->assertSeeHtml('x-on:click="pfGo(1)"');
        // read out by one region, outside the «Bố cục» pane
        expect(substr_count($editor->html(), 'data-pf-said='))->toBe(1)
            ->and($editor->html())->toMatch('/data-pf-said[^>]*>(?:<!--.*?-->|\s)*Trước khi đăng: 1 lỗi phải sửa/u')
            ->and(strpos($editor->html(), 'data-pf-said'))->toBeGreaterThan(strpos($editor->html(), 'data-pb-said'));

        // an answer that changes no item sends the list again as an empty shell the browser passes over
        $editor->call('$refresh')
            ->assertSee('Trước khi đăng: 1 lỗi phải sửa · 1 mục nên xem')
            ->assertSeeHtml('class="pb-pf__l"')
            ->assertDontSeeHtml('x-on:click="pfGo(');
        // the list is drawn in full again when the builder opens again
        $editor->call('closeBuilder')->call('openBuilder')->assertSeeHtml('x-on:click="pfGo(0)"');

        // the layout as edited, before it is saved
        $editor->set('blocks', [pubCheckCta('Xưởng cơ khí An Phú')])
            ->assertSeeHtml('data-pf="ok"')
            ->assertSee(__('entries.pf.ready'))
            ->assertDontSeeHtml('data-pf-badge=');
    });
});

it('counts, read-only, the live posts whose next update the check would refuse', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $wrong = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], 'published', $member);
    pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí An Phú')], 'published', $member);
    pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $member);
    $before = app(Tenancy::class)->enter($siteId, fn (): array => [$wrong->fresh()?->status, $wrong->fresh()?->updated_at?->toIso8601String()]);

    $slug = app(Tenancy::class)->enter($siteId, fn (): ?string => $wrong->fresh()?->translationFor('vi')?->slug);

    // slugs and counts only, never the page's text; a count, never a gate
    $this->artisan('cms:count-publish-blocked', ['--list' => true])
        ->expectsOutputToContain("post vi:{$slug} · 1 error(s)")
        ->expectsOutputToContain('Refused at their next update: 1 post(s), 0 page(s)')
        ->doesntExpectOutputToContain(PUBCHECK_SAMPLE)
        ->doesntExpectOutputToContain($wrong->ulid)
        ->assertSuccessful();

    // it counts whether or not the check refuses yet: it is what the owner reads before switching it on
    config(['cms.publish_check.enforce' => false]);
    $this->artisan('cms:count-publish-blocked')
        ->expectsOutputToContain('Refused at their next update: 1 post(s), 0 page(s)')
        ->assertSuccessful();

    expect(app(Tenancy::class)->enter($siteId, fn (): array => [$wrong->fresh()?->status, $wrong->fresh()?->updated_at?->toIso8601String()]))->toBe($before);
});

it('judges only the languages that would be live: a draft language never refuses another\'s publishing', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí chính xác')], author: $member, more: ['en' => [pubCheckCta('Tax code '.PUBCHECK_SLOT)]]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published')
            // staying live, nothing new goes up; going up again, the language already published does
            ->and(PublishChecklist::bodiesOf($post->fresh(), going: []))->toBe([])
            ->and(array_keys(PublishChecklist::bodiesOf($post->fresh(), going: [], keepsLive: false)))->toBe(['vi']);

        // «Cập nhật» of the live vi page is not refused for the en draft nobody sees
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('blocks', [pubCheckCta('Xưởng cơ khí chính xác An Phú')])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('refusal', null);
        expect(pubCheckBody($post)[0]['props']['heading'])->toBe('Xưởng cơ khí chính xác An Phú');

        // putting the en version live is refused, from the action and from its editor (a save of a live
        // page's language puts it live)
        expect(fn () => app(PublishEntry::class)->handle($post->fresh(), 'en', $member))->toThrow(PublishBlockedException::class);
        Livewire::withQueryParams(['locale' => 'en'])->actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('blocks', [pubCheckCta('Tax code '.PUBCHECK_SLOT.' · VAT')])
            ->call('save')
            ->assertSet('refusal.title', __('entries.pf.dlg_title'));
        expect(EntryTranslation::query()->where('entry_id', $post->id)->where('locale', 'en')->value('status'))->toBe('draft')
            ->and(pubCheckBody($post, 'en')[0]['props']['heading'])->toBe('Tax code '.PUBCHECK_SLOT);
    });
});

it('refuses restoring a version that still holds an error onto live content, saying why, nothing written', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí chính xác')], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        // a version kept from before the check: it still holds a template's placeholder
        $version = EntryRevision::query()->where('entry_id', $post->id)->sole();
        $snapshot = $version->snapshot;
        $snapshot['body'] = ['blocks' => [pubCheckCta('MST '.PUBCHECK_SLOT)]];
        $version->forceFill(['snapshot' => $snapshot])->save();

        expect(fn () => app(RestoreEntryRevision::class)->handle($version->fresh(), $member))->toThrow(PublishBlockedException::class);
        expect(pubCheckBody($post)[0]['props']['heading'])->toBe('Xưởng cơ khí chính xác');

        // switched off, as shipped: the same version is restored (restore reads the switch on its own)
        config(['cms.publish_check.enforce' => false]);
        app(RestoreEntryRevision::class)->handle($version->fresh(), $member);
        expect(pubCheckBody($post)[0]['props']['heading'])->toBe('MST '.PUBCHECK_SLOT);
    });
});

it('never takes another site\'s form, category or shared block for one of this site\'s', function (): void {
    $siteId = StorefrontCards::site();
    $other = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    $shared = app(Tenancy::class)->enter($other, function (): ContentBlock {
        Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']);

        return ContentBlock::query()->create(['key' => 'chan-trang', 'name' => 'Chân trang', 'region' => 'inline', 'status' => 'published']);
    });
    $post = pubCheckPost($siteId, [
        ['type' => 'form', 'props' => ['form_key' => 'bao-gia']],
        ['type' => 'reusable_ref', 'props' => ['block' => strtoupper($shared->ulid)]],
    ]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        expect(collect(app(PublishChecklist::class)->errors(PublishChecklist::bodiesOf($post->fresh())))->pluck('index')->all())->toBe([0, 1]);
    });
});

it('refuses nothing while the check is switched off, as shipped, and still shows its list in the builder', function (): void {
    // the value config/cms.php ships with, not one set by the test
    $shipped = (require base_path('config/cms.php'))['publish_check']['enforce'];
    expect($shipped)->toBeFalse();
    config(['cms.publish_check.enforce' => $shipped]);

    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $member);
    $live = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí')], 'published', $member);
    $due = pubCheckPost($siteId, [pubCheckCta('MST '.PUBCHECK_SLOT)], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $live, $due, $member): void {
        // «Đăng» with a sample text goes through
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $member);
        expect($post->fresh()->status)->toBe('published');

        // «Cập nhật» of live content with a placeholder is written
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $live->ulid])
            ->set('blocks', [pubCheckCta('MST '.PUBCHECK_SLOT)])
            ->call('publish')
            ->assertSet('refusal', null);
        expect(pubCheckBody($live)[0]['props']['heading'])->toBe('MST '.PUBCHECK_SLOT);

        // the builder still lists what should be fixed, its count on the tab
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('openBuilder')
            ->assertSeeHtml('data-pf="err"')
            ->assertSeeHtml('data-pf-badge=')
            ->assertSee(__('entries.pf.badge_view', ['label' => __('entries.pf.badge_err', ['n' => 1])]));

        $due->forceFill(['status' => 'scheduled', 'published_at' => now()->addMinute()])->save();
    });
    $this->travel(2)->minutes();

    // a due post holding an error is published on time
    $this->artisan('entries:publish-due')->assertSuccessful()->expectsOutputToContain('0 entr(y/ies) not published because their content still holds');
    app(Tenancy::class)->enter($siteId, fn () => expect($due->fresh()?->status)->toBe('published'));
});

it('counts on when a site or the list of websites cannot be read, says the count is incomplete, prints no exception text and exits 0', function (): void {
    $siteId = StorefrontCards::site();
    pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], 'published', pubCheckMember($siteId));
    $secret = 'select body from entry_translations where title = \'Bí mật của khách\'';
    Exceptions::fake();

    // a site cannot be read: its reads fail while the command runs (a database error quotes SQL and values)
    $failing = 'entry_translations';
    DB::listen(function ($query) use (&$failing, $secret): void {
        if ($failing !== null && str_contains($query->sql, $failing)) {
            throw new RuntimeException($secret);
        }
    });
    $this->artisan('cms:count-publish-blocked', ['--list' => true])
        ->expectsOutput('INCOMPLETE: Refused at their next update: 0 post(s), 0 page(s) of 0 live. Nothing was changed.')
        ->expectsOutput("Site {$siteId}: could not be read (RuntimeException).")
        ->expectsOutput('1 site(s) could not be read and are not in the count.')
        ->doesntExpectOutputToContain('Bí mật của khách')
        ->doesntExpectOutputToContain('select body')
        ->assertSuccessful();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === $secret);

    // the list of websites cannot be read
    $failing = 'from "sites"';
    $this->artisan('cms:count-publish-blocked')
        ->expectsOutput('INCOMPLETE: Refused at their next update: 0 post(s), 0 page(s) of 0 live. Nothing was changed.')
        ->expectsOutput('The list of websites could not be read (RuntimeException): no website was counted.')
        ->doesntExpectOutputToContain('Bí mật của khách')
        ->assertSuccessful();
    Exceptions::assertReportedCount(2);

    // a log that cannot be written (the handler throws the exception back) changes neither the exit nor the output
    Exceptions::fake()->throwOnReport();
    $this->artisan('cms:count-publish-blocked')
        ->expectsOutput('The list of websites could not be read (RuntimeException): no website was counted.')
        ->doesntExpectOutputToContain('Bí mật của khách')
        ->assertSuccessful();
    $failing = null;

    // read in full, the line says nothing more
    $this->artisan('cms:count-publish-blocked')
        ->expectsOutputToContain('Refused at their next update: 1 post(s), 0 page(s) of ')
        ->doesntExpectOutputToContain('INCOMPLETE')
        ->assertSuccessful();
});

it('refuses publishing a shared block that holds an error, and writing one onto a published block', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId, [...PUBCHECK_PUBLISHER, 'settings.manage', 'menus.manage', 'blocks.manage']);
    Gate::before(static fn (User $user): ?bool => $user->is($member) ? true : null);

    app(Tenancy::class)->enter($siteId, function () use ($member): void {
        $block = app(CreateContentBlock::class)->handle($member, 'Dải kêu gọi', ContentBlock::DEFAULT_REGION);
        $save = static fn (array $blocks) => app(SaveContentBlockBody::class)->handle($member, $block->refresh(), 'vi', $blocks, ContentBlockVersion::current($block->refresh()));

        $save([pubCheckCta(PUBCHECK_SAMPLE)]);   // a draft: never refused
        expect(fn () => app(PublishContentBlock::class)->handle($member, $block->refresh()))->toThrow(PublishBlockedException::class)
            ->and($block->refresh()->status)->toBe(ContentBlock::DRAFT);
        Livewire::actingAs($member)->test(Library::class)->call('publish', $block->ulid)
            ->assertSet('toastMsg', fn (string $said): bool => str_starts_with($said, 'Chưa đăng được. Nội dung dựng còn 1 lỗi phải sửa: ') && str_contains($said, PUBCHECK_SAMPLE));

        $save([pubCheckCta('Xưởng cơ khí An Phú')]);
        app(PublishContentBlock::class)->handle($member, $block->refresh());
        expect($block->refresh()->status)->toBe(ContentBlock::PUBLISHED)
            ->and(fn () => $save([pubCheckCta('Gọi [Mã số doanh nghiệp]')]))->toThrow(PublishBlockedException::class);
        app(PublishContentBlock::class)->handle($member, $block->refresh(), false);   // off the website: always allowed
        expect($block->refresh()->status)->toBe(ContentBlock::DRAFT);
    });
});

it('passes over in a bulk publish the posts that still hold an error, saying how many, and publishes the others', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $bad = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], author: $member);
    $good = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí An Phú')], author: $member);

    app(Tenancy::class)->enter($siteId, function () use ($bad, $good, $member): void {
        Livewire::actingAs($member)->test(Index::class)
            ->set('selected', [$bad->ulid, $good->ulid])->call('bulkPublish')
            ->assertDispatched('bs-toast', text: __('entries.bulk_published', ['count' => 1]).' '.__('entries.bulk_blocked', ['count' => 1]));
        expect($bad->fresh()->status)->toBe('draft')->and($good->fresh()->status)->toBe('published');
    });
});

it('brings a live post back from the Trash as it was, its next update refused instead', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId, [...PUBCHECK_PUBLISHER, 'entries.delete.any']);
    $post = pubCheckPost($siteId, [pubCheckCta(PUBCHECK_SAMPLE)], 'published', $member);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        $post->delete();
        Livewire::actingAs($member)->test(Index::class)->call('restore', $post->ulid);
        expect($post->fresh()?->trashed())->toBeFalse()
            ->and(fn () => PublishBlockedException::guardLive($post->fresh(), 'vi', [pubCheckCta(PUBCHECK_SAMPLE)]))->toThrow(PublishBlockedException::class);
    });
});

/** «Danh sách bài» naming its category by key, as the builder stores it. */
function pubCheckGrid(string $key): array
{
    return ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $key]];
}

it('finds the category of «Danh sách bài» by its key as the block does: in the block\'s language, on this website only, else by the old slug', function (): void {
    $siteId = StorefrontCards::site();
    $other = StorefrontCards::site('Xưởng Khác', 'khac.platform.test');
    $theirs = app(Tenancy::class)->enter($other, fn (): string => Cast::string(StorefrontCards::news()->fresh()?->ulid));
    $ours = app(Tenancy::class)->enter($siteId, fn (): string => Cast::string(StorefrontCards::news()->fresh()?->ulid));
    expect($ours)->toHaveLength(26)->and($theirs)->toHaveLength(26)->not->toBe($ours);
    $blocks = [
        pubCheckGrid($ours),
        pubCheckGrid('01JZZZZZZZZZZZZZZZZZZZZZZZ'),   // deleted
        pubCheckGrid($theirs),
        ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc']],
    ];
    $post = pubCheckPost($siteId, $blocks, more: ['en' => [pubCheckGrid($ours)]]);

    app(Tenancy::class)->enter($siteId, function () use ($post): void {
        pubCheckNewsSection();
        $errors = app(PublishChecklist::class)->errors(PublishChecklist::bodiesOf($post->fresh()));
        // the category has no English name, so the English block shows nothing
        expect(array_map(static fn (array $e): string => $e['locale'].':'.$e['index'], $errors))->toBe(['vi:1', 'vi:2', 'en:0']);
    });
});

it('reads a category of the documents section, and the addresses of it and its posts, as missing while the plan leaves the section out', function (): void {
    $siteId = StorefrontCards::site();
    $plan = static fn (bool $on) => DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    $found = static fn (): array => app(Tenancy::class)->enter($siteId, function (): array {
        $root = Taxonomy::query()->findOrFail(ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id);
        $link = static fn (string $path): array => ['type' => 'cta', 'props' => ['heading' => 'Xem', 'button_label' => 'Xem', 'button_url' => $path]];

        return array_map(
            static fn (array $i): string => $i['level'].':'.$i['index'],
            app(PublishChecklist::class)->check(['vi' => [pubCheckGrid($root->ulid), $link('/van-ban'), $link('/tin-tuc'), $link('/van-ban/quyet-dinh-15')]]),
        );
    });

    $plan(true);
    app(Tenancy::class)->enter($siteId, function (): void {
        app(OpenLegalDocumentSection::class)->handle();
        $root = Taxonomy::query()->findOrFail(ContentSection::query()->where('key', LegalDocumentSection::KEY)->sole()->taxonomy_id);
        StorefrontCards::post($root, 'Quyết định số 15', 'quyet-dinh-15');
    });
    $open = $found();
    $plan(false);

    expect($open)->not->toContain('err:0')->not->toContain('warn:1')->not->toContain('warn:3')
        ->and(array_values(array_diff($found(), $open)))->toBe(['err:0', 'warn:1', 'warn:3']);
});

/** A live page or post of $siteId in vi and en, both holding an error. */
function pubCheckTwoBadLanguages(int $siteId, string $kind, User $member): Entry
{
    $bad = [pubCheckCta('Gọi '.PUBCHECK_SLOT)];

    // before entering the site: the helper enters it itself, and leaves it
    $post = $kind === 'post' ? pubCheckPost($siteId, $bad, 'published', $member, ['en' => $bad]) : null;

    return app(Tenancy::class)->enter($siteId, function () use ($kind, $member, $bad, $post): Entry {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => true, 'is_default' => false]);
        if ($post !== null) {
            $entry = $post;
            $entry->translations()->update(['status' => 'published']);

            return $entry->refresh();
        }
        config(['cms.publish_check.enforce' => false]);
        // a website has its Home page from the start
        $entry = $kind === 'home'
            ? Entry::query()->whereHas('translations', fn ($q) => $q->where('slug', PathBuilder::HOME_SLUG))->firstOrFail()
            : Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        foreach (['vi' => 'Trang', 'en' => 'Page'] as $locale => $title) {
            $entry->translations()->updateOrCreate(['locale' => $locale], ['title' => $title, 'status' => 'draft', 'body' => ['blocks' => $bad],
                'slug' => $kind === 'home' ? PathBuilder::HOME_SLUG : 'trang-'.$locale]);
        }
        app(PublishEntry::class)->handle($entry->fresh(), 'vi', $member);
        app(PublishEntry::class)->handle($entry->fresh(), 'en', $member);
        config(['cms.publish_check.enforce' => true]);

        return $entry->refresh();
    });
}

it('lets two live languages that both hold an error be corrected one after the other', function (string $kind): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $entry = pubCheckTwoBadLanguages($siteId, $kind, $member);

    app(Tenancy::class)->enter($siteId, function () use ($entry, $member): void {
        expect($entry->translations()->where('status', 'published')->count())->toBe(2);
        $open = static fn (string $locale) => Livewire::withQueryParams(['locale' => $locale])->actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid]);

        // the language written is still judged
        $open('vi')->set('blocks', [pubCheckCta('Gọi ngay '.PUBCHECK_SLOT)])->call('save')->assertSet('refusal.title', __('entries.pf.dlg_title'));
        // «Cập nhật», then the other language
        $open('vi')->set('blocks', [pubCheckCta('Xưởng cơ khí An Phú')])->call('publish')->assertHasNoErrors()->assertSet('refusal', null);
        $open('en')->set('blocks', [pubCheckCta('An Phu workshop')])->call('save')->assertHasNoErrors()->assertSet('refusal', null);

        expect(pubCheckBody($entry)[0]['props']['heading'])->toBe('Xưởng cơ khí An Phú')
            ->and(pubCheckBody($entry, 'en')[0]['props']['heading'])->toBe('An Phu workshop');
    });
})->with(['post', 'page', 'home']);

it('saves a new title of a clean language, and applies a change to it, while another live language holds an error', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí An Phú')], 'published', $member, ['en' => [pubCheckCta('Call '.PUBCHECK_SLOT)]]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => true, 'is_default' => false]);
        $post->translations()->update(['status' => 'published']);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('title', 'Giới thiệu xưởng An Phú')->call('publish')->assertHasNoErrors()->assertSet('refusal', null);
        expect($post->translations()->where('locale', 'vi')->value('title'))->toBe('Giới thiệu xưởng An Phú');

        $change = app(SaveEntryDraft::class)->handle($post->fresh(), $member, 'vi', ['title' => 'Xưởng An Phú', 'body' => ['blocks' => [pubCheckCta('Gia công chính xác')]]]);
        app(ApplyEntryDraft::class)->handle($post->fresh(), $member, $change->fresh()->version());
        expect($post->translations()->where('locale', 'vi')->value('title'))->toBe('Xưởng An Phú');
    });
});

it('lets a published shared block be corrected one language after the other', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId, [...PUBCHECK_PUBLISHER, 'settings.manage', 'menus.manage', 'blocks.manage']);
    Gate::before(static fn (User $user): ?bool => $user->is($member) ? true : null);

    app(Tenancy::class)->enter($siteId, function () use ($member): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => true, 'is_default' => false]);
        $block = app(CreateContentBlock::class)->handle($member, 'Dải kêu gọi', ContentBlock::DEFAULT_REGION);
        $save = static fn (string $locale, string $heading) => app(SaveContentBlockBody::class)
            ->handle($member, $block->refresh(), $locale, [pubCheckCta($heading)], ContentBlockVersion::current($block->refresh()));
        config(['cms.publish_check.enforce' => false]);
        $save('vi', 'Gọi '.PUBCHECK_SLOT);
        $save('en', 'Call '.PUBCHECK_SLOT);
        app(PublishContentBlock::class)->handle($member, $block->refresh());
        config(['cms.publish_check.enforce' => true]);

        expect(fn () => $save('vi', 'Gọi ngay '.PUBCHECK_SLOT))->toThrow(PublishBlockedException::class);
        $save('vi', 'Xưởng cơ khí An Phú');
        $save('en', 'An Phu workshop');
        expect($block->translations()->get()->map(fn ($t): string => $t->body['blocks'][0]['props']['heading'])->sort()->values()->all())
            ->toBe(['An Phu workshop', 'Xưởng cơ khí An Phú']);
    });
});

it('lists a text page from the text being typed, before it is saved', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);

    app(Tenancy::class)->enter($siteId, function () use ($member): void {
        // a page: a post written as text has no builder
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $member->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Điều khoản', 'slug' => 'dieu-khoan', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openBuilder')
            ->assertSet('prose', true)
            ->set('bodyHtml', '<p>Mã số thuế '.PUBCHECK_SLOT.'</p>')
            ->assertSeeHtml('data-pf="err"')
            ->set('bodyHtml', '<p>Mã số thuế 0100109106</p>')
            ->assertSeeHtml('data-pf="ok"');
    });
});

it('judges a language already published when it goes back up with a page that is off the website', function (): void {
    $siteId = StorefrontCards::site();
    $member = pubCheckMember($siteId);
    $post = pubCheckPost($siteId, [pubCheckCta('Xưởng cơ khí An Phú')], author: $member, more: ['en' => [pubCheckCta('Call '.PUBCHECK_SLOT)]]);

    app(Tenancy::class)->enter($siteId, function () use ($post, $member): void {
        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => true, 'is_default' => false]);
        $post->translations()->where('locale', 'en')->update(['status' => 'published']);

        expect(fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $member))->toThrow(PublishBlockedException::class)
            ->and($post->fresh()->status)->toBe('draft');
    });
});

it('judges a workflow move of a live page by what it puts up: nothing when it stays live, all of it when it leaves for review', function (string $stage, string $move, bool $refused): void {
    $siteId = StorefrontCards::site();
    $approver = pubCheckMember($siteId, [...PUBCHECK_AUTHOR, 'entries.edit.any', 'entries.review', 'entries.approve']);
    $post = pubCheckPost($siteId, [pubCheckCta('Gọi '.PUBCHECK_SLOT)], 'published');

    app(Tenancy::class)->enter($siteId, function () use ($post, $approver, $stage, $move, $refused): void {
        app(InstantiateWorkflow::class)->handle('admin_approval', pubCheckNewsSection(), active: true);
        // a live post whose stored stage is behind its status, so that either move is open to it
        $post->forceFill(['workflow_state' => $stage])->save();

        $go = fn () => app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $approver, $move);
        if ($refused) {
            expect($go)->toThrow(PublishBlockedException::class);
        } else {
            $go();
        }
        expect($post->fresh()->workflow_state)->toBe($refused ? $stage : 'published')
            ->and($post->fresh()->status)->toBe('published');
    });
})->with([
    'stays live' => ['pending', 'approve', false],
    'leaves the website for review' => ['draft', 'submit', true],
]);

it('reminds of a "view all" button that has its words and no link, as of every other button', function (): void {
    $siteId = StorefrontCards::site();

    app(Tenancy::class)->enter($siteId, function (): void {
        $told = static fn (array $link): array => array_column(app(PublishChecklist::class)->check(['vi' => [['type' => 'entry_grid', 'props' => ['view_all_label' => 'Tất cả'] + $link]]]), 'text');
        $reminder = __('entries.pf.button', ['block' => __('entries.block.entry_grid'), 'label' => 'Tất cả']);

        expect($told([]))->toContain($reminder)
            ->and($told(['view_all_url' => '/tin-tuc']))->not->toContain($reminder)
            ->and($told(['view_all_url_do' => ['k' => 'tel', 'phone' => '0915668383']]))->not->toContain($reminder);

        foreach (['https://example.com/a', '#bao-gia', 'tel:0915668383', 'mailto:a@b.vn'] as $drawn) {
            expect($told(['view_all_url' => $drawn]))->not->toContain($reminder);
        }
        // an address the page draws no button for
        foreach (['www.example.com', 'lien-he', 'sms:0915668383', 'zalo:0915668383', 'mailto:', 'javascript:alert(1)', '//evil.example', '#'] as $undrawn) {
            expect($told(['view_all_url' => $undrawn]))->toContain($reminder);
        }

        // the other buttons draw such an older address, so nothing is said of them
        foreach (['www.example.com', 'lien-he', 'sms:0915668383'] as $older) {
            $texts = array_column(app(PublishChecklist::class)->check(['vi' => [pubCheckCta('Xưởng', ['button_label' => 'Xem', 'button_url' => $older])]]), 'text');
            expect($texts)->not->toContain(__('entries.pf.button', ['block' => __('entries.block.cta'), 'label' => 'Xem']));
        }
    });
});
