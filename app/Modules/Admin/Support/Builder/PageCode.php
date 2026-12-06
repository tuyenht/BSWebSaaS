<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Shared\Support\Cast;
use DateTimeInterface;

/**
 * «Mã trang» of the full-screen builder (board 27, owner 03/12/2026): the text of one language version
 * of a block page as lines a person hands to an outside AI tool, and the lines it gives back.
 *
 * export(): a header line (`## Mã trang · {page} · nguồn {VI} · {n} khối · {m} đoạn · {dd/mm HH:MM}`),
 * a line telling the tool what to do, a blank line, then one line per text segment
 * (BlockLayoutTranslation::segments): `[#{segment id}] {text}`, a line break written ` ⏎ `, other runs
 * of white space made one space.
 *
 * parse(): the pasted answer, at most MAX_BYTES and MAX_LINES (else `too_big`):
 * - the source language from `nguồn XX ·` on a `##` line (whatever word the tool wrote for «nguồn»: the
 *   code stands before the block count), else null;
 * - each `[#id] text` line starts a segment (a leading `-`, `*` or `•` is allowed); a line that starts
 *   with `#` is skipped; any other non-blank line continues the segment before it (on a new line), or,
 *   before the first one, is a stray line;
 * - `⏎` becomes a line break again; a segment named twice keeps the last;
 * - no `[#…]` line at all: `none`.
 * The ids are only words here: a caller looks them up in the source's own segments, never trusts them.
 * Holds no state; no query.
 */
final readonly class PageCode
{
    /** The most a paste may hold (200 KB and 2,000 lines). */
    public const int MAX_BYTES = 204_800;

    public const int MAX_LINES = 2000;

    public const string ERR_TOO_BIG = 'too_big';

    public const string ERR_NONE = 'none';

    private const string BREAK = '⏎';

    public function __construct(private BlockLayoutTranslation $translation) {}

    /**
     * @param  array<array-key, mixed>  $blocks  the version's blocks, each with its id
     * @return array{text: string, blocks: int, segments: int}
     */
    public function export(array $blocks, string $title, string $locale, DateTimeInterface $at): array
    {
        $segments = $this->translation->segments(['blocks' => $blocks]);
        $count = count(array_filter($blocks, is_array(...)));
        $head = '## '.Cast::string(__('entries.code.head', [
            'title' => self::oneLine($title),
            'lang' => strtoupper($locale),
            'n' => $count,
            'm' => count($segments),
            'at' => $at->format('d/m H:i'),
        ]));
        $lines = [$head, '# '.Cast::string(__('entries.code.ask')), ''];
        foreach ($segments as $segment) {
            $lines[] = '[#'.$segment['id'].'] '.self::flat($segment['text']);
        }

        return ['text' => implode("\n", $lines)."\n", 'blocks' => $count, 'segments' => count($segments)];
    }

    /**
     * @return array{error: string|null, source: string|null, lines: array<string, string>, stray: int}
     */
    public static function parse(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (strlen($raw) > self::MAX_BYTES || substr_count($raw, "\n") + 1 > self::MAX_LINES) {
            return ['error' => self::ERR_TOO_BIG, 'source' => null, 'lines' => [], 'stray' => 0];
        }

        $source = null;
        $lines = [];
        $stray = 0;
        $current = null;
        foreach (explode("\n", $raw) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^(?:[-*•]\s*)?\[#([A-Za-z0-9_.\-]{1,120})\]\s?(.*)$/u', $trimmed, $m) === 1) {
                $current = $m[1];
                $lines[$current] = $m[2];

                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                if ($source === null && str_starts_with($trimmed, '##')
                    && preg_match_all('/·\s*\S+\s+([A-Za-z]{2}(?:-[A-Za-z0-9]{2,8})?)\s*·\s*\d+\s/u', $trimmed, $all) > 0) {
                    $source = strtolower((string) end($all[1]));
                }

                continue;
            }
            if ($current === null) {
                $stray++;
            } else {
                $lines[$current] .= "\n".$trimmed;
            }
        }
        if ($lines === []) {
            return ['error' => self::ERR_NONE, 'source' => $source, 'lines' => [], 'stray' => $stray];
        }
        foreach ($lines as $id => $text) {
            $lines[$id] = trim((string) preg_replace('/[ \t]*'.self::BREAK.'[ \t]*/u', "\n", $text));
        }

        return ['error' => null, 'source' => $source, 'lines' => $lines, 'stray' => $stray];
    }

    /** A segment's text on one line: each line break ` ⏎ `, other runs of white space one space. */
    public static function flat(string $text): string
    {
        $parts = array_map(
            static fn (string $part): string => trim((string) preg_replace('/\s+/u', ' ', $part)),
            explode("\n", trim(str_replace(["\r\n", "\r"], "\n", $text))),
        );

        return implode(' '.self::BREAK.' ', $parts);
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
