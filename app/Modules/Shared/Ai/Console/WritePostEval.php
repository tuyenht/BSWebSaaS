<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Console;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\AnthropicPostWriter;
use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostDigest;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\StyleRule;
use App\Modules\Shared\Support\Cast;
use JsonException;

/**
 * What `ai:eval write_post` does with one brief: writes the whole post as a job would (outline, every
 * row, titles and excerpt) and says how many words, tokens and US dollars it took, how many answers needed
 * the repair call, how many figures were left to be read again and which steps failed. A row that fails is
 * left out and the next one written. No website, no quota, nothing stored; no text of a post is given back.
 */
final class WritePostEval
{
    public const array HEAD = ['Model', 'Brief', 'Words (written / asked)', 'Calls', 'Repairs', 'Tokens in (cache read)', 'Tokens out', 'Cost (USD)', 'Figures to read again', 'Failed steps'];

    /** The most provider calls one post may take: the outline, every row and the titles, each with its repair. */
    public static function mostCalls(bool $repair): int
    {
        return (1 + PostOutline::MAX_ROWS + 1) * ($repair ? 2 : 1);
    }

    /** @return list<string> one line of the table, under HEAD */
    public static function run(string $name, PostBrief $brief, string $model, bool $repair): array
    {
        $writer = new AnthropicPostWriter($model, $repair);
        $limits = PostBriefLimits::configured();
        $meter = new AiUsageMeter;
        $steps = 0;
        $toRead = 0;
        $words = 0;
        $failed = [];
        try {
            $steps++;
            $written = $writer->outline($brief, $meter);
            $outline = $written->outline;
            $toRead += count($written->toRead);
            $sections = [];
            // the rows that sum the post up come last, with what they sum up
            $summing = array_filter($outline->rows, static fn (PostOutlineRow $row): bool => $row->extra?->sumsUp() === true);
            foreach ([...array_keys(array_diff_key($outline->rows, $summing)), ...array_keys($summing)] as $i) {
                $steps++;
                $digest = isset($summing[$i]) ? PostDigest::of($outline, $sections, $limits->digest) : '';
                $previous = isset($sections[$i - 1]) ? $sections[$i - 1]->ending($limits->previous) : '';
                try {
                    $sections[$i] = $writer->section($brief, $outline, $i, $previous, $digest, meter: $meter);
                    $words += $sections[$i]->words();
                    $toRead += count($sections[$i]->toRead);
                } catch (PostWriterException $e) {
                    $failed[] = 'row '.($i + 1).' '.$e->failure->value;
                }
            }
            $steps++;
            $toRead += count($writer->finish($brief, $outline, PostDigest::of($outline, $sections, $limits->digest), $meter)->toRead);
        } catch (PostWriterException $e) {
            $failed[] = ($steps === 1 ? 'outline ' : 'titles ').$e->failure->value.($e->problem === null ? '' : ' ('.$e->problem->field.' '.$e->problem->fault->value.')');
        }
        $cost = AiGateway::modelCostMicroUsd($model, $meter->inputTokens(), $meter->outputTokens(), $meter->cacheReadTokens(), $meter->cacheWriteTokens());

        return [
            $model, $name, $words.' / '.$brief->words(), (string) $meter->calls(), (string) max(0, $meter->calls() - $steps),
            $meter->inputTokens().' ('.$meter->cacheReadTokens().')', (string) $meter->outputTokens(), number_format($cost / 1_000_000, 4), (string) $toRead, implode(', ', $failed),
        ];
    }

    /**
     * The briefs of a folder, by name; a file that holds none stands with null.
     *
     * @return array<string, PostBrief|null>
     */
    public static function briefs(string $dir): array
    {
        $briefs = [];
        foreach (glob(rtrim($dir, '/').'/*.json') ?: [] as $file) {
            try {
                $data = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $data = null;
            }
            $briefs[basename($file, '.json')] = self::brief(Cast::arr($data));
        }

        return $briefs;
    }

    /**
     * A brief from a file's values; what the file does not name is what the kind starts from.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function brief(array $data): ?PostBrief
    {
        $text = static fn (string $key): string => trim(Cast::string($data[$key] ?? null));
        $kind = PostKind::tryFrom($text('kind'));
        if ($kind === null || $text('topic') === '' || $text('language') === '') {
            return null;
        }
        $links = [];
        foreach (Cast::arr($data['links'] ?? null) as $link) {
            $link = Cast::arr($link);
            $links[] = new PostLink(Cast::string($link['url'] ?? null), Cast::string($link['title'] ?? null));
        }

        return new PostBrief(
            topic: $text('topic'),
            kind: $kind,
            audience: PostAudience::tryFrom($text('audience')) ?? $kind->defaultAudience(),
            tone: PostTone::tryFrom($text('tone')) ?? $kind->defaultTone(),
            length: PostLength::tryFrom($text('length')) ?? $kind->defaultLength(),
            language: $text('language'),
            keyword: $text('keyword'),
            furtherKeywords: Cast::strings($data['further_keywords'] ?? null),
            extras: isset($data['extras']) ? array_values(array_filter(array_map(PostExtra::tryFrom(...), Cast::strings($data['extras'])))) : $kind->defaultExtras(),
            rules: isset($data['rules']) ? array_values(array_filter(array_map(StyleRule::tryFrom(...), Cast::strings($data['rules'])))) : $kind->defaultRules(),
            notes: $text('notes'),
            links: $links,
            references: Cast::strings($data['references'] ?? null),
            brand: $text('brand') !== '' ? $text('brand') : null,
            about: Cast::strings($data['about'] ?? null),
        );
    }
}
