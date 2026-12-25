<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Shared\Ai\AiWords;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Support\Cast;

/**
 * What the box «Nâng cấp bài viết / trang» offers for one text: its jobs, the most each costs, and why one is off;
 * and the box's sentences by code. The prices are AiTextRuns::price, so the sum shown is the sum a start holds.
 *
 * A job over the whole text leaves the opening to the job for it (AiTextPlan), so «Rà chính tả» has two prices:
 * alone (`most`) and beside «Viết lại phần mở đầu» (`beside`). «Viết lại toàn bài» stands instead of both.
 *
 * @phpstan-type JobOffer array{most: int, beside: int, grows: int, why: string}
 * @phpstan-type Offer array{mark: string, words: int, sections: int, images: int, long: int, jobs: array<string, JobOffer>}
 */
final class AiTextOffer
{
    /** The jobs in the order of the box, each with the words it adds (Headings: LONG). */
    private const array JOBS = ['headings' => 0, 'sections' => 130, 'outro' => 55, 'intro' => 0, 'polish' => 0, 'rewrite' => 0];

    /** From how many words on a stretch of text without a heading is a long one; the box offers one heading for each. */
    private const int LONG = 120;

    /** The fewest words of a text for which the box offers the job. */
    private const array NEEDS = ['intro' => 60, 'polish' => 40];

    /** @return Offer */
    public static function of(AiTextSource $source, string $locale, string $type): array
    {
        $passages = $source->passages(app(EntryPassages::class));
        $words = self::words($passages);
        $long = self::longParts($passages);
        $runs = app(AiTextRuns::class);
        $alone = $runs->price($source, self::made(['headings', 'sections', 'outro', 'polish'], $long), $locale);
        $both = $runs->price($source, self::made(['intro', 'polish'], $long), $locale);
        $all = $runs->price($source, self::made(['rewrite'], $long), $locale);
        $prices = [...$both['jobs'], ...$alone['jobs'], ...$all['jobs']];
        $faults = [...$both['why'], ...$alone['why'], ...$all['why']];
        unset($faults['polish']);
        $faults += array_intersect_key($alone['why'], ['polish' => true]);
        $jobs = [];
        foreach (self::JOBS as $key => $grows) {
            $why = $words < (self::NEEDS[$key] ?? 0) || ($key === 'headings' && $long === 0) ? 'nothing' : ($faults[$key] ?? '');
            $most = $why === '' ? $prices[$key] : 0;
            $jobs[$key] = ['most' => $most, 'beside' => $key === 'polish' && $why === '' ? $both['jobs']['polish'] : $most, 'grows' => $grows, 'why' => $why];
        }
        $html = (string) json_encode([$source->html, $source->blocks], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return [
            'mark' => md5($type.$locale.$html), 'words' => $words,
            'sections' => count(array_filter($passages, static fn (Passage $passage): bool => $passage->kind->value === 'heading')),
            // a picture in a text, and a block's own, named by its media key
            'images' => (int) preg_match_all('~<img\b|"[a-z0-9-]+-[0-9a-f]{12}"~i', $html),
            'long' => $long, 'jobs' => $jobs,
        ];
    }

    /**
     * The jobs of $keys for a start, in the order of the box; null when the offer does not have them all at once.
     *
     * @param  Offer  $offer
     * @param  list<string>  $keys
     * @return list<AiTextJob>|null
     */
    public static function jobs(array $offer, array $keys): ?array
    {
        $has = static fn (string $key): bool => in_array($key, $keys, true);
        $known = array_filter($keys, static fn (string $key): bool => ($offer['jobs'][$key]['why'] ?? 'nothing') === '');
        $twice = $has('rewrite') && ($has('intro') || $has('polish'));
        if ($keys === [] || $known !== $keys || $twice || ($has('intro') && $has('polish') && $offer['jobs']['polish']['beside'] === 0)) {
            return null;
        }

        return self::made(array_values(array_filter(array_keys(self::JOBS), $has)), $offer['long']);
    }

    /** What a code of AiEntryRights or of AiTextRuns means for the person, of a post or a page. $need: the words that were asked for; $job: the job it is about. */
    public static function sentence(string $code, string $type, int $need = 0, string $job = ''): string
    {
        if (isset(self::JOBS[$job])) {
            return self::job($job, $type).': '.self::sentence($code, $type, $need);
        }
        if ($code === 'quota') {
            $state = app(AiWordQuota::class)->state();

            return $state['left'] > 0 && $need > 0 ? AiWordsShort::tooFew($need, $state) : AiWordsShort::out();
        }
        if (in_array($code, ['language', 'approved_later'], true)) {
            return AiPostDrafts::sentence($code);
        }

        return Cast::string(__('entries.upgrade_ai.err_'.$code, ['noun' => self::noun($type)]));
    }

    /** The name of a job, whatever the text holds. */
    public static function job(string $key, string $type): string
    {
        return Cast::string(__('entries.upgrade_ai.job_'.$key.($key === 'headings' ? '_any' : ''), ['noun' => self::noun($type)]));
    }

    public static function noun(string $type): string
    {
        return Cast::string(__('entries.upgrade_ai.noun_'.($type === 'page' ? 'page' : 'post')));
    }

    /** @param  list<Passage>  $passages */
    public static function words(array $passages): int
    {
        return AiWords::count(array_map(static fn (Passage $passage): string => $passage->text, $passages));
    }

    /** @param  list<Passage>  $passages */
    private static function longParts(array $passages): int
    {
        $parts = [[]];
        foreach ($passages as $passage) {
            if ($passage->kind->value === 'heading') {
                $parts[] = [];
            } else {
                $parts[array_key_last($parts)][] = $passage->text;
            }
        }

        return count(array_filter($parts, static fn (array $texts): bool => AiWords::count($texts) >= self::LONG));
    }

    /**
     * @param  list<string>  $keys
     * @return list<AiTextJob>
     */
    private static function made(array $keys, int $long): array
    {
        return array_map(static fn (string $key): AiTextJob => new AiTextJob(EditInstruction::from($key), $key === 'headings' ? max(1, $long) * EditInstruction::HEADING_WORDS : self::JOBS[$key]), $keys);
    }
}
