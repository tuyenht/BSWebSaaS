<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Support\PlainText;

/**
 * Reads what a post writer's provider answered, trusting none of it: the exact shape and no other field,
 * plain text only (PostText), the language asked, no AI service named, sources among the customer's links
 * alone. Anything else makes the whole answer a refused one, with what to fix. An answer in order comes
 * back typed, with the figures the customer's texts do not hold (PostFigures) beside it. Deterministic,
 * no AI. Pure and stateless.
 *
 * The manner of writing is the one part that never refuses an answer: it is read only when posts to learn from were
 * sent, its known choices are taken (VoiceManner::read) and anything else in it is dropped unread.
 */
final class PostAnswerReader
{
    /** The most blocks, and the most entries of a list, table, question list or source list. */
    public const int BLOCKS = 40;

    public const int ENTRIES = 30;

    public const int COLUMNS = 6;

    /** The most characters of one text: a paragraph far over what a reader takes in is a failed answer. */
    public const int TEXT = 2000;

    public const int TITLES = 3;

    /** A title or excerpt shorter than its least says nothing; the excerpt's most is what a post can store. */
    public const int TITLE_MIN = 8;

    public const int TITLE_MAX = 110;

    public const int EXCERPT_MIN = 30;

    public const int EXCERPT_MAX = 255;

    /** The most words an answered row may plan before they are fitted: over twice the longest post, so no plan at all. */
    private const int ROW_WORDS = 10_000;

    /** A section may be this much shorter or longer than its row planned (sources are not measured). */
    private const float LEAST = 0.4;

    private const float MOST = 2.0;

    /** Words over MOST that any section may have: a short row holds little to divide. */
    private const int SLACK = 40;

    /**
     * @param  array<array-key, mixed>  $answer
     * @return PostReading<WrittenOutline>
     */
    public static function outline(PostBrief $brief, array $answer): PostReading
    {
        $voice = [];
        if (($brief->voice->samples ?? []) !== []) {
            $voice = VoiceManner::read($answer['voice'] ?? null, $brief->language);
            unset($answer['voice']);
        }
        $list = self::fields($answer, ['rows'])['rows'] ?? null;
        if (! is_array($list) || ! array_is_list($list)) {
            return PostReading::refused(['Answer with `rows`, a list, and nothing else.']);
        }
        if (count($list) < PostOutline::MIN_ROWS || count($list) > PostOutline::MAX_ROWS) {
            return PostReading::refused(['The outline has '.count($list).' rows: write '.PostOutline::MIN_ROWS.' to '.PostOutline::MAX_ROWS.'.']);
        }
        $material = $brief->material();
        $given = self::given($brief);
        $problems = [];
        $rows = [];
        foreach ($list as $i => $value) {
            $row = self::row($value, 'Row '.($i + 1), $given, $problems);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        if ($problems !== []) {
            return PostReading::refused($problems);
        }

        // every ticked part has its one row, and no other part has any
        $wanted = $brief->rowExtras();
        foreach (PostExtra::cases() as $extra) {
            $count = count(array_filter($rows, static fn (PostOutlineRow $row): bool => $row->extra === $extra));
            $expected = in_array($extra, $wanted, true) ? 1 : 0;
            if ($count !== $expected) {
                $problems[] = $expected === 1 ? "Exactly one row must have the part \"{$extra->value}\"; {$count} have." : "No row may have the part \"{$extra->value}\".";
            }
        }
        if (array_filter($rows, static fn (PostOutlineRow $row): bool => $row->isContent()) === []) {
            $problems[] = 'At least one row must hold the content itself (part "none").';
        }
        $outline = (new PostOutline($rows))->fittedTo($brief->words());
        if (! $outline->fits($brief->words())) {
            $problems[] = "The rows cannot add up to {$brief->words()} words with ".PostOutline::MIN_WORDS.' to '.PostOutline::MAX_WORDS.' each: write '.($outline->words() > $brief->words() ? 'fewer' : 'more').' rows.';
        }
        $texts = array_map(static fn (PostOutlineRow $row): string => implode("\n", $row->texts()), $outline->rows);
        array_push($problems, ...self::said($brief, $texts, $texts, $material));

        return $problems === []
            ? new PostReading(new WrittenOutline($outline, $figures = PostFigures::unsupported($material, $texts), $voice), [], $figures)
            : PostReading::refused($problems);
    }

    /**
     * @param  array<array-key, mixed>  $answer
     * @return PostReading<WrittenSection>
     */
    public static function section(PostBrief $brief, PostOutline $outline, int $index, array $answer): PostReading
    {
        $list = self::fields($answer, ['blocks'])['blocks'] ?? null;
        if (! is_array($list) || ! array_is_list($list) || $list === []) {
            return PostReading::refused(['Answer with `blocks`, a list that is not empty, and nothing else.']);
        }
        if (count($list) > self::BLOCKS) {
            return PostReading::refused(['The section has '.count($list).' blocks: write at most '.self::BLOCKS.'.']);
        }
        $row = $outline->rows[$index];
        $material = $brief->material()."\n".$outline->ownText();
        $given = self::given($brief, $outline);
        $allowed = self::kinds($brief, $row);
        $problems = [];
        $blocks = [];
        foreach ($list as $i => $value) {
            $block = self::block($value, 'Block '.($i + 1), $brief, $allowed, $given, $problems);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }
        if ($problems !== []) {
            return PostReading::refused($problems);
        }
        $has = static fn (PostBlockKind $kind): bool => array_filter($blocks, static fn (PostBlock $block): bool => $block->kind === $kind) !== [];
        if ($row->extra !== null && ! $has($row->extra->block())) {
            $problems[] = "The section must have a block of the kind \"{$row->extra->block()->value}\".";
        }
        if ($row->isContent() && $brief->wants(PostExtra::ShortAnswer) && $blocks[0]->kind !== PostBlockKind::Definition) {
            $problems[] = 'The section must open with a "definition" block, the short answer.';
        }
        $section = new WrittenSection($blocks);
        if ($row->extra !== PostExtra::Sources) {
            $words = $section->words();
            if ($words < $row->words * self::LEAST || $words > $row->words * self::MOST + self::SLACK) {
                $problems[] = "The section has {$words} words: write about {$row->words}.";
            }
        }
        $texts = array_map(static fn (PostBlock $block): string => implode("\n", $block->texts()), $blocks);
        // a source keeps its own title, in whatever language it is
        $prose = array_map(static fn (PostBlock $block): string => implode("\n", $block->texts()), array_values(array_filter($blocks, static fn (PostBlock $block): bool => $block->kind !== PostBlockKind::Sources)));
        array_push($problems, ...self::said($brief, $texts, $prose, $material));

        return $problems === []
            ? new PostReading(new WrittenSection($blocks, $figures = PostFigures::unsupported($material, $texts)), [], $figures)
            : PostReading::refused($problems);
    }

    /**
     * @param  array<array-key, mixed>  $answer
     * @return PostReading<WrittenFinish>
     */
    public static function finish(PostBrief $brief, PostOutline $outline, array $answer): PostReading
    {
        $material = $brief->material()."\n".$outline->ownText();
        $given = self::given($brief, $outline);
        $fields = self::fields($answer, ['titles', 'excerpt']);
        $problems = [];
        $titles = $fields === null ? null : self::texts($fields['titles'], 'Title', self::TITLE_MAX, $given, $problems);
        $excerpt = $fields === null ? null : self::text($fields['excerpt'], 'The excerpt', self::EXCERPT_MAX, $given, $problems);
        if ($titles === null || $excerpt === null) {
            return PostReading::refused($problems !== [] ? $problems : ['Answer with `titles`, a list of '.self::TITLES.' texts, and `excerpt`, a text, and nothing else.']);
        }
        if (count(array_unique(array_map(mb_strtolower(...), $titles))) !== self::TITLES || count($titles) !== self::TITLES) {
            $problems[] = 'Write exactly '.self::TITLES.' titles, each different.';
        }
        foreach ($titles as $i => $title) {
            if (mb_strlen($title) < self::TITLE_MIN) {
                $problems[] = 'Title '.($i + 1).' is too short to say what the post is about.';
            }
        }
        if (mb_strlen($excerpt) < self::EXCERPT_MIN) {
            $problems[] = 'The excerpt is too short: write one or two whole sentences.';
        }
        $texts = [...$titles, $excerpt];
        array_push($problems, ...self::said($brief, $texts, $texts, $material));

        return $problems === []
            ? new PostReading(new WrittenFinish($titles, $excerpt, $figures = PostFigures::unsupported($material, $texts)), [], $figures)
            : PostReading::refused($problems);
    }

    /**
     * The kinds of block a row may hold: headings, paragraphs and lists always, the short answer in content
     * when it is ticked, and the kind of the part the row carries. No other: what the customer did not tick
     * is not written.
     *
     * @return non-empty-list<PostBlockKind>
     */
    public static function kinds(PostBrief $brief, PostOutlineRow $row): array
    {
        if ($row->extra === PostExtra::Sources) {
            return [PostBlockKind::Sources];
        }
        $kinds = [PostBlockKind::Heading, PostBlockKind::Paragraph, PostBlockKind::List];
        if ($row->isContent() && $brief->wants(PostExtra::ShortAnswer)) {
            $kinds[] = PostBlockKind::Definition;
        }
        if ($row->extra !== null) {
            $kinds[] = $row->extra->block();
        }

        return $kinds;
    }

    /**
     * Where an address written in an answer must stand: what the customer wrote, the links with it. Not the
     * pasted references: they are other people's texts, whose addresses are not the customer's to hand on.
     */
    private static function given(PostBrief $brief, ?PostOutline $outline = null): string
    {
        return implode("\n", [$brief->topic, $brief->keyword, ...$brief->furtherKeywords, (string) $brief->brand, ...$brief->about, $brief->notes, ...array_map(static fn (PostLink $link): string => $link->title."\n".$link->url, $brief->links), $outline?->ownText() ?? '']);
    }

    /**
     * What is wrong with the words themselves: the language, an AI service named.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $prose  the texts held to the language
     * @return list<string>
     */
    private static function said(PostBrief $brief, array $texts, array $prose, string $material): array
    {
        $problems = [];
        if (PostText::wrongLanguage($prose, $brief->language, $brief->brand, $material)) {
            $problems[] = 'The answer is not in the language asked for.';
        }
        if (PostText::namesService(implode("\n", $texts), $material)) {
            $problems[] = 'The answer names an AI service or speaks as an AI: write as the website.';
        }

        return $problems;
    }

    /** @param  list<string>  $problems */
    private static function row(mixed $value, string $name, string $given, array &$problems): ?PostOutlineRow
    {
        $fields = self::fields($value, ['heading', 'question', 'points', 'words', 'part']);
        if ($fields === null) {
            $problems[] = "{$name} must have `heading`, `question`, `points`, `words` and `part`, and nothing else.";

            return null;
        }
        $part = $fields['part'];
        $extra = is_string($part) ? PostExtra::tryFrom($part) : null;
        if ($part !== 'none' && $extra === null) {
            $problems[] = "{$name} has an unknown `part`.";
        }
        if (! is_int($fields['words']) || $fields['words'] < 1 || $fields['words'] > self::ROW_WORDS) {
            $problems[] = "{$name}: `words` must be a whole number from 1 to ".self::ROW_WORDS.'.';
        }
        $heading = self::text($fields['heading'], "{$name}, `heading`", PostBriefLimits::HEADING, $given, $problems);
        $points = $fields['points'] === [] ? [] : self::texts($fields['points'], "{$name}, point", PostBriefLimits::POINT, $given, $problems);
        if ($points !== null && count($points) > PostBriefLimits::POINTS) {
            $problems[] = "{$name} has too many points: write at most ".PostBriefLimits::POINTS.'.';
        }
        // a row that carries a part of its own (a summary, the sources) may answer no question
        $question = $fields['question'] === '' && $extra !== null && $extra !== PostExtra::Table
            ? ''
            : self::text($fields['question'], "{$name}, `question`", PostBriefLimits::QUESTION, $given, $problems);

        return $heading === null || $points === null || $question === null || ! is_int($fields['words'])
            ? null
            : new PostOutlineRow($heading, $question, $points, $fields['words'], $extra);
    }

    /**
     * @param  list<PostBlockKind>  $allowed
     * @param  list<string>  $problems
     */
    private static function block(mixed $value, string $name, PostBrief $brief, array $allowed, string $given, array &$problems): ?PostBlock
    {
        $kind = is_array($value) && is_string($value['kind'] ?? null) ? PostBlockKind::tryFrom($value['kind']) : null;
        if ($kind === null || ! in_array($kind, $allowed, true)) {
            $problems[] = "{$name} is of a kind this section may not hold: use only ".implode(', ', array_column($allowed, 'value')).'.';

            return null;
        }
        $fields = self::fields($value, ['kind', ...$kind->fields()]);
        if ($fields === null) {
            $problems[] = "{$name} ({$kind->value}) must have `kind` and `".implode('`, `', $kind->fields()).'`, and nothing else.';

            return null;
        }
        $before = count($problems);
        $block = match ($kind) {
            PostBlockKind::Heading => new PostBlock($kind, text: self::text($fields['text'], $name, PostBriefLimits::HEADING, $given, $problems) ?? ''),
            PostBlockKind::Paragraph, PostBlockKind::Definition, PostBlockKind::CallToAction => new PostBlock($kind, text: self::text($fields['text'], $name, self::TEXT, $given, $problems) ?? ''),
            PostBlockKind::List, PostBlockKind::Checklist, PostBlockKind::Summary, PostBlockKind::KeyPoints => new PostBlock($kind, items: self::texts($fields['items'], "{$name}, item", self::TEXT, $given, $problems) ?? []),
            PostBlockKind::Table => self::table($fields['head'], $fields['rows'], $name, $given, $problems),
            PostBlockKind::Questions => new PostBlock($kind, pairs: self::pairs($fields['pairs'], $name, $given, $problems)),
            PostBlockKind::Sources => new PostBlock($kind, links: self::links($fields['links'], $name, $brief, $given, $problems)),
        };

        return count($problems) === $before ? $block : null;
    }

    /** @param  list<string>  $problems */
    private static function table(mixed $head, mixed $rows, string $name, string $given, array &$problems): PostBlock
    {
        $columns = self::texts($head, "{$name}, column", PostBriefLimits::HEADING, $given, $problems) ?? [];
        if (count($columns) < 2 || count($columns) > self::COLUMNS) {
            $problems[] = "{$name}: a table has 2 to ".self::COLUMNS.' columns.';
        }
        if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || count($rows) > self::ENTRIES) {
            $problems[] = "{$name}: a table has 1 to ".self::ENTRIES.' rows.';

            return new PostBlock(PostBlockKind::Table);
        }
        $cells = [];
        foreach ($rows as $i => $row) {
            // an empty cell is one with nothing to say, not a fault
            $cells[] = self::texts($row, "{$name}, row ".($i + 1).', cell', self::TEXT, $given, $problems, mayBeEmpty: true) ?? [];
            if (count($cells[$i]) !== count($columns)) {
                $problems[] = "{$name}, row ".($i + 1).': give one cell for each column.';
            }
        }

        return new PostBlock(PostBlockKind::Table, head: $columns, rows: $cells);
    }

    /**
     * @param  list<string>  $problems
     * @return list<array{question: string, answer: string}>
     */
    private static function pairs(mixed $value, string $name, string $given, array &$problems): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::ENTRIES) {
            $problems[] = "{$name}: give 1 to ".self::ENTRIES.' questions.';

            return [];
        }
        $pairs = [];
        foreach ($value as $i => $pair) {
            $fields = self::fields($pair, ['question', 'answer']);
            if ($fields === null) {
                $problems[] = "{$name}, pair ".($i + 1).' must have `question` and `answer`, and nothing else.';

                continue;
            }
            $pairs[] = [
                'question' => self::text($fields['question'], "{$name}, question ".($i + 1), PostBriefLimits::QUESTION, $given, $problems) ?? '',
                'answer' => self::text($fields['answer'], "{$name}, answer ".($i + 1), self::TEXT, $given, $problems) ?? '',
            ];
        }

        return $pairs;
    }

    /**
     * Sources, each one of the customer's links (compared as addresses) and given back as the customer
     * wrote it, once.
     *
     * @param  list<string>  $problems
     * @return list<PostLink>
     */
    private static function links(mixed $value, string $name, PostBrief $brief, string $given, array &$problems): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $problems[] = "{$name}: list at least one source.";

            return [];
        }
        $sources = [];
        foreach ($brief->links as $link) {
            $key = PostLink::key($link->url);
            if ($key !== null) {
                $sources[$key] ??= $link;
            }
        }
        $links = [];
        foreach ($value as $i => $source) {
            $fields = self::fields($source, ['title', 'url']);
            $key = $fields !== null && is_string($fields['url']) ? PostLink::key($fields['url']) : null;
            if ($fields === null || $key === null || ! isset($sources[$key])) {
                $problems[] = "{$name}, source ".($i + 1).': use only a `title` and a `url` from the links given.';

                continue;
            }
            $title = self::text($fields['title'], "{$name}, source ".($i + 1), PostBriefLimits::HEADING, $given, $problems);
            if ($title !== null) {
                $links[$key] ??= new PostLink(trim($sources[$key]->url), $title);
            }
        }

        return array_values($links);
    }

    /**
     * A list of texts that is not empty, or null with the problems named.
     *
     * @param  list<string>  $problems
     * @return list<string>|null
     */
    private static function texts(mixed $value, string $name, int $max, string $given, array &$problems, bool $mayBeEmpty = false): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::ENTRIES) {
            $problems[] = "{$name}s: give a list of 1 to ".self::ENTRIES.' texts.';

            return null;
        }
        $texts = [];
        $whole = true;
        foreach ($value as $i => $text) {
            $read = $mayBeEmpty && $text === '' ? '' : self::text($text, $name.' '.($i + 1), $max, $given, $problems);
            $whole = $whole && $read !== null;
            $texts[] = $read ?? '';
        }

        return $whole ? $texts : null;
    }

    /**
     * One plain text, cleaned, or null with its problem named (never quoting it).
     *
     * @param  list<string>  $problems
     */
    private static function text(mixed $value, string $name, int $max, string $given, array &$problems): ?string
    {
        $text = is_string($value) ? PostText::clean($value) : '';
        // the length first: what a text holds is looked for in one of a length that is taken
        $long = mb_strlen($text) > $max;
        $flaw = is_string($value) && ! $long ? PostText::flaw($value, $given) : null;
        $problem = match (true) {
            ! is_string($value) => 'must be a text.',
            ! PlainText::hasVisible($text) => 'is empty.',
            $long => 'has '.mb_strlen($text)." characters: write at most {$max}.",
            $flaw !== null => "holds {$flaw}: plain text only.",
            default => null,
        };
        if ($problem === null) {
            return $text;
        }
        $problems[] = "{$name} {$problem}";

        return null;
    }

    /**
     * The value when it is an object of exactly these fields, else null.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>|null
     */
    private static function fields(mixed $value, array $names): ?array
    {
        if (! is_array($value) || count($value) !== count($names)) {
            return null;
        }
        $fields = [];
        foreach ($names as $name) {
            if (! array_key_exists($name, $value)) {
                return null;
            }
            $fields[$name] = $value[$name];
        }

        return $fields;
    }
}
