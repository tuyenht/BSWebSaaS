<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

use App\Modules\Shared\Ai\Content\PostAnswerReader;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Support\PlainText;

/**
 * The passages of an AI draft: the heading of a row («2.h») and each of its blocks («2.0»), rows and blocks
 * counted from 0. Everything in a draft is plain text; markup is refused.
 *
 * A heading, a paragraph and a list may be replaced; a table, a set of questions and a list of sources are
 * read and kept. What goes in is cleaned as an answer of the writer is (PostText::clean) and held to its
 * limits. The figures to read again of a row name their blocks by number, so a caller that inserts reads them
 * anew. Pure; holds no state.
 *
 * @phpstan-type Row array{heading: string, blocks: list<PostBlock>}
 */
final class DraftPassages
{
    /**
     * @param  list<Row>  $rows
     * @return list<Passage>
     */
    public static function read(array $rows): array
    {
        $passages = [];
        foreach ($rows as $at => $row) {
            $passages[] = new Passage($at.'.h', Passage::markOf('row', $row['heading']), PassageKind::Heading, $row['heading'], level: 2);
            foreach ($row['blocks'] as $i => $block) {
                $links = array_map(static fn ($link): string => $link->url, $block->links);
                $passages[] = new Passage(
                    $at.'.'.$i,
                    Passage::markOf($block->kind->value, serialize([$block->texts(), $links])),
                    self::kind($block->kind),
                    implode("\n", $block->texts()),
                    editable: in_array($block->kind->fields(), [['text'], ['items']], true),
                    level: $block->kind === PostBlockKind::Heading ? 3 : 0,
                    links: $links,
                );
            }
        }

        return $passages;
    }

    /**
     * The rows with every change that can be made. An insertion puts one paragraph in per line, inside the
     * row of its place (after «2.h»: first in the row); an append goes to the end of the last row.
     *
     * @param  list<Row>  $rows
     * @param  list<PassageChange>  $changes
     * @return PassageResult<list<Row>>
     */
    public static function change(array $rows, array $changes): PassageResult
    {
        $read = [];
        foreach (self::read($rows) as $passage) {
            $read[$passage->place] = $passage;
        }
        $refused = [];
        $replaced = [];
        $put = [];
        $sizes = array_map(static fn (array $row): int => count($row['blocks']), $rows);
        foreach ($changes as $number => $change) {
            $place = $change->action === PassageAction::Append ? array_key_last($read) : $change->place;
            $passage = $place === null ? null : $read[$place] ?? null;
            $lines = self::linesOf($change);
            $why = match (true) {
                $passage === null => PassageRefusal::Missing,
                $change->action !== PassageAction::Append && $passage->mark !== $change->mark => PassageRefusal::Changed,
                $change->isMarkup => PassageRefusal::NotText,
                $lines === [] => PassageRefusal::Blank,
                self::longest($lines, $change->action === PassageAction::Replace && $passage->kind !== PassageKind::List) > self::most($change, $passage) => PassageRefusal::TooLarge,
                default => null,
            };
            if ($why === null) {
                [$at, $block] = self::address($passage->place);
                if ($change->action === PassageAction::Replace) {
                    $why = match (true) {
                        ! $passage->editable => PassageRefusal::Fixed,
                        isset($replaced[$passage->place]) => PassageRefusal::Twice,
                        $passage->kind === PassageKind::List && count($lines) > PostAnswerReader::ENTRIES => PassageRefusal::TooLarge,
                        default => null,
                    };
                    if ($why === null) {
                        $replaced[$passage->place] = $lines;
                    }
                } elseif ($sizes[$at] + count($lines) > PostAnswerReader::BLOCKS) {
                    $why = PassageRefusal::TooLarge;
                } else {
                    $sizes[$at] += count($lines);
                    $put[$at][$block] = [...$put[$at][$block] ?? [], ...$lines];
                }
            }
            if ($why !== null) {
                $refused[] = ['change' => $number, 'place' => $change->place, 'why' => $why];
            }
        }

        $places = [];
        $added = [];
        $out = [];
        foreach ($rows as $at => $row) {
            $blocks = [];
            $insert = static function (int $after) use (&$blocks, &$added, $put, $at): void {
                foreach ($put[$at][$after] ?? [] as $line) {
                    $added[] = $at.'.'.count($blocks);
                    $blocks[] = new PostBlock(PostBlockKind::Paragraph, text: $line);
                }
            };
            $places[$at.'.h'] = $at.'.h';
            $insert(-1);
            foreach ($row['blocks'] as $i => $block) {
                $lines = $replaced[$at.'.'.$i] ?? null;
                $places[$at.'.'.$i] = $at.'.'.count($blocks);
                $blocks[] = match (true) {
                    $lines === null => $block,
                    $block->kind->fields() === ['items'] => new PostBlock($block->kind, items: $lines),
                    default => new PostBlock($block->kind, text: implode(' ', $lines)),
                };
                $insert($i);
            }
            $heading = $replaced[$at.'.h'] ?? null;
            $out[] = ['heading' => $heading === null ? $row['heading'] : implode(' ', $heading), 'blocks' => $blocks];
        }

        return new PassageResult($out, $refused, $places, $added);
    }

    /** The most characters of a text put in: a new heading is held to a heading's length. */
    private static function most(PassageChange $change, Passage $passage): int
    {
        return $change->action === PassageAction::Replace && $passage->kind === PassageKind::Heading ? PostBriefLimits::HEADING : PostAnswerReader::TEXT;
    }

    private static function kind(PostBlockKind $kind): PassageKind
    {
        return match ($kind) {
            PostBlockKind::Heading => PassageKind::Heading,
            PostBlockKind::Paragraph, PostBlockKind::Definition, PostBlockKind::CallToAction => PassageKind::Paragraph,
            PostBlockKind::Table => PassageKind::Table,
            PostBlockKind::List, PostBlockKind::Checklist, PostBlockKind::Questions, PostBlockKind::Summary, PostBlockKind::KeyPoints, PostBlockKind::Sources => PassageKind::List,
        };
    }

    /**
     * The characters of the longest text the lines make: one of them all, or one of each.
     *
     * @param  non-empty-list<string>  $lines
     */
    private static function longest(array $lines, bool $asOne): int
    {
        return $asOne ? mb_strlen(implode(' ', $lines)) : max(array_map(mb_strlen(...), $lines));
    }

    /** @return list<string> */
    private static function linesOf(PassageChange $change): array
    {
        return array_values(array_filter(array_map(PostText::clean(...), explode("\n", PlainText::lines($change->text))), PlainText::hasVisible(...)));
    }

    /** @return array{int, int} the row, and the block in it (-1: the row's heading) */
    private static function address(string $place): array
    {
        [$row, $block] = explode('.', $place);

        return [(int) $row, $block === 'h' ? -1 : (int) $block];
    }
}
