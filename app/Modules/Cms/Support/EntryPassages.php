<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Ai\Checks\HtmlPart;
use App\Modules\Shared\Ai\Checks\HtmlParts;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageAction;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Checks\PassageRefusal;
use App\Modules\Shared\Ai\Checks\PassageResult;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;

/**
 * The passages of a page or post: read, and changed one by one while everything else stays byte for byte.
 *
 * - A written body (EntryProseBody, as stored or as the editor holds it): one passage per top-level element,
 *   its place its number from 0. Loose words between the elements are one passage too. From the first thing a
 *   browser would have to repair (HtmlParts) to the end is one passage that can only be read.
 * - A layout: one passage per text of a block, its place the segment id of BlockLayoutTranslation::segments()
 *   («<block id>.items.2.q»). A block hidden from visitors has none. A block with no well-formed id of its own
 *   (BlockIds), or one taken before it, is named by its place («block-3»); it is stored without that name.
 *
 * A change names the place and the mark the passage was read with, and is made only while the mark is still
 * right; one that cannot be made is refused by itself and says why. A mark covers the words, the links and the
 * formatting, not how they are written down: «<br />» and «<br>», an entity and its character, the order of
 * attributes. All places of a call are those of the text it is given: the answer says where each stands now.
 *
 * Replaced are headings, paragraphs, lists and quotes. Pictures, frames, tables, and any passage that holds one
 * or an unknown element, are kept. What goes in passes the form's own cleaning (EntryProseBody::forStorage(), a
 * layout's through BlockLayoutTranslation::replaceText() as well), stays the element it replaces, and holds
 * exactly the links that were there; what is inserted holds none. Plain words replace a formatted text of a
 * layout only where it holds paragraphs alone. A text longer than ValidPageJson takes is
 * returned as it came, with every change refused. The save still judges the whole body.
 *
 * No query. Holds no state.
 */
final readonly class EntryPassages
{
    /** What stands around a stored text in the body, with some room for the look of its block. */
    private const int AROUND = 1024;

    /**
     * The long texts of a layout block that are running prose, `a` being a question's answer. Any other one is an
     * address, what a customer said, a note or a list of features: nobody may be asked to write it anew.
     */
    private const array PROSE = ['paragraphs', 'text', 'description', 'subheading', 'a'];

    public function __construct(
        private EntryProseBody $prose,
        private BlockLayoutTranslation $layouts,
        private ComponentRegistry $registry,
    ) {}

    /** @return list<Passage> none for a text longer than any body */
    public function written(string $html): array
    {
        $passages = [];
        foreach (strlen($html) > EntryProseBody::MAX_SENT_BYTES ? [] : HtmlParts::of($html) as $i => $part) {
            [$kind, $level] = self::kindOf($part);
            $passages[] = new Passage(
                (string) $i, $part->mark, $kind, $part->text,
                markup: substr($html, $part->from, $part->to - $part->from),
                editable: $part->isText(),
                level: $level,
                links: $part->links,
                pictures: $part->pictures,
            );
        }

        return $passages;
    }

    /**
     * @param  list<PassageChange>  $changes
     * @return PassageResult<string>
     */
    public function changeWritten(string $html, array $changes): PassageResult
    {
        if (strlen($html) > EntryProseBody::MAX_SENT_BYTES) {
            return new PassageResult($html, self::allRefused($changes));
        }
        $parts = HtmlParts::of($html);
        $refused = [];
        $replaced = [];
        $put = [];
        $last = array_key_last($parts);
        foreach ($changes as $number => $change) {
            $at = $change->action === PassageAction::Append ? $last : self::number($change->place);
            $part = $at === null ? null : $parts[$at] ?? null;
            $new = match (true) {
                $change->action === PassageAction::Append => $part === null || $part->sound ? $this->inserted($change) : PassageRefusal::Malformed,
                $part === null => PassageRefusal::Missing,
                $part->mark !== $change->mark => PassageRefusal::Changed,
                $change->action === PassageAction::InsertAfter => $part->sound ? $this->inserted($change) : PassageRefusal::Malformed,
                ! $part->isText() => PassageRefusal::Fixed,
                isset($replaced[(int) $at]) => PassageRefusal::Twice,
                default => $this->replacement($html, $part, $change),
            };
            if ($new instanceof PassageRefusal) {
                $refused[] = ['change' => $number, 'place' => $change->place, 'why' => $new];
            } elseif ($change->action === PassageAction::Replace) {
                $replaced[(int) $at] = $new;
            } else {
                $put[$at ?? -1][] = $new;
            }
        }

        $out = [implode('', $put[-1] ?? [])];
        $added = array_map(strval(...), array_keys(HtmlParts::of($out[0])));
        $places = [];
        $from = 0;
        $now = count($added);
        foreach ($parts as $i => $part) {
            $places[$i] = (string) $now++;
            $out[] = substr($html, $from, $part->from - $from);
            $out[] = $replaced[$i] ?? substr($html, $part->from, $part->to - $part->from);
            $out[] = substr($html, $part->to, $part->end - $part->to);
            $from = $part->end;
            foreach ($put[$i] ?? [] as $new) {
                $out[] = $new;
                for ($n = count(HtmlParts::of($new)); $n > 0; $n--) {
                    $added[] = (string) $now++;
                }
            }
        }
        $out[] = substr($html, $from);
        $text = implode('', $out);
        if ($text !== $html && (mb_strlen($text) > ValidPageJson::MAX_HTML_CHARS || self::bytes($text) + self::AROUND > ValidPageJson::MAX_BYTES)) {
            return new PassageResult($html, self::allRefused($changes));
        }

        return new PassageResult($text, $refused, $places, $added);
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<Passage>
     */
    public function layout(array $blocks): array
    {
        $named = self::named($blocks);
        $hidden = [];
        foreach ($named as $block) {
            if (HiddenBlocks::is($block)) {
                $hidden[$block['id']] = true;
            }
        }
        $passages = [];
        foreach ($this->layouts->segments(['blocks' => $named]) as $segment) {
            $place = $segment['id'];
            [$block, $prop] = explode('.', $place, 2);
            if (isset($hidden[$block])) {
                continue;
            }
            if ($segment['type'] !== 'html') {
                $name = substr((string) strrchr('.'.preg_replace('/\.\d+\z/', '', $prop), '.'), 1);
                [$kind, $level] = match (true) {
                    $segment['type'] === 'textarea' && in_array($name, self::PROSE, true) => [PassageKind::Paragraph, 0],
                    $prop === 'heading' => [PassageKind::Heading, 2],
                    in_array($name, ['heading', 'title', 'q'], true) => [PassageKind::Heading, 3],
                    default => [PassageKind::Label, 0],
                };
                $passages[] = new Passage($place, Passage::markOf($segment['type'], $segment['text']), $kind, PlainText::lines($segment['text']), level: $level, block: $block);

                continue;
            }
            $parts = HtmlParts::of($segment['text']);
            $passages[] = new Passage(
                $place, self::markOf($parts), PassageKind::Paragraph,
                implode("\n", array_filter(array_map(static fn (HtmlPart $part): string => $part->text, $parts), static fn (string $text): bool => $text !== '')),
                markup: $segment['text'],
                editable: array_all($parts, static fn (HtmlPart $part): bool => $part->isText()),
                links: array_merge(...array_map(static fn (HtmlPart $part): array => $part->links, $parts)),
                pictures: array_sum(array_map(static fn (HtmlPart $part): int => $part->pictures, $parts)),
                pieces: array_map(static function (HtmlPart $part) use ($place): Passage {
                    [$kind, $level] = self::kindOf($part);

                    return new Passage($place, $part->mark, $kind, $part->text, level: $level, pictures: $part->pictures);
                }, $parts),
            );
        }

        return $passages;
    }

    /**
     * An insertion puts a block of formatted text behind the block of its place, an append one at the end. The
     * markup of a formatted text is replaced as a whole; any other text takes plain words only.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<PassageChange>  $changes
     * @return PassageResult<list<array<string, mixed>>>
     */
    public function changeLayout(array $blocks, array $changes): PassageResult
    {
        $named = self::named($blocks);
        $at = array_flip(array_column($named, 'id'));
        $read = [];
        foreach ($this->layout($blocks) as $passage) {
            $read[$passage->place] = $passage;
        }
        $refused = [];
        $texts = [];
        $put = [];
        foreach ($changes as $number => $change) {
            $passage = $read[$change->place ?? ''] ?? null;
            $new = match (true) {
                $change->action === PassageAction::Append => $this->inserted($change),
                $passage === null => PassageRefusal::Missing,
                $passage->mark !== $change->mark => PassageRefusal::Changed,
                $change->action === PassageAction::InsertAfter => $this->inserted($change),
                ! $passage->editable => PassageRefusal::Fixed,
                isset($texts[$passage->place]) => PassageRefusal::Twice,
                $passage->markup !== '' && ! $change->isMarkup && ! self::paragraphsOnly($passage->markup) => PassageRefusal::NotText,
                $passage->markup !== '' => $this->fragment($change->isMarkup ? $change->text : self::paragraphs($change->text), $passage->markup),
                default => $this->words($named[$at[explode('.', $passage->place)[0]]], $passage, $change),
            };
            if ($new instanceof PassageRefusal) {
                $refused[] = ['change' => $number, 'place' => $change->place, 'why' => $new];
            } elseif ($change->action === PassageAction::Replace && $passage !== null) {
                $texts[$passage->place] = $new;
            } else {
                $after = $passage === null ? count($blocks) - 1 : $at[explode('.', $passage->place)[0]];
                $put[$after][] = ['id' => BlockIds::fresh(), 'type' => EntryProseBody::TYPE, 'props' => ['html' => $new]];
            }
        }

        $changed = $this->layouts->replaceText($named, $texts, false, array_keys($at))['blocks'];
        $out = $put[-1] ?? [];
        $added = array_column($out, 'id');
        $now = [];
        foreach ($blocks as $i => $block) {
            /** @var array{props?: mixed} $new */
            $new = $changed[$i];
            $now[$named[$i]['id']] = count($out);
            // only its texts are taken over: the block keeps its own id, or none
            $out[] = array_key_exists('props', $block) ? array_replace($block, ['props' => $new['props'] ?? null]) : $block;
            foreach ($put[$i] ?? [] as $one) {
                $out[] = $one;
                $added[] = $one['id'];
            }
        }
        if ($out !== $blocks && $this->tooLarge($out, $texts)) {
            return new PassageResult($blocks, self::allRefused($changes));
        }

        $renamed = self::named($out);
        $places = [];
        foreach (array_keys($read) as $place) {
            [$block, $prop] = explode('.', $place, 2);
            $places[$place] = $renamed[$now[$block]]['id'].'.'.$prop;
        }

        return new PassageResult($out, $refused, $places, array_map(static fn (string $id): string => $id.'.html', $added));
    }

    /** The new inside of a passage of a written body, ready to stand between its own tags. */
    private function replacement(string $html, HtmlPart $part, PassageChange $change): string|PassageRefusal
    {
        $inside = $change->isMarkup ? self::unwrapped($change->text, $part->tag) : self::inside($part, $change->text);
        if ($inside === null || ($change->isMarkup && ! self::fits($part->tag, $inside))) {
            return PassageRefusal::NotText;
        }
        $new = $this->fragment("<{$part->tag}>{$inside}</{$part->tag}>", substr($html, $part->start, $part->end - $part->start));
        if ($new instanceof PassageRefusal) {
            return $new;
        }
        $made = HtmlParts::of($new);

        return count($made) === 1 && $made[0]->tag === $part->tag ? substr($new, $made[0]->from, $made[0]->to - $made[0]->from) : PassageRefusal::NotText;
    }

    private function inserted(PassageChange $change): string|PassageRefusal
    {
        return $this->fragment($change->isMarkup ? $change->text : self::paragraphs($change->text), '');
    }

    /**
     * New markup as it may be stored in the place of $old: text elements only, cleaned as the form cleans, with
     * exactly the links of $old.
     */
    private function fragment(string $new, string $old): string|PassageRefusal
    {
        // a longer text comes back from forStorage() unjudged
        if (strlen($new) > ValidPageJson::MAX_BYTES || mb_strlen($new) > ValidPageJson::MAX_HTML_CHARS) {
            return PassageRefusal::TooLarge;
        }
        $new = PlainText::lines(mb_scrub($new, 'UTF-8'));
        if (! PlainText::htmlHasVisible($new)) {
            return PassageRefusal::Blank;
        }
        // read before the cleaning, which would mend it or take out what does not belong without a word
        if (! self::textOnly($new)) {
            return PassageRefusal::NotText;
        }
        $cleaned = $this->prose->forStorage($new);
        if ($cleaned['foreign'] !== 0 || ! self::textOnly($cleaned['html'])) {
            return PassageRefusal::NotText;
        }
        $clean = trim($cleaned['html']);
        if (! PlainText::htmlHasVisible($clean)) {
            return PassageRefusal::Blank;
        }

        return self::links($clean) === self::links($old === '' ? '' : $this->prose->forStorage($old)['html']) ? $clean : PassageRefusal::Links;
    }

    /**
     * The plain words of a text of a layout, one line where the field has one.
     *
     * @param  array<string, mixed>  $block
     */
    private function words(array $block, Passage $passage, PassageChange $change): string|PassageRefusal
    {
        if ($change->isMarkup) {
            return PassageRefusal::NotText;
        }
        $spec = $this->specOf($block, $passage->place);
        $text = ($spec['type'] ?? null) === 'textarea' ? PlainText::lines(mb_scrub($change->text, 'UTF-8')) : PlainText::line(mb_scrub($change->text, 'UTF-8'));
        $most = $spec['max_lines'] ?? null;

        return match (true) {
            ! PlainText::hasVisible($text) => PassageRefusal::Blank,
            is_int($most) && count(array_filter(explode("\n", $text), static fn (string $line): bool => trim($line) !== '')) > $most => PassageRefusal::TooLarge,
            default => $text,
        };
    }

    /**
     * What the block's schema says of the text at a place.
     *
     * @param  array<string, mixed>  $block
     * @return array<array-key, mixed>
     */
    private function specOf(array $block, string $place): array
    {
        $type = $block['type'] ?? null;
        $spec = is_string($type) && $this->registry->has($type) ? ['of' => $this->registry->schemaFor($type)] : [];
        foreach (array_slice(explode('.', $place), 1) as $key) {
            $of = $spec['of'] ?? null;
            if (! is_array($of)) {
                return [];
            }
            // an item's number leads to what its list holds: a map of fields, or one spec for each
            if (ctype_digit($key)) {
                $spec = is_string($of['type'] ?? null) ? $of : $spec;

                continue;
            }
            $spec = is_array($of[$key] ?? null) ? $of[$key] : [];
        }

        return $spec;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, string>  $texts
     */
    private function tooLarge(array $blocks, array $texts): bool
    {
        return count($blocks) > ValidPageJson::MAX_BLOCKS
            || self::bytes($blocks) > ValidPageJson::MAX_BYTES
            || array_any($texts, static fn (string $text): bool => mb_strlen($text) > ValidPageJson::MAX_HTML_CHARS);
    }

    private static function bytes(mixed $value): int
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // not valid UTF-8: it could never be stored
        return $json === false ? PHP_INT_MAX - self::AROUND : strlen($json);
    }

    /**
     * The blocks, each with the id its texts are addressed by: its own when well formed and not taken by an
     * earlier block, else «block-» and its place, a name segments() and replaceText() both take as an id.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>&array{id: string}>
     */
    private static function named(array $blocks): array
    {
        $own = [];
        $taken = [];
        foreach ($blocks as $i => $block) {
            $id = BlockIds::valid($block['id'] ?? null);
            if ($id !== null && ! isset($taken[$id])) {
                $taken[$id] = true;
                $own[$i] = $id;
            }
        }
        $named = [];
        foreach ($blocks as $i => $block) {
            $id = $own[$i] ?? null;
            if ($id === null) {
                $id = $first = 'block-'.($i + 1);
                for ($n = 2; isset($taken[$id]); $n++) {
                    $id = $first.'-'.$n;
                }
                $taken[$id] = true;
            }
            $named[] = ['id' => $id] + $block;
        }

        return $named;
    }

    /** @return array{PassageKind, int} the kind of a piece, and the level of a heading */
    private static function kindOf(HtmlPart $part): array
    {
        return match (true) {
            ! $part->sound => [PassageKind::Other, 0],
            $part->text === '' && $part->pictures > 0, $part->tag === 'figure' => [PassageKind::Picture, 0],
            preg_match('/\Ah([1-6])\z/', $part->tag, $level) === 1 => [PassageKind::Heading, (int) $level[1]],
            in_array($part->tag, ['', 'p', 'blockquote'], true) => [PassageKind::Paragraph, 0],
            $part->tag === 'ul', $part->tag === 'ol' => [PassageKind::List, 0],
            $part->tag === 'table' => [PassageKind::Table, 0],
            default => [PassageKind::Other, 0],
        };
    }

    /** Plain words as the inside of an element; null when it holds lists or paragraphs plain lines cannot say. */
    private static function inside(HtmlPart $part, string $text): ?string
    {
        $lines = self::linesOf($text);

        return match (true) {
            $part->tag === 'ul', $part->tag === 'ol' => array_intersect_key($part->holds, HtmlParts::TEXT) === [] ? implode('', array_map(static fn (string $line): string => '<li>'.$line.'</li>', $lines)) : null,
            $part->tag === 'blockquote' => array_diff_key(array_intersect_key($part->holds, HtmlParts::TEXT + ['li' => true]), ['p' => true]) === [] ? self::paragraphs($text) : null,
            $part->tag === 'p' => implode('<br>', $lines),
            default => implode(' ', $lines),
        };
    }

    /**
     * Whether markup can stand inside this element as it is: a list starts with an entry and holds entries, with
     * the lists under them; a quote is not a row of quotes. Anything else would be stored inside one entry.
     */
    private static function fits(string $tag, string $inside): bool
    {
        if (! in_array($tag, ['ul', 'ol', 'blockquote'], true) || strlen($inside) > ValidPageJson::MAX_BYTES) {
            return true; // too long is refused by its length
        }
        $tags = array_values(array_map(
            static fn (HtmlPart $one): string => $one->tag,
            array_filter(HtmlParts::of($inside), static fn (HtmlPart $one): bool => $one->tag !== '' || $one->text !== ''),
        ));

        return $tag === 'blockquote'
            ? count($tags) < 2 || array_diff($tags, ['blockquote']) !== []
            : ($tags[0] ?? 'li') === 'li' && array_diff($tags, ['li', 'ul', 'ol']) === [];
    }

    /** Markup given as the inside of an element, without one element of that same kind around the whole of it. */
    private static function unwrapped(string $markup, string $tag): string
    {
        $markup = trim($markup);
        $parts = strlen($markup) > ValidPageJson::MAX_BYTES ? [] : HtmlParts::of($markup);

        return count($parts) === 1 && $parts[0]->sound && $parts[0]->tag === $tag && $parts[0]->start === 0 && $parts[0]->end === strlen($markup)
            ? substr($markup, $parts[0]->from, $parts[0]->to - $parts[0]->from)
            : $markup;
    }

    /** Whether plain lines can stand for a formatted text: it has no heading, list or quote to lose. */
    private static function paragraphsOnly(string $markup): bool
    {
        return array_all(HtmlParts::of($markup), static fn (HtmlPart $part): bool => $part->tag === 'p');
    }

    private static function paragraphs(string $text): string
    {
        return implode('', array_map(static fn (string $line): string => '<p>'.$line.'</p>', self::linesOf($text)));
    }

    /** @return list<string> the lines that show something, escaped */
    private static function linesOf(string $text): array
    {
        return array_values(array_map(static fn (string $line): string => e(trim($line)), array_filter(explode("\n", PlainText::lines(mb_scrub($text, 'UTF-8'))), PlainText::hasVisible(...))));
    }

    /** Whether the markup is whole text elements and nothing else: no loose words, picture, table or unknown element. */
    private static function textOnly(string $html): bool
    {
        return array_all(HtmlParts::of($html), static fn (HtmlPart $part): bool => $part->isText());
    }

    /**
     * The addresses of the links in cleaned markup, in alphabetical order, and last how many of them show no
     * words: a link emptied of its words is a link lost.
     *
     * @return list<string>
     */
    private static function links(string $html): array
    {
        $links = array_merge(...array_map(static fn (HtmlPart $part): array => $part->links, HtmlParts::of($html)));
        sort($links);

        return [...$links, (string) preg_match_all('~<a\b[^>]*+>(?:\s|&nbsp;|\x{00A0})*+</a>~iu', $html)];
    }

    /** @param  list<HtmlPart>  $parts */
    private static function markOf(array $parts): string
    {
        return Passage::markOf('html', implode("\n", array_map(static fn (HtmlPart $part): string => $part->mark, $parts)));
    }

    private static function number(?string $place): ?int
    {
        return $place !== null && preg_match('/\A(?:0|[1-9]\d{0,6})\z/', $place) === 1 ? (int) $place : null;
    }

    /**
     * @param  list<PassageChange>  $changes
     * @return list<array{change: int, place: string|null, why: PassageRefusal}>
     */
    private static function allRefused(array $changes): array
    {
        return array_map(static fn (int $number, PassageChange $change): array => ['change' => $number, 'place' => $change->place, 'why' => PassageRefusal::TooLarge], array_keys($changes), $changes);
    }
}
