<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\Writing\PostBlockKind;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Support\Cast;

/**
 * The written rows of an AI draft (AiPostDrafts: raw strings) as the formatted text of a post's body.
 *
 *  - Every text is escaped here; the only markup is this class's own. A line break stays a line break.
 *  - A row's heading is level 2, a heading inside the row and a question level 3: the page's title is level 1.
 *  - A source is a link only when its address is a web address (PostLink::key); any other stays its text.
 *
 * The editor cleans the result once more, as it does what a person typed (EntryProseBody). Holds no state.
 */
final readonly class AiPostBody
{
    /** @param  list<array{heading: string, written: bool, blocks: list<array<string, mixed>>, ...}>  $rows */
    public static function html(array $rows): string
    {
        $html = '';
        foreach ($rows as $row) {
            if ($row['written']) {
                $html .= self::wrap('h2', $row['heading']).implode('', array_map(self::block(...), $row['blocks']));
            }
        }

        return $html;
    }

    /** @param  array<string, mixed>  $block  PostBlock::toStorage() */
    private static function block(array $block): string
    {
        return match (PostBlockKind::tryFrom(Cast::string($block['kind'] ?? null))) {
            PostBlockKind::Heading => self::wrap('h3', $block['text'] ?? ''),
            PostBlockKind::Paragraph, PostBlockKind::Definition, PostBlockKind::CallToAction => self::wrap('p', $block['text'] ?? ''),
            PostBlockKind::List, PostBlockKind::Checklist, PostBlockKind::Summary, PostBlockKind::KeyPoints => self::list(array_map(self::text(...), array_values(Cast::arr($block['items'] ?? [])))),
            PostBlockKind::Questions => implode('', array_map(static function (mixed $pair): string {
                $pair = Cast::arr($pair);

                return self::wrap('h3', $pair['question'] ?? '').self::wrap('p', $pair['answer'] ?? '');
            }, Cast::arr($block['pairs'] ?? []))),
            PostBlockKind::Sources => self::list(array_map(self::link(...), array_values(Cast::arr($block['links'] ?? [])))),
            PostBlockKind::Table => self::table(array_values(Cast::arr($block['head'] ?? [])), array_values(Cast::arr($block['rows'] ?? []))),
            null => '',
        };
    }

    private static function link(mixed $link): string
    {
        $link = Cast::arr($link);
        $url = trim(Cast::string($link['url'] ?? ''));
        $title = trim(Cast::string($link['title'] ?? ''));
        $words = self::text($title !== '' ? $title : $url);

        return PostLink::key($url) === null ? $words : '<a href="'.e($url).'">'.$words.'</a>';
    }

    /**
     * @param  list<mixed>  $head
     * @param  list<mixed>  $rows
     */
    private static function table(array $head, array $rows): string
    {
        $line = static fn (string $tag, mixed $cells): string => '<tr>'.implode('', array_map(
            static fn (mixed $cell): string => '<'.$tag.'>'.self::text($cell).'</'.$tag.'>', Cast::arr($cells),
        )).'</tr>';

        return $head === [] ? '' : '<table><thead>'.$line('th', $head).'</thead><tbody>'.implode('', array_map(static fn (mixed $row): string => $line('td', $row), $rows)).'</tbody></table>';
    }

    /** @param  list<string>  $items  escaped */
    private static function list(array $items): string
    {
        $items = array_filter($items, static fn (string $item): bool => $item !== '');

        return $items === [] ? '' : '<ul><li>'.implode('</li><li>', $items).'</li></ul>';
    }

    private static function wrap(string $tag, mixed $text): string
    {
        $text = self::text($text);

        return $text === '' ? '' : '<'.$tag.'>'.$text.'</'.$tag.'>';
    }

    private static function text(mixed $text): string
    {
        return implode('<br>', array_map(static fn (string $line): string => e($line), preg_split('/\R/u', trim(Cast::string($text))) ?: []));
    }
}
