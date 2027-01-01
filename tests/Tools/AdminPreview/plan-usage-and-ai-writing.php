<?php

use App\Modules\Admin\Jobs\EditTextStep;
use App\Modules\Admin\Livewire\Entries\AiPostWriter;
use App\Modules\Admin\Livewire\Entries\AiTextUpgrade;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Settings\PlanUsage;
use App\Modules\Admin\Livewire\Settings\PlanUsageLog;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageLog;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // «Gói & mức dùng»: the plan card and, with an AI provider set up, the words left
    $this->flushSession();
    config(['ai.providers.anthropic.key' => 'preview-placeholder-not-a-key']);
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/plan-usage')->assertOk()->getContent();
    expect($html)->toContain('data-pu-limit="storage"')->toContain('data-pu-words="ok"');
    file_put_contents($dir.'/plan-usage.html', $html);
    // the same on a named plan, nearly out of words and then out of them; the plan and the use are taken back after
    $puPlans = DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->pluck('plan_id', 'id')->all();
    $puPlan = DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'preview-usage', 'name' => 'Khởi nghiệp', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['ai.words_monthly' => 20000, 'workflow.editorial' => true, 'locales.max' => 5] as $key => $value) {
        DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $puPlan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => $puPlan]);
    foreach (['low' => 0.85, 'out' => 0.15] as $state => $part) {
        app(Tenancy::class)->enter(1, function () use ($part): void {
            $quota = app(AiWordQuota::class);
            $limit = $quota->state()['limit'];
            $ulid = (string) Str::ulid();
            app(AiUsageLedger::class)->settle(new AiAttempt(ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 0,
                keyId: null, status: 'ok', period: $quota->period(), book: 'words', units: (int) ceil($limit * $part), limit: $limit));
        });
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/plan-usage')->assertOk()->getContent();
        expect($html)->toContain('data-pu-words="'.$state.'"');
        file_put_contents($dir.'/plan-usage-'.$state.'.html', $html);
    }
    // what is read after the first paint (the component swapped into its page), the notices, a block that
    // cannot be read, and the log with two pages, then with a filter nothing matches
    $puSwap = function (string $name, string $path, Closure $component) use ($dir, $owner): void {
        $this->flushSession();
        $page = HTMLDocument::createFromString((string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent(), LIBXML_NOERROR);
        $part = HTMLDocument::createFromString('<!doctype html><body>'.app(Tenancy::class)->enter(1, function () use ($component): string {
            $screen = $component();
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        }), LIBXML_NOERROR);
        $was = null;
        foreach ($page->querySelectorAll('div') as $div) {
            if (preg_match('/"name":"[^"]*plan-usage(-log)?"/', (string) $div->getAttribute('wire:snapshot')) === 1) {
                $was = $div;
                break;
            }
        }
        $now = $part->body?->firstElementChild;
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    };
    $puRuns = static function (int $units, string $task, int $times): void {
        foreach (range(1, $times) as $n) {
            DB::connection('pgsql_admin')->table('ai_usage_events')->insert(['ulid' => $ulid = (string) Str::ulid(), 'site_id' => 1, 'tenant_id' => 1, 'request_ulid' => $ulid,
                'attempt' => 1, 'task' => $task, 'channel_id' => 0, 'status' => 'ok', 'book' => 'words', 'units_charged' => $units + $n, 'created_at' => now()->subMinutes(7 * $n)->max(now('UTC')->startOfMonth())]);   // the ledger has no table for an earlier month here
        }
    };
    $puLoaded = static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsage::class)->call('load');
    $puUnsold = DB::connection('pgsql_admin')->table('plans')->where('is_active', false)->pluck('id')->all();
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $puUnsold)->update(['is_active' => true]);
    DB::connection('pgsql_admin')->table('plan_features')->where('plan_id', $puPlan)->where('feature_key', 'ai.words_monthly')->update(['value' => '15000']);
    $puSwap('plan-usage-over', '/admin/settings/plan-usage', $puLoaded);
    resetAiLedger();
    $puSwap('plan-usage-empty', '/admin/settings/plan-usage', $puLoaded);
    $puRuns(1010, 'translate', 3);
    $puRuns(28, 'seo_pair', 21);
    $puRuns(12, 'label', 1);
    $puSwap('plan-usage-loaded', '/admin/settings/plan-usage', $puLoaded);
    $puSwap('plan-usage-log', '/admin/settings/plan-usage/log', static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsageLog::class));
    DB::connection('pgsql_admin')->table('ai_usage_events')->where('task', 'seo_pair')->delete();
    $puSwap('plan-usage-log-empty', '/admin/settings/plan-usage/log', static fn (): Testable => Livewire::actingAs($owner)->test(PlanUsageLog::class)->call('pick', 'seo_pair'));
    app()->bind(AiUsageLog::class, static fn (): never => throw new RuntimeException('preview: the usage log cannot be read'));
    $puSwap('plan-usage-failed', '/admin/settings/plan-usage', $puLoaded);
    app()->offsetUnset(AiUsageLog::class);
    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    $puTenantPlan = DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('plan_id');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    config(['bs-ai.words_monthly' => 0]);
    $puSwap('plan-usage-none', '/admin/settings/plan-usage', $puLoaded);
    config(['bs-ai.words_monthly' => 20000]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $puTenantPlan]);
    // on the free plan, for the account owner while a further website may be ordered: the button in the websites' row
    $puTenant = DB::connection('pgsql_admin')->table('tenants')->where('id', 1);
    $puOwner = (clone $puTenant)->value('owner_user_id');
    $puOrdering = DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY);
    $puSwitch = (clone $puOrdering)->value('value');
    $puFree = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'pu-new-website', 'name' => 'Dùng thử', 'is_active' => false, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $puFree, 'feature_key' => 'sites.max', 'value' => '50']);
    (clone $puTenant)->update(['plan_id' => $puFree, 'owner_user_id' => $owner->id]);
    DB::connection('pgsql_admin')->table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $puSwap('plan-usage-new-website', '/admin/settings/plan-usage', $puLoaded);
    // on a paid plan: a row of its own, for the account owner and for any other
    (clone $puTenant)->update(['plan_id' => $puPlan]);
    $puSwap('plan-usage-further', '/admin/settings/plan-usage', $puLoaded);
    $puOther = User::factory()->create();
    (clone $puTenant)->update(['owner_user_id' => $puOther->id]);
    $puSwap('plan-usage-further-ask', '/admin/settings/plan-usage', $puLoaded);
    (clone $puTenant)->update(['plan_id' => $puTenantPlan, 'owner_user_id' => $puOwner]);
    DB::connection('pgsql_admin')->table('users')->where('id', $puOther->id)->delete();
    $puSwitch === null ? (clone $puOrdering)->delete() : (clone $puOrdering)->update(['value' => $puSwitch]);
    DB::connection('pgsql_admin')->table('plan_features')->where('plan_id', $puFree)->delete();
    DB::connection('pgsql_admin')->table('plans')->where('id', $puFree)->delete();
    foreach (['over' => 'data-pu-notice="over"', 'empty' => 'data-pu-uses-empty', 'loaded' => 'data-pu-use="other"', 'log' => 'data-pu-older', 'log-empty' => 'data-pu-empty',
        'failed' => 'data-pu-notice="failed-uses"', 'none' => 'data-pu-notice="none"', 'new-website' => 'data-pu-new-website', 'further' => 'data-pu-further="order"', 'further-ask' => 'data-pu-further="owner_only"'] as $state => $mark) {
        expect((string) file_get_contents($dir.'/plan-usage-'.$state.'.html'))->toContain($mark);
    }
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $puUnsold)->update(['is_active' => false]);
    foreach ($puPlans as $id => $planId) {
        DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update(['plan_id' => $planId]);
    }
    DB::connection('pgsql_admin')->table('plans')->where('id', $puPlan)->delete();
    resetAiLedger();
    config(['ai.providers.anthropic.key' => null]);
    // the post writer's panel, open over a page: the brief, no writer in the plan, the outline, a post being
    // written, one written out, and one that stopped at a fault
    config(['ai.providers.anthropic.key' => 'preview-only', 'bs-ai.write_post.enabled' => true]);
    $awBrief = new PostBrief(kind: PostKind::Guide, audience: PostAudience::Retail, tone: PostTone::Professional, length: PostLength::Medium, topic: 'Cách chọn thép làm khung nhà xưởng', language: 'vi');
    $awOutline = new PostOutline([
        new PostOutlineRow('Tóm tắt nhanh', '', [], 60, PostExtra::Summary),
        new PostOutlineRow('Vì sao nên chọn thép hình cho nhịp lớn?', 'Thép hình hợp với nhịp nào?', ['Khả năng chịu tải', 'Giá theo tấn'], 220),
        new PostOutlineRow('Bảng so sánh', '', [], 120, PostExtra::Table),
    ]);
    $awTexts = [
        new WrittenSection([new PostBlock(PostBlockKind::Summary, items: ['Thép hình hợp với nhịp trên 18 m.', 'Thép hộp nhẹ và rẻ hơn cho nhà xưởng nhỏ.'])], []),
        new WrittenSection([new PostBlock(PostBlockKind::Definition, 'Thép hình giữ độ cứng trên nhịp dài nên khung ít võng.'), new PostBlock(PostBlockKind::Paragraph, 'Giá khoảng 18.500 đồng mỗi kg, tùy mác thép.')], [new PostFigure(FigureKind::Price, '18.500 đồng', 1)]),
        new WrittenSection([new PostBlock(PostBlockKind::Table, head: ['Loại', 'Nhịp', 'Bảo trì'], rows: [['Thép hình', 'Trên 18 m', '5 năm'], ['Thép hộp', 'Dưới 12 m', '3 năm']])], []),
    ];
    // $then: what is pressed once the draft is open
    $awShot = function (string $state, string $mark, ?AiPostDraftStatus $status = null, int $written = 0, ?Closure $then = null, ?User $by = null) use ($dir, $owner, $awBrief, $awOutline, $awTexts): void {
        DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
        DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
        DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode(! str_starts_with($state, 'plan')), 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
        app()->forgetScopedInstances();
        $this->flushSession();
        $page = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content')->assertOk()->getContent();
        $panel = app(Tenancy::class)->enter(1, function () use ($owner, $by, $status, $written, $then, $awBrief, $awOutline, $awTexts): string {
            if ($status !== null) {
                $outline = $awOutline->toStorage();
                (new AiPostDraft(['ulid' => (string) Str::ulid(), 'site_id' => 1, 'user_id' => $owner->id, 'entry_id' => null, 'locale' => 'vi']))->put([
                    'status' => $status, 'run' => 1, 'step' => $written < 3 ? 'row:'.$written : 'finish', 'step_started_at' => $status->isActive() ? now()->toImmutable() : null,
                    'error_code' => $status === AiPostDraftStatus::Failed ? 'answer' : null, 'words_charged' => 120 + $written * 700, 'brief' => $awBrief->toStorage(),
                    'outline_written' => ['outline' => $outline, 'to_read' => []], 'outline' => $outline,
                    'sections' => array_map(static fn (WrittenSection $text): array => $text->toStorage(), array_slice($awTexts, 0, $written)),
                    'finish' => $written < 3 ? null : (new WrittenFinish(['Chọn thép làm khung nhà xưởng: 5 điều cần biết', 'Thép hình hay thép hộp?', 'Khung nhà xưởng bền 30 năm'], 'So sánh thép hình và thép hộp theo nhịp, giá và bảo trì.'))->toStorage(),
                ]);
            }
            $screen = Livewire::actingAs($by ?? $owner)->test(AiPostWriter::class, ['ulid' => null, 'locale' => 'vi', 'title' => 'Cách chọn thép làm khung nhà xưởng', 'category' => null, 'filled' => []])->call('open');
            $screen = $status === null ? $screen : $screen->call('resumeDraft');
            $screen = $then === null ? $screen : $then($screen);
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        });
        expect($panel)->toContain($mark);
        file_put_contents($dir.'/ai-writer-'.$state.'.html', str_replace('</main>', $panel.'</main>', $page));
    };
    $awShot('brief', 'id="aw-topic"');
    $awShot('plan', 'data-aw-card="plan"');
    $awWriter = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($awWriter, 'writer-preview', ['entries.view', 'entries.create', 'entries.edit.any']));
    $awShot('plan-ask', 'data-aw-ask-plan', then: static fn (Testable $screen): Testable => $screen->call('askForPlan')->assertSet('told', true), by: $awWriter);
    // the screens after this one have the members, the log and the bell they had
    DB::connection('pgsql_admin')->table('audit_logs')->where('actor_id', $awWriter->id)->delete();
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_type', User::class)->where('model_id', $awWriter->id)->delete();
    DB::connection('pgsql_admin')->table('roles')->where('site_id', 1)->where('name', 'writer-preview')->delete();
    DB::connection('pgsql_admin')->table('site_notifications')->where('kind', AskToUpgrade::KIND)->delete();
    DB::connection('pgsql_admin')->table('users')->where('id', $awWriter->id)->delete();
    $awShot('outline', 'data-aw-row', AiPostDraftStatus::Outlined);
    $awShot('writing', 'data-aw-state="writing"', AiPostDraftStatus::Writing, 2);
    $awShot('done', 'data-aw-main', AiPostDraftStatus::Done, 3);
    $awShot('fault', 'data-aw-state="fault"', AiPostDraftStatus::Failed, 1);
    // the checks: the free question under way, answered, and one that could not be looked at. Its job is never run.
    Queue::fake([EditTextStep::class]);
    config(['bs-ai.rewrite.enabled' => true, 'bs-ai.check.enabled' => true]);
    $awCheck = static fn (?array $answer): Closure => static function (Testable $screen) use ($answer): Testable {
        $screen->call('openCheck', $screen->get('seen'));
        if ($answer !== null) {
            DB::table('ai_text_runs')->where('site_id', 1)->update($answer);   // the run stands in this same transaction
            $screen->call('poll');
        }

        return $screen;
    };
    $awShot('check-looking', 'data-aw-is="looking"', AiPostDraftStatus::Done, 3, $awCheck(null));
    $awShot('check-done', 'data-aw-criterion="intent" data-aw-is="ok"', AiPostDraftStatus::Done, 3, $awCheck(['status' => 'done', 'results' => json_encode([['unanswered' => [], 'strays' => [], 'call' => 'real', 'call_passage' => null]])]));
    $awShot('check-mixed', 'data-aw-criterion="intent" data-aw-is="failed"', AiPostDraftStatus::Done, 3, $awCheck(['status' => 'failed', 'error_code' => 'answer']));
    DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
    config(['bs-ai.rewrite.enabled' => false, 'bs-ai.check.enabled' => false]);
    // the post editor with the writer's button, and after its draft went into the form: «Hoàn tác bản AI» at each part
    $awPost = app(Tenancy::class)->enter(1, function (): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Thép nhà xưởng', 'slug' => 'thep-nha-xuong-ai', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry->ulid;
    });
    $awShot('done', 'data-aw-main', AiPostDraftStatus::Done, 3);
    $awEditor = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$awPost.'/edit')->assertOk()->getContent();
    expect($awEditor)->toContain('id="entry-ai-write"');
    file_put_contents($dir.'/post-editor-ai-writer.html', $awEditor);
    $awFilled = app(Tenancy::class)->enter(1, function () use ($owner, $awPost): string {
        $entry = Entry::query()->where('ulid', $awPost)->firstOrFail();
        $draft = AiPostDraft::query()->where('user_id', $owner->id)->firstOrFail();
        $draft->put(['entry_id' => $entry->id]);

        $editor = Livewire::actingAs($owner)->test(Editor::class, ['ulid' => $awPost])->call('openWriter');

        return $editor
            ->dispatch('ai-writer-insert', no: 1, draft: ['ulid' => $draft->ulid, 'run' => 1, 'status' => 'done', 'words_charged' => 2220],
                parts: ['title' => ['mode' => 'replace', 'at' => 0], 'excerpt' => ['mode' => 'replace'], 'body' => ['mode' => 'replace']], saw: $editor->viewData('aiWriter')['marks'])->html();
    });
    expect($awFilled)->toContain('data-ai-undo="title"', 'data-ai-undo="excerpt"', 'data-ai-undo="body"');
    file_put_contents($dir.'/post-editor-ai-writer-inserted.html', (string) preg_replace('~<main\b([^>]*)>.*</main>~s', '<main$1>'.str_replace(['\\', '$'], ['\\\\', '\\$'], $awFilled).'</main>', $awEditor, 1));
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $awPost)->firstOrFail()->forceDelete());
    DB::connection('pgsql_admin')->table('ai_post_drafts')->delete();
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->delete();
    app()->forgetScopedInstances();
    // the box that improves a text, over the editor of a post with one: its choice, a run waiting, under way, done, with a
    // job that failed and a passage typed over since, found again when it ended while the box was closed, and without the plan
    config(['bs-ai.rewrite.enabled' => true]);
    $upFeature = static function (bool $on): void {
        DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
        app()->forgetScopedInstances();
    };
    $upFeature(true);
    $upOld = 'Bể tự hoại nên được hút định kỳ để tránh đầy tràn, nghẹt đường ống và mùi hôi quay ngược vào nhà vệ sinh của gia đình trong những ngày mưa.';
    $upNew = 'Nhà vệ sinh thoát chậm, có mùi ngược? Đó là lúc bể tự hoại cần được hút.';
    $upHtml = '<p>'.$upOld.'</p><h2>Khi nào cần hút</h2><p>Khi bồn cầu thoát chậm, có mùi hoặc nước dâng lên, bạn nên gọi thợ kiểm tra bể trong tuần, đừng chờ tới lúc tràn.</p><p>Gia đình bốn người nên hút ba năm một lần.</p>';
    $upPost = app(Tenancy::class)->enter(1, function () use ($upHtml): string {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Hút bể tự hoại', 'slug' => 'hut-be-tu-hoai-ai', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'richtext_html', 'props' => ['html' => $upHtml]]]]]);

        return $entry->ulid;
    });
    $upPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/content/'.$upPost.'/edit')->assertOk()->getContent();
    expect($upPage)->toContain('wire:click="openBodyAi"');
    $upPart = static fn (string $state, int $charged = 0): array => ['read' => [], 'change' => [1], 'words' => 40, 'held' => 240, 'state' => $state, 'error' => $state === 'failed' ? 'answer' : null, 'charged' => $charged];
    $upJob = static fn (string $key, string $state, int $charged = 0): array => ['key' => $key, 'ask' => ['instruction' => $key], 'parts' => [$upPart($state, $charged)], 'too_long' => []];
    $upChange = static fn (string $job, string $was, string $now, string $place, string $action = 'replace', string $mark = 'x'): array => ['job' => $job, 'action' => $action, 'place' => $place, 'mark' => $mark, 'heading' => false, 'was' => $was, 'now' => $now, 'text' => $now, 'markup' => false, 'words' => 16, 'to_read' => [], 'lost' => [], 'kept' => true];
    $upShot = function (string $state, string $mark, ?string $status = null, array $jobs = [], array $changes = [], array $answer = []) use ($dir, $owner, $upPost, $upPage, $upHtml, $upFeature): void {
        DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
        $upFeature($state !== 'plan');
        $this->flushSession();
        $box = app(Tenancy::class)->enter(1, function () use ($owner, $upPost, $upHtml, $state, $status, $jobs, $changes, $answer): string {
            $at = $status === null ? null : ['ulid' => (string) Str::ulid(), 'run' => 1, 'status' => $status, 'words_charged' => array_sum(array_map(static fn (array $job): int => $job['parts'][0]['charged'], $jobs))];
            if ($at !== null) {
                (new AiTextRun(['site_id' => 1, 'user_id' => $owner->id, 'entry_id' => Entry::query()->where('ulid', $upPost)->value('id'), 'draft_id' => null, 'locale' => 'vi', 'kind' => 'edit']))->put([
                    ...$at, 'draft_ulid' => null, 'step' => $state === 'stopping' ? 1 : 0, 'step_started_at' => $status === 'stopped' && $state !== 'stopping' ? null : now()->toImmutable(), 'error_code' => null,
                    'source' => ['shape' => 'written', 'content' => $upHtml], 'jobs' => $jobs, 'results' => $changes,
                ]);
            }
            $offer = AiTextOffer::of(AiTextSource::written($upHtml), 'vi', 'post');
            $screen = Livewire::actingAs($owner)->test(AiTextUpgrade::class, ['ulid' => $upPost, 'locale' => 'vi', 'type' => 'post',
                'answer' => ['on' => true, 'no' => 1, 'code' => '', 'said' => '', 'offer' => $offer, 'clash' => [], 'there' => [], 'state' => $at, 'settled' => false, 'passed' => null, 'in' => [], ...$answer]])->call('open');
            // seen while it ran, a run that ends says nothing of a closed box
            $screen = $status === 'done' && $state !== 'back' ? $screen->call('answered') : $screen;
            $snapshot = (fn () => $this->lastState->getSnapshot())->call($screen);

            return (string) preg_replace('/^\s*<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $screen->html(), 1);
        });
        expect($box)->toContain('data-up-view="'.$mark.'"');
        file_put_contents($dir.'/ai-upgrade-'.$state.'.html', str_replace('</main>', $box.'</main>', $upPage));
    };
    $upDone = [$upChange('intro', $upOld, $upNew, '0'), $upChange('polish', 'Gia đình bốn người nên hút ba năm một lần.', 'Nhà bốn người nên hút bể ba năm một lần.', '3'), $upChange('outro', '', 'Cần hút bể trong hôm nay? Gọi cho chúng tôi, thợ có mặt trong hai giờ.', '3', 'after')];
    $upShot('pick', 'pick');
    $upShot('text', 'pick', answer: ['code' => 'text', 'said' => AiTextOffer::sentence('text', 'post')]);
    $upShot('waiting', 'run', 'queued', [$upJob('intro', 'waits'), $upJob('outro', 'waits')]);
    $upShot('running', 'run', 'running', [$upJob('intro', 'done', 96), $upJob('polish', 'waits'), $upJob('outro', 'waits')], [$upDone[0]]);
    $upShot('done', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54), $upJob('outro', 'done', 90)], $upDone);
    $upShot('fault', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54), $upJob('outro', 'failed')], [$upDone[0], $upDone[1]], ['clash' => ['1']]);
    $upShot('stopped', 'done', 'stopped', [$upJob('intro', 'done', 96), $upJob('polish', 'left')], [$upDone[0]]);
    // stopped while a part was being written: it still comes in
    $upShot('stopping', 'done', 'stopped', [$upJob('intro', 'done', 96), $upJob('polish', 'left'), $upJob('outro', 'left')], [$upDone[0]]);
    $upShot('back', 'done', 'done', [$upJob('intro', 'done', 96), $upJob('polish', 'done', 54)], [$upDone[0], $upDone[1]]);
    $upShot('plan', 'locked');
    app(Tenancy::class)->enter(1, fn () => Entry::query()->where('ulid', $upPost)->firstOrFail()->forceDelete());
    DB::connection('pgsql_admin')->table('ai_text_runs')->delete();
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'ai.write_post')->delete();
    app()->forgetScopedInstances();
    config(['ai.providers.anthropic.key' => null, 'bs-ai.write_post.enabled' => false, 'bs-ai.rewrite.enabled' => false]);
};
