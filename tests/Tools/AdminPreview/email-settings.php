<?php

use App\Modules\Admin\Livewire\EmailTemplates;
use App\Modules\Admin\Livewire\Platform\Audit\CleanupDialog;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $top = $preview->top;
    $platform = $preview->platform;
    $auditHtml = $preview->auditHtml;

    // «Email» → «Nhà cung cấp khác»: «Chọn dịch vụ» on SendGrid not set up yet, then Amazon SES with
    // its key saved and checked (with two notice addresses); then a signed-in Google mailbox, whose
    // sending address is locked
    foreach ([
        'email-other' => ['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'sendgrid'],
        'email-other-saved' => ['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'ses', 'relay_region' => 'eu-west-1',
            'send_domain' => 'congtydemo.vn', 'checked_at' => now()->toIso8601String(), 'from_address' => 'lienhe@congtydemo.vn',
            'smtp' => ['host' => 'email-smtp.eu-west-1.amazonaws.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'AKIAPREVIEWONLY00000', 'password' => SecretCipher::encrypt('preview-only')]],
        'email-google' => ['provider' => 'google', 'method' => 'oauth2', 'from_name' => 'Công ty Demo',
            'oauth' => ['provider' => 'google', 'client_id' => 'preview-client', 'client_secret' => SecretCipher::encrypt('preview-only'), 'refresh_token' => SecretCipher::encrypt('preview-only'), 'email' => 'hop@congtydemo.vn']],
    ] as $shot => $cfg) {
        app(Tenancy::class)->enter(1, function () use ($cfg, $shot): void {
            app(SettingsRepository::class)->put('email', 'config', $cfg);
            app(SettingsRepository::class)->put('email', 'notify_to', ['emails' => $shot === 'email-other' ? [] : ['kinhdoanh@congtydemo.vn', 'giamdoc@congtydemo.vn']]);
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email')->assertOk()->getContent();
        expect($html)->toContain($shot === 'email-google' ? 'data-from-locked' : e(__('admin.em_prov_title')))->not->toContain('preview-only');
        file_put_contents($dir.'/'.$shot.'.html', $html);
    }
    // «Nâng cao — các dòng xác thực tên miền» as a check left it: all verified (SendGrid); waiting
    // for the domain, re-checking (Mailgun: SPF without its include, DKIM not checkable, no DMARC);
    // stopped after the day with records still missing (Resend)
    $key = ['host' => '', 'port' => 587, 'encryption' => 'tls', 'password' => SecretCipher::encrypt('preview-only')];
    $now = now()->utc();
    foreach ([
        'email-dns-ok' => [['relay' => 'sendgrid', 'smtp' => ['host' => 'smtp.sendgrid.net', 'username' => 'apikey'] + $key],
            ['spf' => ['code' => 'ok', 'host' => 'congtydemo.vn'], 'dkim' => ['code' => 'ok', 'host' => 's1._domainkey.congtydemo.vn'], 'dmarc' => ['code' => 'ok', 'host' => '_dmarc.congtydemo.vn']], null],
        'email-dns-pending' => [['relay' => 'mailgun', 'relay_region' => 'us', 'smtp' => ['host' => 'smtp.mailgun.org', 'username' => 'postmaster@congtydemo.vn'] + $key],
            ['spf' => ['code' => 'not_allowed', 'host' => 'congtydemo.vn'], 'dkim' => ['code' => 'unchecked', 'why' => 'unknown_selector'], 'dmarc' => ['code' => 'missing', 'host' => '_dmarc.congtydemo.vn']], $now->addMinutes(4)],
        'email-dns-failed' => [['relay' => 'resend', 'smtp' => ['host' => 'smtp.resend.com', 'username' => 'resend'] + $key],
            ['spf' => ['code' => 'missing', 'host' => 'send.congtydemo.vn'], 'dkim' => ['code' => 'ok', 'host' => 'resend._domainkey.congtydemo.vn'], 'dmarc' => ['code' => 'missing', 'host' => '_dmarc.congtydemo.vn']], null],
    ] as $shot => [$relay, $rows, $next]) {
        app(Tenancy::class)->enter(1, function () use ($relay, $rows, $next, $now): void {
            app(SettingsRepository::class)->put('email', 'config', ['provider' => 'other', 'method' => 'smtp_password', 'send_domain' => 'congtydemo.vn',
                'checked_at' => $now->toIso8601String(), 'from_address' => 'lienhe@congtydemo.vn', ...$relay]);
            app(SettingsRepository::class)->put('email', 'dns', ['token' => 'PREVIEW', 'domain' => 'congtydemo.vn', 'provider' => $relay['relay'],
                'started_at' => $now->subHours(2)->toIso8601String(), 'until' => $now->addHours(22)->toIso8601String(), 'running' => false,
                'checked_at' => $now->subMinute()->toIso8601String(), 'next_at' => $next?->toIso8601String(), 'rows' => $rows]);
        });
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email')->assertOk()->getContent();
        expect($html)->toContain('data-dns-box')->toContain(e(__('admin.em_dns_state_'.['email-dns-ok' => 'ok', 'email-dns-pending' => 'pending', 'email-dns-failed' => 'failed'][$shot])))->not->toContain('preview-only');
        file_put_contents($dir.'/'.$shot.'.html', $html);
    }
    // «Email» → «Mẫu thư»: the list with one template edited and one turned off; the editor open on the
    // password-changed notice the website reworded; a «Hệ thống» template, which the website only reads
    app(Tenancy::class)->enter(1, function (): void {
        app(MailTemplateStore::class)->put('pwchanged', 'vi', 'Mật khẩu tại {site_name} vừa được đổi', '<p>Chào {customer_name},</p><p>Mật khẩu của bạn vừa được đổi lúc {change_time}, từ địa chỉ {change_ip}.</p><p>Nếu không phải bạn, hãy gọi {hotline} hoặc viết tới {contact_email} ngay.</p>');
        app(MailTemplateStore::class)->put('welcome', 'vi', 'Chào mừng đến {site_name}', '<p>Chào {customer_name}</p>');
        app(MailTemplateStore::class)->setOff('welcome', true);
    });
    // the board's catalog has 21 templates, so its search box shows; the built one has fewer
    config(['admin.mail_template_search_from' => 3]);
    $tplPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
    expect($tplPage)->toContain(e(__('admin.mt_n_pwchanged')))->toContain(e(__('admin.mt_b_edited')));
    file_put_contents($dir.'/email-tpl.html', $tplPage);
    // a template open in the editor (in $lang when given), put in place of the page's own list
    $tplEditor = function (string $shot, string $key, ?string $lang = null) use ($owner, $dir, $tplPage): string {
        $lw = app(Tenancy::class)->enter(1, function () use ($owner, $key, $lang) {
            $c = Livewire::actingAs($owner)->test(EmailTemplates::class, ['fromName' => 'Công ty Demo', 'fromAddress' => 'hop@congtydemo.vn'])
                ->call('open', $key)->assertSet('editing', $key);

            return $lang === null ? $c : $c->call('pickLang', $lang)->assertSet('lang', $lang);
        });
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($lw);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $lw->html(), 1);
        expect($root)->toContain('wire:snapshot=')->toContain('data-bs-lazy="bsEmailTpl"');
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*admin\.email-templates/', $tplPage, $found, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $found[0][1];
        preg_match_all('~<div\b|</div>~', $tplPage, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();
        file_put_contents($dir.'/'.$shot.'.html', substr($tplPage, 0, $from).$root.substr($tplPage, (int) $to));

        return $root;
    };
    // the same tab on a website in two languages with AI on, words left and used up: the chip and «Dịch N mẫu còn thiếu»
    $tplDb = DB::connection('pgsql_admin');
    $tplPlans = [$tplDb->table('tenants')->where('id', 1)->value('plan_id'), $tplDb->table('sites')->where('tenant_id', 1)->pluck('plan_id', 'id')->all()];
    $tplKey = config('ai.providers.anthropic.key');
    $tplEnglish = $tplDb->table('site_locales')->where('site_id', 1)->where('locale', 'en')->doesntExist();
    try {
        if ($tplEnglish) {
            $tplDb->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(Tenancy::class)->enter(1, fn () => app(SiteLocale::class)->forget());
        config(['ai.providers.anthropic.key' => 'preview-not-a-key']);
        foreach (['email-tpl-ai' => 20000, 'email-tpl-ai-out' => 0] as $shot => $words) {
            aiWordsPlan($words);
            $aiPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
            expect($aiPage)->toContain(e(__($words > 0 ? 'entries.ai.quota' : 'entries.ai.quota_out', ['left' => number_format($words, 0, ',', '.')])))->toContain('data-mt-ai');
            file_put_contents($dir.'/'.$shot.'.html', $aiPage);
        }
        // one mail lacks its English copy: the button off with the reason under it, the run on its way, what it could
        // not save (the browser's own states, set where the page starts them), then the copy an AI wrote, marked
        app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->put('contact', 'vi', 'Cảm ơn {customer_name}', '<p>Chào {customer_name}, chúng tôi đã nhận được lời nhắn.</p>'));
        $tplList = fn (): string => (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/email?tab=tpl')->assertOk()->getContent();
        $tplState = function (string $page, string $state): string {
            $start = 'aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null,';
            expect(substr_count($page, $start))->toBe(1);

            return str_replace($start, $state, $page);
        };
        aiWordsPlan(0);
        $blocked = $tplList();
        expect($blocked)->toContain(e(__('admin.mt_ai_fill', ['count' => 1])))->toMatch('/id="mt-ai-tip"[^>]*x-show[^>]*>'.preg_quote(e(__('admin.mt_ai_out')), '/').'/');
        file_put_contents($dir.'/email-tpl-ai-blocked.html', $blocked);
        aiWordsPlan(20000);
        $ready = $tplList();
        file_put_contents($dir.'/email-tpl-ai-running.html', $tplState($ready, 'aiBusy: true, aiStop: false, aiDone: 3, aiTotal: 8, aiRes: null,'));
        $lines = array_map(fn (string $line, string $key): string => (string) __('admin.'.$line, ['name' => __('admin.mt_n_'.$key), 'lang' => 'English']), ['mt_ai_lost', 'mt_ai_same'], ['contact', 'welcome']);
        file_put_contents($dir.'/email-tpl-ai-result.html', $tplState($ready, 'aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: '.e((string) json_encode([
            'kind' => 'warn', 'title' => __('admin.mt_ai_res_done', ['count' => 6, 'words' => '720']).' '.__('admin.mt_ai_res_missing', ['count' => 2]), 'lines' => $lines,
        ], JSON_UNESCAPED_UNICODE)).','));
        // the same row stands above a mail that has no translate button of its own
        expect($tplEditor('email-tpl-ai-running-system', 'reset'))->toContain('data-mt-ai-stop')->not->toMatch('/\sdata-mt-ai(?=[\s=])/');
        $opened = $dir.'/email-tpl-ai-running-system.html';
        file_put_contents($opened, $tplState((string) file_get_contents($opened), 'aiBusy: true, aiStop: false, aiDone: 3, aiTotal: 8, aiRes: null,'));
        // the same run started from the template's own editor: its note under the languages, on the way and when it is done
        foreach (['email-tpl-ai-note-run' => ['aiBusy: true, aiStop: false, aiDone: 0, aiTotal: 1, aiRes: null,', 'null'], 'email-tpl-ai-note-done' => ['aiBusy: false, aiStop: false, aiDone: 0, aiTotal: 0, aiRes: null,', e((string) json_encode([
            'kind' => 'ok', 'title' => __('admin.mt_ai_ed_done', ['count' => 1, 'words' => '120', 'left' => '19.880']), 'lines' => [], 'version' => 1,
        ], JSON_UNESCAPED_UNICODE))]] as $shot => [$state, $note]) {
            expect($tplEditor($shot, 'contact'))->toContain('data-mt-ai-note')->toContain('data-mt-ai-ed-stop')->toContain('aiKey: null, aiNote: null, aiParts: 0,');
            $opened = $dir.'/'.$shot.'.html';
            file_put_contents($opened, str_replace('aiKey: null, aiNote: null, aiParts: 0,', "aiKey: 'contact', aiNote: ".$note.', aiParts: 1,', $tplState((string) file_get_contents($opened), $state)));
        }
        app(Tenancy::class)->enter(1, fn () => app(MailTemplateStore::class)->add('contact', 'en', 'Thank you {customer_name}', '<p>Hello {customer_name}, we received your message.</p>', true));
        $marked = $tplList();
        expect($marked)->toContain('data-mt-ai-mark');
        file_put_contents($dir.'/email-tpl-ai-mark.html', $marked);
        expect($tplEditor('email-tpl-ai-mark-edit', 'contact', 'en'))->toContain('data-mt-ai-mark')->toContain('data-mt-lang-note');
    } finally {
        config(['ai.providers.anthropic.key' => $tplKey]);
        $tplDb->table('tenants')->where('id', 1)->update(['plan_id' => $tplPlans[0]]);
        foreach ($tplPlans[1] as $siteId => $planId) {
            $tplDb->table('sites')->where('id', $siteId)->update(['plan_id' => $planId]);
        }
        $tplDb->table('plans')->where('name', 'like', 'AI words %')->delete();
        if ($tplEnglish) {
            $tplDb->table('site_locales')->where('site_id', 1)->where('locale', 'en')->delete();
        }
        app(Tenancy::class)->enter(1, fn () => app(SiteLocale::class)->forget());
    }
    foreach (['email-tpl-edit' => 'pwchanged', 'email-tpl-system' => 'ntf_contact'] as $shot => $key) {
        $tplEditor($shot, $key);
    }
    DB::connection('pgsql_admin')->table('mail_templates')->delete();
    DB::connection('pgsql_admin')->table('site_settings')->where('group_name', 'email')->delete();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'oauth_social')->delete();
    $this->flushSession();

    // Its dialog open on each step, put into that page (it opens from the browser, never from a URL).
    $old = now()->utc()->startOfMonth()->subMonths(13)->format('Y-m');
    DB::connection('pgsql_admin')->statement('select public.audit_log_month_create(?::date)', [$old.'-01']);
    $dialog = Livewire::actingAs($top)->test(CleanupDialog::class)->call('openDialog')->call('loadMonths');
    $pick = $dialog->html();
    $dialog->set('month', $old)->call('next')->call('countRows')->assertSet('step', 'confirm');
    expect($dialog->get('exact'))->not->toBeNull();
    $steps = ['audit-cleanup-pick' => $pick, 'audit-cleanup-confirm' => $dialog->html()];
    foreach ($steps as $name => $open) {
        file_put_contents($dir.'/'.$name.'.html', str_replace([$platform, '</body>'], ['http://'.ADMIN_PREVIEW_HOST, $open.'</body>'], $auditHtml));
    }
};
