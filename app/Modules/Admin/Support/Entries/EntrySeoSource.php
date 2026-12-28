<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Theme\Components\HiddenBlocks;

/**
 * The text of a post or page as the AI reads it to suggest its Google title and description: title,
 * short description, headings and the first `bs-ai.seo_pair.source_words` words of the body
 * (AiWordQuota::words, so text without spaces is bounded too), all plain text. It reads the blocks it is
 * given — the editor's form as it stands, saved or not — and nothing from the database: the text props of
 * each block (BlockLayoutTranslation::segments), formatted text line by line (EntryBodyLines::htmlLines).
 * A shared block's own text is not in the form, so it is not sent; nor is a block hidden from visitors
 * (HiddenBlocks): what the AI writes is read by everyone. Holds no state.
 */
final readonly class EntrySeoSource
{
    private const int HEADINGS = 20;

    private const int HEADING_CHARS = 150;

    /** The most the title and the short description store. */
    private const int FIELD_CHARS = 255;

    public function __construct(private BlockLayoutTranslation $layout, private EntryBodyLines $lines) {}

    /**
     * @param  array<array-key, mixed>  $blocks
     * @param  positive-int|null  $words  the most words of the body; null: as many as a suggestion reads
     */
    public function read(string $type, string $title, string $excerpt, array $blocks, ?int $words = null): SeoSource
    {
        $room = $words ?? max(1, Cast::int(config('bs-ai.seo_pair.source_words'), 400));
        $headings = [];
        $body = [];
        foreach ($this->layout->segments(['blocks' => HiddenBlocks::visible($blocks)]) as $segment) {
            foreach ($this->segmentLines($segment) as [$isHeading, $line]) {
                if ($isHeading) {
                    $headings[] = mb_substr($line, 0, self::HEADING_CHARS);
                } elseif ($room > 0) {
                    $count = AiWordQuota::words([$line]);
                    $body[] = $count > $room ? self::cut($line, $room) : $line;
                    $room -= $count;
                }
            }
        }

        return new SeoSource(
            kind: $type === 'post' ? 'post' : 'page',
            title: mb_substr(self::plain($title), 0, self::FIELD_CHARS),
            excerpt: mb_substr(self::plain($excerpt), 0, self::FIELD_CHARS),
            headings: array_slice($headings, 0, self::HEADINGS),
            body: implode("\n", $body),
        );
    }

    /**
     * @param  array{id: string, type: string, text: string}  $segment
     * @return list<array{bool, string}> whether the line is a heading, and its text
     */
    private function segmentLines(array $segment): array
    {
        if ($segment['type'] !== 'html') {
            $line = self::plain($segment['text']);

            return PlainText::hasVisible($line) ? [[preg_match('/\A[^.]+\.(?:heading|headline|title)\z/', $segment['id']) === 1, $line]] : [];
        }
        // pictures say nothing here (their line is in the admin's language), scripts are not text, and two
        // cells or lines that touch in the markup stay two words (two figures must not read as one)
        $html = preg_replace(['/<(script|style)\b.*?<\/\1\s*>/isu', '/<img\b[^>]*>/iu', '/<(?:br|\/(?:td|th|li|p|div|h[1-6]))\b[^>]*>/iu'], ['', '', '$0 '], mb_scrub($segment['text'], 'UTF-8')) ?? '';
        $lines = [];
        foreach ($this->lines->htmlLines($html) as $line) {
            $text = PlainText::label($line['t']);
            if (PlainText::hasVisible($text)) {
                $lines[] = [$line['k'] === 'h', $text];
            }
        }

        return $lines;
    }

    /** A plain field as one line, any tag typed into it removed: unseen characters go first, they may stand inside one. */
    private static function plain(string $value): string
    {
        $value = PlainText::label(mb_scrub($value, 'UTF-8'));

        return PlainText::label(PlainText::hasMarkup($value) ? PlainText::withoutTags($value) : $value);
    }

    /** The beginning of a line that counts at most $words words. */
    private static function cut(string $line, int $words): string
    {
        $kept = '';
        foreach (preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $next = ltrim($kept.' '.$token);
            if (AiWordQuota::words([$next]) > $words) {
                // a long run without spaces (Japanese, Chinese) is cut by character
                $room = $words - ($kept === '' ? 0 : AiWordQuota::words([$kept]));

                return mb_strlen($token) > AiWordQuota::PART_CHARS ? trim($kept.' '.mb_substr($token, 0, $room)) : $kept;
            }
            $kept = $next;
        }

        return $kept;
    }
}
