<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Admin\Support\Ai\MailTemplateAiRun;
use App\Modules\Admin\Support\LangName;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Mail\MailTemplateCatalog;
use App\Modules\Admin\Support\Mail\MailTemplateCopies;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Json;
use Throwable;

/**
 * The AI buttons of «Mẫu thư» (design c-email-settings): «Dịch N mẫu còn thiếu» above the list (the
 * mails turned on) and «Dịch sang N ngôn ngữ» / «Dịch bản X» in a template's editor (that template,
 * on or off). The page asks for the plan of the run (aiPlan), then sends its parts one after another
 * (aiPart, each one template in one language: MailTemplateAiRun), then draws what was written (aiShow).
 *
 * The list leaves out the templates whose mail nothing sends yet (aiCounted()).
 *
 * A copy is missing where the mail does not go out worded in that language (MailTemplateCopies::has):
 * a template nobody edited is sent in the wording the code has in each language, so it is not missing
 * and costs no AI word. The mails the platform words and the ones only the website's own people get in
 * one language are never counted nor translated.
 *
 * Drawing the page reads the month's words and the texts to count, and never calls the AI. While AI is
 * off the buttons are drawn off with the reason, as the post editor's, and nothing is counted. A button
 * that is off stays pressable: `reason` is the line under it, said again on a press (the page sends
 * nothing then, and aiPart() refuses by itself).
 *
 * Every method is an endpoint: the page's permission each time, the template and the language checked
 * against the catalog and the website. Used by EmailTemplates (visibleKeys(), languagesOf()).
 *
 * @phpstan-import-type Result from MailTemplateAiRun
 */
trait TranslatesMailTemplates
{
    /**
     * The run before any part is sent: the missing copies of every mail turned on ($key null), or of one
     * template, in $lang or in every language, the words they take, and how the page calls the templates
     * and languages of the run. Charges nothing.
     *
     * @return array{ok: bool, message: string, jobs: list<array{key: string, lang: string}>, words: int, names: array<string, string>, langs: array<string, string>}
     */
    #[Authorize('settings.manage')]
    #[Json]
    public function aiPlan(mixed $key = null, mixed $lang = null): array
    {
        $why = $key === null && $lang === null ? null : $this->aiRefusal($key, $lang, $lang === null);
        if ($why !== null) {
            return ['ok' => false, 'message' => $why, 'jobs' => [], 'words' => 0, 'names' => [], 'langs' => []];
        }
        $jobs = $this->aiMissing(MailTemplateCopies::read(is_string($key) ? $key : null), is_string($key) ? $key : null, is_string($lang) ? $lang : null);
        $bar = $this->aiState($jobs, is_string($key));
        $names = [];
        $langs = [];
        foreach ($jobs as $job) {
            $names[$job['key']] = Cast::string(__('admin.mt_n_'.$job['key']));
            $langs[$job['lang']] = Cast::string(Locales::label($job['lang']));
        }

        return ['ok' => ! $bar['blocked'], 'message' => $bar['blocked'] ? $bar['tip'] : '', 'jobs' => $jobs, 'words' => $bar['words'], 'names' => $names, 'langs' => $langs];
    }

    /**
     * One part of the run: a template worded in one language that has no copy of it. Changes nothing of
     * the component; an error is reported and answered in plain words, since a JSON action would swallow it.
     *
     * @return Result
     */
    #[Authorize('settings.manage')]
    #[Json]
    public function aiPart(mixed $key, mixed $lang): array
    {
        $why = $this->aiRefusal($key, $lang);
        if ($why !== null || ! is_string($key) || ! is_string($lang)) {
            return ['ok' => false, 'stop' => true, 'message' => $why ?? '', 'words' => 0, 'left' => null];
        }
        try {
            return app(MailTemplateAiRun::class)->run($key, $lang);
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'stop' => true, 'message' => Cast::string(__('entries.ai.err_failed')), 'words' => 0, 'left' => null];
        }
    }

    /** The run ended: the open editor takes the stored text again, in $lang when the run filled that one first. */
    #[Authorize('settings.manage')]
    public function aiShow(mixed $lang = null): void
    {
        if ($this->editing === null) {
            return;
        }
        if (is_string($lang) && in_array($lang, $this->languagesOf($this->editing), true)) {
            $this->lang = $lang;
        }
        $this->version++;
        $this->resetErrorBag();
    }

    /** Why this template cannot be translated into this language (in words), or null. $anyLang: no language was named. */
    private function aiRefusal(mixed $key, mixed $lang, bool $anyLang = false): ?string
    {
        if (! is_string($key) || ! in_array($key, $this->visibleKeys(), true) || ! self::aiTranslatable($key)) {
            return Cast::string(__('admin.mt_err_unknown'));
        }
        if (! $anyLang && (! is_string($lang) || ! in_array($lang, array_slice($this->languagesOf($key), 1), true))) {
            return Cast::string(__('entries.ai.err_language'));
        }

        return null;
    }

    /** A mail the website words, in the language of who gets it. */
    private static function aiTranslatable(string $key): bool
    {
        return MailTemplateCatalog::editable($key) && (MailTemplateCatalog::TEMPLATES[$key]['i18n'] ?? false);
    }

    /**
     * The missing copies: of the mails turned on, or of $only whether on or off.
     *
     * @return list<array{key: string, lang: string}>
     */
    private function aiMissing(MailTemplateCopies $copies, ?string $only = null, ?string $lang = null): array
    {
        $jobs = [];
        foreach ($only !== null ? [$only] : $this->aiCounted() as $key) {
            $languages = $this->languagesOf($key);
            // a default language with no text of its own has nothing to translate from
            if (! self::aiTranslatable($key) || ! $copies->has($key, $languages[0])) {
                continue;
            }
            foreach (array_slice($languages, 1) as $code) {
                if (($lang === null || $lang === $code) && ! $copies->has($key, $code)) {
                    $jobs[] = ['key' => $key, 'lang' => $code];
                }
            }
        }

        return $jobs;
    }

    /**
     * The templates the board counts: turned on, worded by the website, sent in several languages, and
     * whose mail exists. One nothing sends yet takes no words here; its own editor still translates it.
     *
     * @return list<string>
     */
    private function aiCounted(): array
    {
        $off = app(MailTemplates::class)->offKeys();

        return array_values(array_filter($this->visibleKeys(), static fn (string $key): bool => self::aiTranslatable($key)
            && MailTemplateCatalog::TEMPLATES[$key]['wired'] && ! in_array($key, $off, true)));
    }

    /**
     * What the button and the chip beside it say for these missing copies ($one: in a template's editor).
     * `reason`: why there are copies to fill and none may be, shown under the button (null: nothing to say).
     *
     * @param  list<array{key: string, lang: string}>  $jobs
     * @return array{blocked: bool, tip: string, reason: string|null, words: int, quota: string|null, quotaTip: string, low: bool, out: bool, left: int, mayBuy: bool|null}
     */
    private function aiState(array $jobs, bool $one): array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            $off = Cast::string(__('entries.ai.off'));

            return ['blocked' => true, 'tip' => $off, 'reason' => $off, 'words' => 0, 'quota' => null, 'quotaTip' => '', 'low' => false, 'out' => false, 'left' => 0, 'mayBuy' => null];
        }
        $state = app(AiWordQuota::class)->state();
        $words = $jobs === [] ? 0 : app(MailTemplateAiRun::class)->words($jobs);
        $left = $state['left'];
        // more words are offered to a member who handles the billing; anyone else hears what every AI button says
        $mayBuy = $words > $left ? AiWordsShort::mayBuy() : null;
        $ask = $mayBuy === false;
        $why = match (true) {
            $jobs === [] => $one ? 'admin.mt_ai_none_one' : 'admin.mt_ai_none_tip',
            $words > 0 && $left <= 0 => $one ? 'admin.mt_ai_out_one' : 'admin.mt_ai_out',
            $words > $left => $one ? 'admin.mt_ai_short_one' : 'admin.mt_ai_short',
            default => null,
        };
        $numbers = ['words' => number_format($words, 0, ',', '.'), 'left' => number_format($why === null ? $left - $words : $left, 0, ',', '.')];
        $labels = AiWordQuota::labels($state);
        $tip = match (true) {
            ! $ask => Cast::string(__($why ?? 'admin.mt_ai_tip', $numbers)),
            $left <= 0 => Cast::string(__('entries.ai.err_out_ask')),
            default => AiWordsShort::tooFew($words, $state),
        };

        return [
            'blocked' => $why !== null,
            'tip' => $tip,
            'reason' => $why !== null && $jobs !== [] ? $tip : null,
            'words' => $words,
            'quota' => $labels['quota'],
            'quotaTip' => $labels['quotaTip'],
            'low' => $labels['low'],
            'out' => $left <= 0,
            'left' => $left,
            'mayBuy' => $mayBuy,
        ];
    }

    /**
     * The chip and button above the list, or null on a website in one language.
     *
     * @return array{label: string, blocked: bool, tip: string, reason: string|null, words: int, quota: string|null, quotaTip: string, low: bool, out: bool, left: int, mayBuy: bool|null}|null
     */
    private function aiListBar(MailTemplateCopies $copies): ?array
    {
        if (count(app(SiteLocale::class)->enabled()) <= 1) {
            return null;
        }
        $jobs = $this->aiMissing($copies);
        $templates = count(array_unique(array_column($jobs, 'key')));

        return ['label' => Cast::string($templates === 0 ? __('admin.mt_ai_none') : __('admin.mt_ai_fill', ['count' => $templates])), ...$this->aiState($jobs, false)];
    }

    /**
     * The button beside a template's languages: every other language while the default one is open, else
     * the open one. Null where the template has one language or the website may not word it.
     *
     * @return array{label: string, target: string|null, blocked: bool, tip: string, reason: string|null, words: int, quota: string|null, quotaTip: string, low: bool, out: bool, left: int, mayBuy: bool|null}|null
     */
    private function aiEditorButton(MailTemplateCopies $copies, string $key, string $lang): ?array
    {
        $languages = $this->languagesOf($key);
        if (count($languages) <= 1 || ! self::aiTranslatable($key)) {
            return null;
        }
        $target = $lang === $languages[0] ? null : $lang;
        $jobs = $this->aiMissing($copies, $key, $target);
        $label = Cast::string($target === null ? __('entries.ai.to_many', ['count' => count($languages) - 1]) : __('entries.ai.to_one', ['lang' => Locales::label($target)]));
        $state = $this->aiState($jobs, true);
        if (! $state['blocked']) {
            $state['tip'] = $label.' · '.$state['tip'];
        }
        if ($state['out']) {
            $state['reason'] = null;   // the note under the languages says it (langNote)
        }

        return ['label' => $label, 'target' => $target, ...$state];
    }

    /**
     * How far each language is over the mails turned on, for the editor's language buttons.
     *
     * @param  non-empty-list<string>  $languages  the default first
     * @return array<string, array{kind: 'src'|'ok'|'partial'|'empty', missing: int, title: string}>
     */
    private function langProgress(MailTemplateCopies $copies, array $languages): array
    {
        $counted = $this->aiCounted();
        $total = count($counted);
        $progress = [];
        foreach ($languages as $i => $code) {
            $done = count(array_filter($counted, static fn (string $key): bool => $copies->has($key, $code)));
            $kind = match (true) {
                $i === 0 => 'src',
                $done >= $total => 'ok',
                $done === 0 => 'empty',
                default => 'partial',
            };
            $progress[$code] = ['kind' => $kind, 'missing' => $total - $done, 'title' => Cast::string(__('admin.mt_lg_title', [
                'lang' => Locales::label($code),
                'state' => __('admin.mt_lg_'.$kind, ['count' => $total - $done]),
                'done' => $done,
                'total' => $total,
            ])).(app(SiteLocale::class)->isPublic($code) ? '' : Cast::string(__('admin.mt_lg_hidden')))];
        }

        return $progress;
    }

    /**
     * The note under a template's languages. It speaks of the open template, which is what the button there
     * translates: whether it has the open language, and only for information how many other mails turned on
     * lack it. Else the month's words when they are used up or few, or how far the source is. While AI is off no
     * line says to press the button; with AI on, none does while the button may not run (that one says why).
     * Null where there is nothing to translate, or nothing true to say.
     *
     * @param  array<string, array{kind: 'src'|'ok'|'partial'|'empty', missing: int, title: string}>  $progress  the default first
     * @param  array{label: string, blocked: bool, quota: string|null, low: bool, out: bool, left: int, mayBuy: bool|null}|null  $ai  the editor's button (aiEditorButton)
     * @return array{tone: 'danger'|'warning'|'success'|'plain', icon: string, text: string}|null
     */
    private function langNote(MailTemplateCopies $copies, array $progress, string $key, string $lang, ?array $ai): ?array
    {
        $open = $progress[$lang] ?? null;
        if ($ai === null || $open === null) {
            return null;
        }
        $name = Cast::string(Locales::label($lang));
        $source = $open['kind'] === 'src';
        $has = $copies->has($key, $lang);
        // no words are counted while AI is off
        $off = $ai['quota'] === null;
        if ($open['kind'] === 'ok' && $has && ! $ai['low'] && ! $ai['out']) {
            return ['tone' => 'success', 'icon' => 'ri-checkbox-circle', 'text' => Cast::string(__('admin.mt_ln_ok', ['lang' => $name]))];
        }
        if ($ai['out']) {
            return ['tone' => 'danger', 'icon' => 'ri-lock', 'text' => ConsentNoticeAiRun::outMessage($ai['mayBuy'])];
        }
        if ($ai['low']) {
            return ['tone' => 'warning', 'icon' => 'ri-flashlight', 'text' => Cast::string(__('admin.mt_ln_low', ['left' => number_format($ai['left'], 0, ',', '.')]))];
        }
        if (! $source && ! $has) {
            if (! $off && $ai['blocked']) {
                return null;
            }
            $text = Cast::string($off ? __('admin.mt_ln_one_off', ['lang' => $name]) : __('admin.mt_ln_one', ['lang' => $name, 'button' => $ai['label']]));
            $others = $off ? 0 : $open['missing'] - (in_array($key, $this->aiCounted(), true) ? 1 : 0);

            return ['tone' => 'warning', 'icon' => $off ? 'ri-error-warning' : 'ri-translate-2',
                'text' => $text.($others > 0 ? Cast::string(__('admin.mt_ln_others', ['count' => $others])) : '')];
        }
        if (! $source) {
            // the open mail has it, others do not
            return ['tone' => 'warning', 'icon' => 'ri-error-warning', 'text' => Cast::string(__('admin.mt_ln_has', ['lang' => $name]))
                .($off ? '' : Cast::string(__('admin.mt_ln_others', ['count' => $open['missing']])))];
        }
        if ($off || $ai['blocked']) {
            return null;
        }
        $short = count(array_filter($progress, static fn (array $p): bool => in_array($p['kind'], ['partial', 'empty'], true)));

        return ['tone' => 'plain', 'icon' => 'ri-star-fill', 'text' => Cast::string(__('admin.mt_ln_src', ['lang' => LangName::short($lang), 'count' => count($progress) - 1]))
            .($short > 0 ? Cast::string(__('admin.mt_ln_src_miss', ['count' => $short])) : '')];
    }
}
