<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiPostBriefForm;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiSeoRun;
use App\Modules\Admin\Support\Ai\SiteTranslationBrief;
use App\Modules\Admin\Support\Locales;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Support\Cast;
use Livewire\Attributes\Locked;

/**
 * The brief step of the writing panel. Its fields are the browser's until start(): every read of them goes
 * through AiPostBriefForm, and AiPostDrafts::start() refuses what is over a limit, with the text left as typed.
 */
trait EditsAiPostBrief
{
    /** The choice of a kind that is no PostKind. */
    private const string SEO_ONLY = 'seo';

    /** @var array<string, mixed> what the browser holds; AiPostBriefForm::read() puts it in shape */
    public array $form = [];

    public string $keywordDraft = '';

    public string $materialDraft = '';

    /** Whether the part for own material is open. */
    public bool $more = false;

    /**
     * The kind «Chỉ tiêu đề & mô tả SEO»: no post is written, so nothing here starts a draft while it is chosen. The
     * panel asks the editor for its own suggestion (SuggestsSeoInWriter). The brief typed for a post stays.
     */
    #[Locked]
    public bool $seoOnly = false;

    /**
     * The person went back to the brief though a suggestion is there. Choosing the kind and opening the panel lead to
     * the suggestion, which is paid for, before the button that asks for another. Only what is drawn turns on it.
     */
    public bool $seoBack = false;

    /** One choice of the brief; a value that is not on its list leaves the kind's own. */
    public function choose(string $field, string $value): void
    {
        if ($field === 'kind') {
            $this->seoOnly = $value === self::SEO_ONLY && $this->step === 'brief';
            $this->seoBack = false;
            if ($this->seoOnly) {
                $this->say('');

                return;
            }
        }
        $form = AiPostBriefForm::read($this->form);
        if ($field === 'kind') {
            $kind = PostKind::tryFrom($value);
            $this->form = $kind === null ? $form : AiPostBriefForm::withKind($form, $kind);
        } elseif (in_array($field, ['audience', 'tone', 'length'], true)) {
            $this->form = AiPostBriefForm::read([...$form, $field => $value]);
        }
    }

    /** Tick or untick a part (`extras`) or a style rule (`rules`). */
    public function toggle(string $list, string $value): void
    {
        if (! in_array($list, ['extras', 'rules'], true)) {
            return;
        }
        $form = AiPostBriefForm::read($this->form);
        $has = in_array($value, $form[$list], true);
        $this->form = AiPostBriefForm::read([...$form, $list => $has ? array_values(array_diff($form[$list], [$value])) : [...$form[$list], $value]]);
    }

    public function addKeyword(): void
    {
        $this->form = AiPostBriefForm::withKeyword(AiPostBriefForm::read($this->form), $this->keywordDraft);
        $this->keywordDraft = '';
    }

    public function addMaterial(): void
    {
        $this->form = AiPostBriefForm::withMaterial(AiPostBriefForm::read($this->form), $this->materialDraft);
        $this->materialDraft = '';
    }

    /** Take entry $at (from 0) out of the further keywords, the links or the reference texts. */
    public function drop(string $list, int $at): void
    {
        if (! in_array($list, ['further', 'links', 'references'], true)) {
            return;
        }
        $form = AiPostBriefForm::read($this->form);
        $form[$list] = array_values(array_diff_key($form[$list], [$at => true]));
        $this->form = AiPostBriefForm::read($form);
    }

    /** Start the topic from the post's title when nothing was typed. */
    private function seedTopic(): void
    {
        $form = AiPostBriefForm::read($this->form);
        if (trim($form['topic']) === '') {
            $this->form = [...$form, 'topic' => trim($this->title)];
        }
    }

    private function brief(): PostBrief
    {
        $site = app(SiteTranslationBrief::class)->site($this->locale, $this->locale);
        // the website's own lines are cut to their limit: the person cannot shorten them here
        $most = PostBriefLimits::configured()->aboutLine;
        $about = array_values(array_filter(
            array_map(static fn (?string $line): string => mb_substr($line ?? '', 0, $most), [$site['tagline'], $site['about']]),
            static fn (string $line): bool => $line !== '',
        ));

        return AiPostBriefForm::brief($this->form, $this->locale, $site['brand'], $about);
    }

    /**
     * What the brief's view shows beside the form.
     *
     * @return array<string, mixed>
     */
    private function briefData(): array
    {
        $form = AiPostBriefForm::read($this->form);
        $brief = AiPostBriefForm::brief($form, $this->locale);

        return [
            'form' => $form,
            'kind' => $brief->kind,
            'brand' => app(SiteTranslationBrief::class)->site($this->locale, $this->locale)['brand'],
            'languageName' => Locales::label($this->locale),
            'fromTitle' => trim($this->title) !== '' && trim($form['topic']) === trim($this->title),
            'summary' => implode(' · ', array_filter([
                trim($form['notes']) !== '' ? Cast::string(__('entries.write_ai.more_notes')) : '',
                ($count = count($form['links']) + count($form['references'])) > 0 ? Cast::string(__('entries.write_ai.more_refs', ['n' => $count])) : '',
                Cast::string(__('entries.write_ai.more_rules', ['n' => count($form['rules'])])),
            ])),
            'price' => AiPostDrafts::estimate($brief),
        ];
    }

    /**
     * What the kind «Chỉ tiêu đề & mô tả SEO» shows; onPair: the suggestion is on screen, the second step of the
     * kind; seoOut: no word is left and the card on top says so, so it is not said again. Its price is AiSeoRun's.
     *
     * @return array<string, mixed>
     */
    private function seoData(int $left): array
    {
        $most = AiSeoRun::units();

        return [
            'onPair' => ! $this->seoBack && ($this->seo['pair'] ?? null) !== null,
            'most' => $most,
            'least' => min(AiSeoRun::MIN_CHARGE, $most),
            'seoOut' => $left < 1 && ($this->seo['why'] ?? null) === null,
            'seoWhy' => $this->seo['why'] ?? ($left < $most ? AiSeoRun::short($left).' '.Cast::string(__('entries.seo_ai.buy')) : null),
        ];
    }
}
