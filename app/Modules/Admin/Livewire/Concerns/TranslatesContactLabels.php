<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\Ai\ConsentNoticeAiRun;
use App\Modules\Admin\Support\Ai\ContactLabelsAiRun;
use App\Modules\Admin\Support\Locales;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Chrome\FloatingContact;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;

/**
 * The AI buttons of «Nút liên hệ nổi» (design c-floating-contact-panel): «Dịch sang N ngôn ngữ» on the
 * default language, «Dịch bản X» on another one, and «Dịch N bản còn thiếu» in the language menu.
 *
 * They fill the blank hover labels of the channels switched on, never one a member wrote: from the default
 * language's label, else the channel's own name in that language. The labels go into the form as typing
 * would, so nothing is stored before «Lưu» and one «Bỏ thay đổi» takes them back.
 *
 * A press runs one language per request (one call, charged by itself): translateStart() checks the whole
 * run and keeps its languages here, out of the browser's reach; the page then calls translateNext() until
 * no language is left, and the last one says what was done. Nothing is sent when fewer words are left than
 * the whole run needs. A language that fails ends the run: the ones before it stay.
 *
 * $aiLabels holds each label the AI wrote, as written: one counts as «AI vừa dịch» only while the form still
 * holds that very text, so an edit takes the mark away whichever way the browser sends it; so do a save and
 * a return to the saved setting.
 *
 * Used by FloatingContactSettings (rows(), locales(), indexOf(), $lang, $channels).
 */
trait TranslatesContactLabels
{
    /**
     * The month's AI words, read once when the page is drawn with the AI on, again as a run starts, and
     * counted on after each language; null while not read.
     *
     * @var array{used: int, limit: int, left: int, from_lots: int, lots_left: int}|null
     */
    #[Locked]
    public ?array $aiWords = null;

    /**
     * The run under way: the languages still to translate, those done, those not done and why, and what the
     * closing message counts. Null when none is.
     *
     * @var array{todo: list<string>, done: list<string>, rest: list<string>, why: string, labels: int, words: int, long: int, missed: int}|null
     */
    #[Locked]
    public ?array $aiRun = null;

    /** @var array<string, array<string, string>> language → channel → the label the AI wrote there, until it is edited or saved */
    #[Locked]
    public array $aiLabels = [];

    /**
     * Starts a run for one language, or for every language with a blank label ($to null). Sends nothing yet.
     *
     * @return list<string> the languages translateNext() will take; empty when refused (the message says why)
     */
    #[Authorize('settings.manage')]
    public function translateStart(mixed $to = null): array
    {
        app(SupportSession::class)->forbid();
        $this->aiRun = null;
        $targets = $this->aiTargets();
        if ($targets === []) {
            return [];
        }
        if ($to !== null) {
            if (! is_string($to) || ! in_array($to, $targets, true)) {
                $this->notify(Cast::string(__('entries.ai.err_language')), 'error');

                return [];
            }
            $targets = [$to];
        }
        if (AiGateway::enabled(AiTask::Translate)) {
            $this->aiWords = app(AiWordQuota::class)->state();
        }
        $plan = $this->aiPlan($targets, $this->rows());
        if ($plan['why'] !== null) {
            $this->notify($plan['why'], $plan['none'] ? 'info' : 'error');

            return [];
        }
        $this->aiRun = ['todo' => $plan['codes'], 'done' => [], 'rest' => [], 'why' => '', 'labels' => 0, 'words' => 0, 'long' => 0, 'missed' => 0];

        return $plan['codes'];
    }

    /**
     * The next language of the run, with the labels as the form holds them now; the last one says what the
     * whole run did.
     *
     * @return list<string> the languages still to do
     */
    #[Authorize('settings.manage')]
    public function translateNext(): array
    {
        app(SupportSession::class)->forbid();
        $run = $this->aiRun;
        $this->aiRun = null;
        if ($run === null || $run['todo'] === []) {
            return [];
        }
        $to = array_shift($run['todo']);
        $asked = $this->aiMissing($this->rows(), $to);
        if (! in_array($to, $this->aiTargets(), true)) {
            // switched off, or made the default language, since the run started
            $run['rest'][] = $to;
            $run['why'] = Cast::string(__('entries.ai.err_language'));
        } elseif ($asked !== []) {
            $result = app(ContactLabelsAiRun::class)->run($asked, app(SiteLocale::class)->default(), $to);
            $this->aiWords = $result['state'] ?? $this->aiWords;
            if ($result['texts'] !== []) {
                $this->aiFill($to, $result['texts']);
                $run['done'][] = $to;
                $run['labels'] += count($result['texts']);
                $run['words'] += $result['words'];
            }
            $run['long'] += $result['long'];
            if ($result['message'] === '') {
                $run['missed'] += count($asked) - count($result['texts']) - $result['long'];
            } else {
                $run['rest'][] = $to;
                $run['why'] = $result['message'];
            }
            if ($result['stop']) {
                $run['rest'] = [...$run['rest'], ...$run['todo']];
                $run['todo'] = [];
            }
        }
        if ($run['todo'] !== []) {
            $this->aiRun = $run;

            return $run['todo'];
        }
        $this->aiTell($run);

        return [];
    }

    /**
     * The labels the AI wrote into $locale, still as it wrote them and not saved yet, of the channels switched on.
     *
     * @param  array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>  $rows
     */
    private function aiMarked(array $rows, string $locale): int
    {
        $written = $this->aiLabels[$locale] ?? [];

        return $written === [] ? 0 : count(array_filter($rows, static fn (array $c): bool => $c['on']
            && isset($written[$c['key']]) && $written[$c['key']] === ($c['tips'][$locale] ?? '')));
    }

    /** A label no longer as the AI wrote it is the member's own from then on, even typed back the same. */
    private function dropEditedMarks(): void
    {
        if ($this->aiLabels === []) {
            return;
        }
        $tips = array_column($this->rows(), 'tips', 'key');
        foreach ($this->aiLabels as $locale => $labels) {
            $kept = array_filter($labels, static fn (string $label, string $key): bool => ($tips[$key][$locale] ?? '') === $label, ARRAY_FILTER_USE_BOTH);
            if ($kept === []) {
                unset($this->aiLabels[$locale]);
            } else {
                $this->aiLabels[$locale] = $kept;
            }
        }
    }

    /**
     * What the language bar draws of the AI, or null on a website in one language. `run` is the bar's button
     * and `fill` the language menu's (null when no language lacks a label); `why` says why one is off, `tip`
     * what a press does. `note`: the line under the bar while the month's words are used up or few.
     *
     * @param  array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>  $rows
     * @return array{to: string|null, run: array{label: string, why: string|null, tip: string}, fill: array{label: string, why: string|null, tip: string}|null, off: bool, out: bool, low: bool, quota: string, quotaTip: string, note: string|null, marked: array<string, int>}|null
     */
    private function aiBar(array $rows): ?array
    {
        $targets = $this->aiTargets();
        if ($targets === []) {
            return null;
        }
        $off = ! AiGateway::enabled(AiTask::Translate);
        $state = $off ? null : ($this->aiWords ??= app(AiWordQuota::class)->state());
        $labels = $state === null ? null : AiWordQuota::labels($state);
        $out = $state !== null && $state['left'] <= 0;
        $low = ! $out && $labels !== null && $labels['low'];
        $to = in_array($this->lang, $targets, true) ? $this->lang : null;
        $all = $this->aiPlan($targets, $rows);
        $open = $to === null ? $all : $this->aiPlan([$to], $rows);

        return [
            'to' => $to,
            'run' => $this->aiButton(Cast::string($to === null ? __('entries.ai.to_many', ['count' => count($targets)]) : __('entries.ai.to_one', ['lang' => Locales::label($to)])), $open),
            'fill' => $all['codes'] === [] ? null : $this->aiButton(Cast::string(__('admin.fc.ai_fill', ['count' => count($all['codes'])])), $all),
            'off' => $off,
            'out' => $out,
            'low' => $low,
            'quota' => $labels['quota'] ?? '',
            'quotaTip' => $labels['quotaTip'] ?? '',
            'note' => match (true) {
                $out => ConsentNoticeAiRun::outMessage(),
                $low => Cast::string(__('admin.mt_ln_low', ['left' => self::aiNumber($state['left'])])),
                default => null,
            },
            'marked' => array_filter(array_combine($targets, array_map(fn (string $code): int => $this->aiMarked($rows, $code), $targets))),
        ];
    }

    /**
     * @param  array{codes: list<string>, labels: int, words: int, why: string|null, none: bool}  $plan
     * @return array{label: string, why: string|null, tip: string}
     */
    private function aiButton(string $label, array $plan): array
    {
        return ['label' => $label, 'why' => $plan['why'], 'tip' => Cast::string(__('admin.fc.ai_tip', [
            'label' => $label,
            'count' => $plan['labels'],
            'words' => self::aiNumber($plan['words']),
            'left' => self::aiNumber(max(0, ($this->aiWords['left'] ?? 0) - $plan['words'])),
        ]))];
    }

    /**
     * What a run into $targets takes: the languages with a blank label (one call each), how many labels, how
     * many words together, and why it may not run (null: it may). `none`: nothing is missing.
     *
     * @param  list<string>  $targets
     * @param  array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>  $rows
     * @return array{codes: list<string>, labels: int, words: int, why: string|null, none: bool}
     */
    private function aiPlan(array $targets, array $rows): array
    {
        $codes = [];
        $labels = 0;
        $words = 0;
        foreach ($targets as $code) {
            $source = $this->aiMissing($rows, $code);
            if ($source !== []) {
                $codes[] = $code;
                $labels += count($source);
                $words += max(1, AiWordQuota::words(array_values($source)));
            }
        }
        $state = $this->aiWords;
        $why = match (true) {
            ! AiGateway::enabled(AiTask::Translate) || $state === null => Cast::string(__('entries.ai.off')),
            $codes === [] => Cast::string(__('admin.fc.ai_none')),
            $state['left'] <= 0 => Cast::string(__(AiWordsShort::mayBuy() ? 'admin.mt_ai_out_one' : 'entries.ai.err_out_ask')),
            $words > $state['left'] => count($codes) > 1 && AiWordsShort::mayBuy()
                ? Cast::string(__('admin.fc.ai_short', ['words' => self::aiNumber($words), 'left' => self::aiNumber($state['left'])]))
                : AiWordsShort::tooFew($words, $state),
            app(AiGateway::class)->pausedFor(AiTask::Translate, app(CurrentSite::class)->id()) !== 0 => Cast::string(__('admin.int.cn.ai_paused')),
            default => null,
        };

        return ['codes' => $codes, 'labels' => $labels, 'words' => $words, 'why' => $why, 'none' => $codes === []];
    }

    /**
     * The default language's text of every channel switched on whose label is blank in $to, by channel: the
     * label typed there, else what the website shows without one (the channel's own name).
     *
     * @param  array<int|string, array{key: string, on: bool, value: string, color: string, icon: string, name: string, tips: array<string, string>, img: string}>  $rows
     * @return array<string, string>
     */
    private function aiMissing(array $rows, string $to): array
    {
        $from = app(SiteLocale::class)->default();
        $source = [];
        foreach ($rows as $c) {
            $type = FloatingContact::typeOf($c['key']);
            if (! $c['on'] || $type === null || ($c['tips'][$to] ?? '') !== '') {
                continue;
            }
            $own = match (true) {
                $type !== 'custom' => Cast::string(__('storefront.fc_'.$c['key'], [], $from)),
                $c['name'] !== '' => $c['name'],
                default => Cast::string(__('storefront.fc_contact', [], $from)),
            };
            $label = $c['tips'][$from] ?? '';
            $source[$c['key']] = $label !== '' ? $label : $own;
        }

        return $source;
    }

    /** @return list<string> the website's languages besides the default one, as they are now */
    private function aiTargets(): array
    {
        return array_values(array_diff($this->locales(), [app(SiteLocale::class)->default()]));
    }

    /** @param  array<string, string>  $texts  channel → label, for labels blank in this very request */
    private function aiFill(string $to, array $texts): void
    {
        foreach ($texts as $key => $label) {
            $i = $this->indexOf($key);
            if ($i !== null) {
                $this->channels[$i]['tips'] = [...$this->rows()[$i]['tips'], $to => $label];
                $this->aiLabels[$to][$key] = $label;
            }
        }
    }

    /** @param  array{todo: list<string>, done: list<string>, rest: list<string>, why: string, labels: int, words: int, long: int, missed: int}  $run */
    private function aiTell(array $run): void
    {
        $said = [];
        if ($run['done'] !== []) {
            $said[] = __($run['rest'] === [] ? 'admin.fc.ai_done' : 'admin.fc.ai_done_langs', [
                'count' => $run['labels'],
                'langs' => self::aiNames($run['done']),
                'words' => self::aiNumber($run['words']),
                'left' => self::aiNumber($this->aiWords['left'] ?? 0),
            ]);
        }
        if ($run['missed'] > 0) {
            $said[] = __('admin.fc.ai_missed', ['count' => $run['missed']]);
        }
        if ($run['long'] > 0) {
            $said[] = __('admin.fc.ai_long', ['count' => $run['long'], 'max' => FloatingContact::MAX_LABEL]);
        }
        if ($run['rest'] !== []) {
            $said[] = __('admin.fc.ai_rest', ['langs' => self::aiNames($run['rest']), 'why' => $run['why']]);
        }
        if ($said === []) {
            $this->notify(Cast::string(__('admin.fc.ai_none')), 'info');

            return;
        }
        // whatever is still missing stays on the page until closed; a clean run says so and goes
        $this->notify(implode(' ', array_map(Cast::string(...), $said)), $run['rest'] !== [] || $run['long'] > 0 || $run['missed'] > 0 ? 'error' : 'success');
    }

    /** @param  list<string>  $codes */
    private static function aiNames(array $codes): string
    {
        return implode(', ', array_map(Locales::label(...), $codes));
    }

    private static function aiNumber(int $number): string
    {
        return number_format($number, 0, ',', '.');
    }
}
