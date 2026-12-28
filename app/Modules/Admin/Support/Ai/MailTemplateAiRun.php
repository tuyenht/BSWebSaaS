<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\MailTemplate;
use App\Modules\Admin\Models\PlatformMailTemplate;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Mail\MailTemplateCatalog;
use App\Modules\Admin\Support\Mail\MailTemplateCopies;
use App\Modules\Admin\Support\Mail\MailTemplateDefaults;
use App\Modules\Admin\Support\Mail\MailTemplateRenderer;
use App\Modules\Admin\Support\Mail\MailTemplateStore;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Dịch N mẫu còn thiếu» / «Dịch bản X» of «Mẫu thư»: one automatic mail's wording in the website's
 * default language, translated into ONE language that has no copy of it yet, and kept as the website's
 * own copy. The screen runs one such part after another (EmailTemplates::aiPart), each a web request.
 *
 *  - The source is the text the mail goes out with in the default language: the website's copy, else the
 *    platform's, else the wording in code. A subject or body still worded as the code has it takes the
 *    code's own wording in the other language, where there is one: that part is never sent nor charged.
 *  - Fill only: a language that has a copy is refused before the AI is called, and at write time the
 *    source must still be the one read and the target still without a copy (the source's row is locked,
 *    the copy is an INSERT that never replaces). A text saved or put back meanwhile stays as it is.
 *  - A translation must keep the variables, the links and the tags of its source, and fit the fields;
 *    otherwise it is not kept, and the member is told which template. Neither is one still in the
 *    source language (MailAnswerLanguage).
 *  - The words are held and charged as the other AI jobs' (AiTask::Translate through AiGateway): the
 *    source words sent are held before the call and charged once the copy is written, in the same
 *    savepoint. A call that writes nothing charges nothing, is recorded with its cost and counts
 *    toward the pause after repeated failures; a rollback of the request takes the charge and the copy
 *    back together.
 *  - A copy that holds the AI's words is marked with it until someone saves it (MailTemplateStore::add);
 *    one worded by the code alone is not.
 *  - One part of a website at a time (the job's lock, kept until the request commits, so the next part
 *    sees what this one wrote).
 *
 * The caller authorizes first, and gives a template the website may word and one of its languages.
 * Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Texts array{subject: string, body: string}
 * @phpstan-type Result array{ok: bool, stop: bool, message: string, words: int, left: int|null, changed?: bool}
 */
final readonly class MailTemplateAiRun
{
    /** The lock every part of a website's templates takes. */
    public const string JOB = 'mail-templates';

    /** Characters one call may send per word of `bs-ai.translate.max_words`, markup included (as AiTranslationRun). */
    private const int CHARS_PER_WORD = 12;

    public function __construct(
        private AiGateway $ai,
        private AiWordQuota $quota,
        private SiteLocale $locales,
        private MailTemplateDefaults $defaults,
        private MailTemplateRenderer $renderer,
        private MailTemplateStore $store,
        private SiteIdentity $identity,
    ) {}

    /**
     * How many AI words these missing copies take together (at most two queries, whatever their number).
     *
     * @param  list<array{key: string, lang: string}>  $jobs
     */
    public function words(array $jobs): int
    {
        $sources = $this->sources(array_values(array_unique(array_column($jobs, 'key'))));
        $words = 0;
        foreach ($jobs as $job) {
            $source = $sources[$job['key']] ?? null;
            $words += $source === null ? 0 : self::count($this->parts($job['key'], $source, $job['lang'])['send']);
        }

        return $words;
    }

    /**
     * One part. `stop`: the next part would be refused or fail the same way, so the run ends here.
     * `changed`: someone wrote the source or this very copy meanwhile, so the language may have its copy.
     *
     * @return Result
     */
    public function run(string $key, string $to): array
    {
        $names = ['name' => Cast::string(__('admin.mt_n_'.$key)), 'lang' => Cast::string(Locales::label($to))];
        $changed = Cast::string(__('admin.mt_ai_changed', $names));
        if (! AiGateway::enabled(AiTask::Translate)) {
            return self::stop(__('entries.ai.off'));
        }
        $source = $this->sources([$key])[$key] ?? null;
        if ($source === null || MailTemplateCopies::read($key)->has($key, $to)) {
            return self::skip($changed, true);
        }
        ['ships' => $ships, 'send' => $send] = $this->parts($key, $source, $to);
        if ($send === []) {
            $kept = DB::transaction(fn (): bool => $this->write($key, $to, $source, [...$source, ...$ships], false));

            return $kept
                ? ['ok' => true, 'stop' => false, 'message' => '', 'words' => 0, 'left' => $this->quota->state()['left']]
                : self::skip($changed, true);
        }

        $units = self::count($send);
        $max = max(1, Cast::int(config('bs-ai.translate.max_words'), 4000));
        if ($units > $max || array_sum(array_map(mb_strlen(...), $send)) > $max * self::CHARS_PER_WORD) {
            return self::skip(__('admin.mt_ai_long', $names));
        }
        $state = $this->quota->state($this->ai->period());
        if ($state['left'] < $units) {
            return self::stop(AiWordsShort::tooFew($units, $state));
        }
        $siteId = app(CurrentSite::class)->id();
        $paused = $this->ai->pausedFor(AiTask::Translate, $siteId);
        if ($paused === null) {
            return self::stop(__('entries.ai.err_busy'));
        }
        if ($paused > 0) {
            return self::stop(__('entries.ai.err_paused', ['minutes' => max(1, (int) ceil($paused / 60))]));
        }
        $slot = $this->ai->acquire(AiTask::Translate, $siteId, self::JOB);
        if ($slot === null) {
            return self::stop(__('entries.ai.err_busy'));
        }

        $reached = false;
        $charged = false;
        try {
            // read again under the lock: a part that wrote this copy lets the lock go only after its commit
            if (! $this->still($key, $to, $source)) {
                return self::skip($changed, true);
            }
            $why = match ($this->ai->reserve($slot, $units, $state['limit'])) {
                AiReserve::Held => null,
                AiReserve::Full => 'entries.ai.err_held',
                AiReserve::Expiring => AiWordsShort::expiringKey(),
                AiReserve::Busy => 'entries.ai.err_busy',
            };
            if ($why !== null) {
                return self::stop(__($why));
            }
            $reached = true;
            $slot->begin();
            try {
                $answers = $this->ai->translate(array_values($send), $this->locales->default(), $to, null, $slot);
            } catch (Throwable $e) {
                report($e);
                $answers = [];
            }
            $texts = [...$source, ...$ships];
            foreach (array_keys($send) as $i => $field) {
                $answer = $answers[$i] ?? null;
                if (! is_string($answer) || trim($answer) === '') {
                    $this->spent($slot, 'failed', 'no_answer');

                    return self::stop(__('entries.ai.err_failed'));
                }
                $texts[$field] = $answer;
            }
            $texts = $this->kept($key, $source, $texts, array_keys($send));
            if ($texts === null) {
                $this->spent($slot, 'skipped', 'markup');

                return self::skip(__('admin.mt_ai_lost', $names));
            }
            if (MailAnswerLanguage::untranslated($send, array_intersect_key($texts, $send), $this->locales->default(), $to, $this->names($this->locales->default(), $to))) {
                $this->spent($slot, 'skipped', 'untranslated');

                return self::skip(__('admin.mt_ai_same', $names));
            }
            // the copy and its charge in one savepoint: neither is ever kept without the other
            $used = DB::transaction(function () use ($key, $to, $source, $texts, $slot, $units, $changed): int {
                if (! $this->write($key, $to, $source, $texts, true)) {
                    throw new AiWriteRefused($changed);
                }

                return $this->ai->settle($slot, 'ok', $units)
                    ?? throw new AiWriteRefused(Cast::string(__('entries.ai.err_failed')));
            });
            $charged = true;
        } catch (AiWriteRefused $e) {
            // nothing written, nothing charged: the paid call is recorded and counts toward the pause
            $slot->unsettled();
            $this->spent($slot, 'skipped', 'refused');

            return self::skip($e->getMessage(), $e->getMessage() === $changed);
        } catch (Throwable $e) {
            $slot->unsettled();
            if ($reached) {
                $this->ai->failed(AiTask::Translate, $siteId);
            }

            throw $e;
        } finally {
            if (! $charged) {
                $slot->release();
            }
        }
        $ai = $this->ai;
        DB::afterCommit(static fn () => $slot->release());
        DB::afterRollBack(static function () use ($ai, $slot): void {
            $ai->failed(AiTask::Translate, $slot->siteId);
            $slot->unsettled();
            $slot->release();
        });

        return ['ok' => true, 'stop' => false, 'message' => '', 'words' => $units, 'left' => AiWordQuota::charged($state, $used)['left']];
    }

    /**
     * The templates' texts in the website's default language, as their mails go out today, cleaned; a
     * template with no text in that language is left out.
     *
     * @param  list<string>  $keys
     * @return array<string, Texts>
     */
    private function sources(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $from = $this->locales->default();
        $rows = [];
        foreach (PlatformMailTemplate::query()->whereIn('template_key', $keys)->where('locale', $from)->get(['template_key', 'subject', 'body']) as $row) {
            $rows[$row->template_key] = ['subject' => $row->subject, 'body' => $row->body];
        }
        foreach (MailTemplate::query()->whereIn('template_key', $keys)->where('locale', $from)->get(['template_key', 'subject', 'body']) as $row) {
            $rows[$row->template_key] = ['subject' => $row->subject, 'body' => $row->body];
        }
        $texts = [];
        foreach ($keys as $key) {
            $text = $rows[$key] ?? ($this->defaults->has($key, $from) ? $this->defaults->for($key, $from) : null);
            if ($text !== null) {
                $texts[$key] = $this->clean($text);
            }
        }

        return $texts;
    }

    /**
     * What of a source is worded in code for $to already (`ships`: the source's field is still the
     * code's own wording), and what must be sent to the AI (`send`).
     *
     * @param  Texts  $source
     * @return array{ships: array{subject?: string, body?: string}, send: array{subject?: string, body?: string}}
     */
    private function parts(string $key, array $source, string $to): array
    {
        $from = $this->locales->default();
        if (! $this->defaults->has($key, $from) || ! $this->defaults->has($key, $to)) {
            return ['ships' => [], 'send' => $source];
        }
        $here = $this->clean($this->defaults->for($key, $from));
        $there = $this->clean($this->defaults->for($key, $to));
        $ships = [];
        $send = [];
        foreach (['subject', 'body'] as $field) {
            if ($source[$field] === $here[$field]) {
                $ships[$field] = $there[$field];
            } else {
                $send[$field] = $source[$field];
            }
        }

        return ['ships' => $ships, 'send' => $send];
    }

    /**
     * The copy as it is stored, or null when a translated field lost or gained a variable, a link or a
     * tag of its source, says nothing, or is longer than the field.
     *
     * @param  Texts  $source
     * @param  Texts  $texts
     * @param  list<'subject'|'body'>  $sent
     * @return Texts|null
     */
    private function kept(string $key, array $source, array $texts, array $sent): ?array
    {
        $links = array_filter(MailTemplateCatalog::TEMPLATES[$key]['required'] ?? [], MailTemplateCatalog::isLinkVar(...));
        $texts = $this->clean($texts);
        $texts['body'] = MailTemplateRenderer::exposeLinks($texts['body'], $links);
        $source['body'] = MailTemplateRenderer::exposeLinks($source['body'], $links);
        foreach ($sent as $field) {
            if (self::marks($texts[$field]) !== self::marks($source[$field]) || preg_match('/[\p{L}\p{N}]/u', PlainText::withoutTags($texts[$field])) !== 1) {
                return null;
            }
        }
        foreach ($links as $token) {
            if (! MailTemplateRenderer::hasLink($texts['body'], $token)) {
                return null;
            }
        }

        return mb_strlen($texts['subject']) <= MailTemplateCatalog::SUBJECT_MAX && mb_strlen($texts['body']) <= MailTemplateCatalog::BODY_MAX ? $texts : null;
    }

    /**
     * The website's brand, legal name, slogan and address in these languages, for the comparison of an answer
     * with its source only: a translation rightly keeps them as they are. The address part by part, as a mail
     * may hold some of them or put them otherwise; the others whole.
     *
     * @return list<string>
     */
    private function names(string ...$languages): array
    {
        $names = [];
        foreach ($languages as $language) {
            $identity = $this->identity->for($language) ?? [];
            foreach (['name', 'legal_name', 'tagline'] as $field) {
                $names[] = Cast::string($identity[$field] ?? null);
            }
            foreach (['address', 'address_line', 'ward', 'province'] as $field) {
                array_push($names, ...(preg_split('/[,;\r\n]+|\s[-–—]\s/u', Cast::string($identity[$field] ?? null)) ?: []));
            }
        }

        return array_values(array_unique(array_filter(array_map(trim(...), $names), static fn (string $name): bool => $name !== '')));
    }

    /**
     * What a translation must not change: the variables in its words, the braces around none (a
     * `{{name}}` would be mailed with a pair of them), the link addresses and the tags (sorted: another
     * language may order a sentence differently; a variable counts once).
     *
     * @return array{vars: list<string>, braces: string, links: list<string>, tags: list<string>}
     */
    private static function marks(string $text): array
    {
        $words = PlainText::withoutTags($text);
        preg_match_all('/\{[a-z][a-z0-9_]*\}/i', $words, $vars);
        $braces = (string) preg_replace(['/\{[a-z][a-z0-9_]*\}/i', '/[^{}]+/'], '', $words);
        preg_match_all('/\bhref="([^"]*)"/i', $text, $links);
        preg_match_all('/<\/?[a-z][a-z0-9]*/i', $text, $tags);
        $vars = array_values(array_unique($vars[0]));
        $links = $links[1];
        $tags = array_map(strtolower(...), $tags[0]);
        sort($vars);
        sort($links);
        sort($tags);

        return ['vars' => $vars, 'braces' => $braces, 'links' => $links, 'tags' => $tags];
    }

    /**
     * Keeps the copy while its source is still $source and the language still has none; false (nothing
     * written) when either changed since it was read. $ai: the AI wrote words of it.
     *
     * @param  Texts  $source
     * @param  Texts  $texts
     */
    private function write(string $key, string $to, array $source, array $texts, bool $ai): bool
    {
        // the website's row of the source, locked until the request commits: a save or «Về mẫu gốc» of
        // it is either seen by the reads below or waits, and a waiting «Về mẫu gốc» then takes this copy
        // away too (MailTemplateStore::forgetAll)
        MailTemplate::query()->where('template_key', $key)->where('locale', $this->locales->default())->lockForUpdate()->first(['id']);

        return $this->still($key, $to, $source) && $this->store->add($key, $to, $texts['subject'], $texts['body'], $ai);
    }

    /**
     * Whether the source is still $source and the language still has no copy, as stored now.
     *
     * @param  Texts  $source
     *
     * @phpstan-impure
     */
    private function still(string $key, string $to, array $source): bool
    {
        return ($this->sources([$key])[$key] ?? null) === $source && ! MailTemplateCopies::read($key)->has($key, $to);
    }

    /** A call that wrote nothing: counted toward the pause and recorded, its hold going with the record (best effort). */
    private function spent(AiSlot $slot, string $status, string $code): void
    {
        $this->ai->failed(AiTask::Translate, $slot->siteId);
        try {
            DB::transaction(fn () => $this->ai->settle($slot, $status, 0, $code));
        } catch (Throwable $e) {
            $slot->unsettled();
            report($e);
        }
    }

    /**
     * @param  Texts  $texts
     * @return Texts
     */
    private function clean(array $texts): array
    {
        return ['subject' => MailTemplateRenderer::plainSubject($texts['subject']), 'body' => $this->renderer->clean($texts['body'])];
    }

    /** @param  array{subject?: string, body?: string}  $send */
    private static function count(array $send): int
    {
        return $send === [] ? 0 : max(1, AiWordQuota::words(array_values($send)));
    }

    /** @return Result */
    private static function stop(mixed $message): array
    {
        return ['ok' => false, 'stop' => true, 'message' => Cast::string($message), 'words' => 0, 'left' => null];
    }

    /** @return Result */
    private static function skip(mixed $message, bool $changed = false): array
    {
        return ['ok' => false, 'stop' => false, 'message' => Cast::string($message), 'words' => 0, 'left' => null, 'changed' => $changed];
    }
}
