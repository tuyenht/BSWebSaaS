<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\Ai\MailTemplateAiRun;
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
 * off the buttons are drawn off with the reason, as the post editor's, and nothing is counted.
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
     * template, in $lang or in every language, and the words they take. Charges nothing.
     *
     * @return array{ok: bool, message: string, jobs: list<array{key: string, lang: string}>, words: int}
     */
    #[Authorize('settings.manage')]
    #[Json]
    public function aiPlan(mixed $key = null, mixed $lang = null): array
    {
        $why = $key === null && $lang === null ? null : $this->aiRefusal($key, $lang, $lang === null);
        if ($why !== null) {
            return ['ok' => false, 'message' => $why, 'jobs' => [], 'words' => 0];
        }
        $jobs = $this->aiMissing(MailTemplateCopies::read(is_string($key) ? $key : null), is_string($key) ? $key : null, is_string($lang) ? $lang : null);
        $bar = $this->aiState($jobs, is_string($key));

        return ['ok' => ! $bar['blocked'], 'message' => $bar['blocked'] ? $bar['tip'] : '', 'jobs' => $jobs, 'words' => $bar['words']];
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
     *
     * @param  list<array{key: string, lang: string}>  $jobs
     * @return array{blocked: bool, tip: string, words: int, quota: string|null, quotaTip: string, low: bool, out: bool}
     */
    private function aiState(array $jobs, bool $one): array
    {
        if (! AiGateway::enabled(AiTask::Translate)) {
            return ['blocked' => true, 'tip' => Cast::string(__('entries.ai.off')), 'words' => 0, 'quota' => null, 'quotaTip' => '', 'low' => false, 'out' => false];
        }
        $state = app(AiWordQuota::class)->state();
        $words = $jobs === [] ? 0 : app(MailTemplateAiRun::class)->words($jobs);
        $left = $state['left'];
        // more words are offered to a member who handles the billing; anyone else hears what every AI button says
        $ask = $words > $left && ! AiWordsShort::mayBuy();
        $why = match (true) {
            $jobs === [] => $one ? 'admin.mt_ai_none_one' : 'admin.mt_ai_none_tip',
            $words > 0 && $left <= 0 => $one ? 'admin.mt_ai_out_one' : 'admin.mt_ai_out',
            $words > $left => $one ? 'admin.mt_ai_short_one' : 'admin.mt_ai_short',
            default => null,
        };
        $numbers = ['words' => number_format($words, 0, ',', '.'), 'left' => number_format($why === null ? $left - $words : $left, 0, ',', '.')];
        $labels = AiWordQuota::labels($state);

        return [
            'blocked' => $why !== null,
            'tip' => match (true) {
                ! $ask => Cast::string(__($why ?? 'admin.mt_ai_tip', $numbers)),
                $left <= 0 => Cast::string(__('entries.ai.err_out_ask')),
                default => AiWordsShort::tooFew($words, $state),
            },
            'words' => $words,
            'quota' => $labels['quota'],
            'quotaTip' => $labels['quotaTip'],
            'low' => $labels['low'],
            'out' => $left <= 0,
        ];
    }

    /**
     * The chip and button above the list, or null on a website in one language.
     *
     * @return array{label: string, blocked: bool, tip: string, words: int, quota: string|null, quotaTip: string, low: bool, out: bool}|null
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
     * @return array{label: string, target: string|null, blocked: bool, tip: string, words: int, quota: string|null, quotaTip: string, low: bool, out: bool}|null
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

        return ['label' => $label, 'target' => $target, ...$state];
    }

    /**
     * How far each language is over the mails turned on, for the editor's language buttons.
     *
     * @param  non-empty-list<string>  $languages  the default first
     * @return array<string, array{kind: 'src'|'ok'|'partial'|'empty', title: string}>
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
            $progress[$code] = ['kind' => $kind, 'title' => Cast::string(__('admin.mt_lg_title', [
                'lang' => Locales::label($code),
                'state' => __('admin.mt_lg_'.$kind, ['count' => $total - $done]),
                'done' => $done,
                'total' => $total,
            ])).(app(SiteLocale::class)->isPublic($code) ? '' : Cast::string(__('admin.mt_lg_hidden')))];
        }

        return $progress;
    }
}
