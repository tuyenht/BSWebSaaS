<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\ImportedItems;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpItems;
use App\Modules\Import\WordPress\WpPicture;
use App\Modules\Import\WordPress\WpPictures;

/**
 * One call of import_images: the items read, their pictures, which of them this call tried, and what came of it.
 * What became of a picture before and after the call comes from ImportedItems::pictures(), by key.
 *
 *  - One picture, whatever sizes of it the texts name, is counted once. Two sizes of a name without an original
 *    may be two pictures (WpPicture): they are told apart once one of them came in under its own address, and a
 *    text finds each only by its own.
 *  - `goes_on` comes to an end: it is true only when this call found the file of a picture for the library while
 *    another one was not sent, whether that one was never tried or failed before; or when it tried one for the
 *    first time and wrote that down while others were never tried. Both can happen only once for a picture. Or
 *    when the import says it of the pictures it was given, by the same rule (ImportImages). Never when something
 *    ended the call that sending it again does not change.
 *
 * @phpstan-import-type Found from WpPictures
 *
 * @phpstan-type State 'here'|'trash'|'failed'
 */
final readonly class PictureRound
{
    /** The most failed pictures named in an answer. */
    public const int MAX_FAILED = 20;

    /** The most characters given of a picture's address. */
    private const int ADDRESS = 500;

    private const array ENDS = [ImportProblem::StorageFull, ImportProblem::Forbidden, ImportProblem::WebsiteClosed, ImportProblem::ConnectionLost];

    /**
     * @param  array<string, State>  $before  what became of the pictures before this call
     * @param  list<int>  $sent  places in WpPictures::$found, in the order of the report
     */
    private function __construct(private WpItems $items, private WpPictures $pictures, private array $before = [], private array $sent = [], private ?ImportReport $report = null) {}

    public static function of(WpItems $items, WpPictures $pictures): self
    {
        return new self($items, $pictures);
    }

    /** @return list<string> every key one of the pictures may be known by */
    public function keys(): array
    {
        return self::keysOf(array_column($this->pictures->found, 'picture'));
    }

    /**
     * @param  array<array-key, WpPicture|null>  $pictures
     * @return list<string> every key one of them may be known by, to ask ImportedItems::pictures()
     */
    public static function keysOf(array $pictures): array
    {
        $keys = [];
        foreach (array_filter($pictures) as $picture) {
            array_push($keys, ...array_column($picture->candidates, 'key'));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Which of some pictures that a text finds no file for here (LocalPictures) import_images does not bring in: one
     * whose address is none it can fetch (null), and one it knows already, so that failed or whose file is in the
     * Trash. One never tried, or whose file was deleted for good, is still to be brought in.
     *
     * @param  array<string, WpPicture|null>  $missing
     * @param  array<string, State>  $states
     * @return array<string, true> by the same keys
     */
    public static function lost(array $missing, array $states): array
    {
        return array_fill_keys(array_keys(array_filter($missing, static fn (?WpPicture $one): bool => $one === null || self::standing($one, $states)['state'] !== null)), true);
    }

    /**
     * The round with the pictures this call is to try: those never tried, each once; then further sizes of them;
     * then those that failed, the one tried longest ago first; last those in the Trash, which cannot come in.
     *
     * @param  array<string, State>  $states
     */
    public function choose(array $states, int $most): self
    {
        $places = array_flip(array_keys($states));
        $new = $sizes = $again = $order = [];
        foreach ($this->pictures->found as $at => $one) {
            ['key' => $key, 'state' => $state] = self::standing($one['picture'], $states);
            if ($state === 'here') {
                continue;
            }
            if ($state !== null) {
                $again[] = $at;
                $order[] = [$state === 'trash', $places[$key]];
            } elseif (isset($new[$key])) {
                $sizes[] = $at;
            } else {
                $new[$key] = $at;
            }
        }
        asort($order);

        return new self($this->items, $this->pictures, $states, array_slice([
            ...array_values($new), ...$sizes, ...array_map(static fn (int $place): int => $again[$place], array_keys($order)),
        ], 0, $most));
    }

    /** @return list<ImportedPicture> */
    public function batch(): array
    {
        return array_map(fn (int $at): ImportedPicture => new ImportedPicture($this->pictures->found[$at]['whole']), $this->sent);
    }

    public function reported(ImportReport $report): self
    {
        return new self($this->items, $this->pictures, $this->before, $this->sent, $report);
    }

    /** How many pictures this call may have downloaded, or asked for: all of them, or those that stand on $host. */
    public function tried(?SourceHost $host = null): int
    {
        return count(array_filter($this->report->items ?? [], fn (ImportItemResult $row): bool => $this->wasTried($row)
            && ($host === null || SourceAddress::pathOn($this->sentAt($row)['picture']->candidates[0]['url'] ?? '', [$host->name]) !== null)));
    }

    /**
     * Whether the picture may have been downloaded for this answer. None is sent that is here, so one that is
     * «already here» was found so by its content, or came in under another size of this call: counted all the same.
     * One whose file was known to be in the Trash is answered without a download.
     */
    private function wasTried(ImportItemResult $row): bool
    {
        $one = $this->sentAt($row);

        return match ($row->code) {
            ImportProblem::NotReached, ImportProblem::WebsiteClosed => false,
            ImportProblem::FileInTrash => $one === null || self::standing($one['picture'], $this->before)['state'] !== 'trash',
            default => true,
        };
    }

    /** Whether this call found the file of a picture for the library: new, there by its content, or in the Trash. */
    private function foundOne(): bool
    {
        return array_any($this->report->items ?? [], fn (ImportItemResult $row): bool => in_array($row->code, [null, ImportProblem::AlreadyHere, ImportProblem::FileInTrash], true) && $this->wasTried($row));
    }

    /** @return Found|null */
    private function sentAt(ImportItemResult $row): ?array
    {
        return $this->pictures->found[$this->sent[$row->position - 1] ?? -1] ?? null;
    }

    /**
     * Whether nothing at all was tried though there was something to try, never tried or failed before: there was
     * no time for it, or something was wrong here.
     *
     * @param  array<string, State>  $states  after the call
     */
    public function stoodStill(array $states): bool
    {
        return $this->tried() === 0 && ! $this->triedFirst($states)
            && array_any($this->report->items ?? [], static fn (ImportItemResult $row): bool => $row->code === ImportProblem::NotReached);
    }

    /**
     * @param  list<int>  $ids  the items asked for
     * @param  array<string, State>  $states  after the call
     * @param  string  $unreadable  what the person is told of an address that is none
     * @return non-empty-array<string, mixed>
     */
    public function answer(array $ids, array $states, string $unreadable): array
    {
        $by = ['here' => [], 'failed' => [], 'left' => [], 'bare' => []];
        foreach ($this->pictures->found as $one) {
            ['key' => $key, 'state' => $state] = self::standing($one['picture'], $states);
            $by[match ($state) {
                'here' => 'here',
                null => 'left',
                default => 'failed',
            }][$key] = true;
            if ($one['bare']) {
                $by['bare'][$key] = true;
            }
        }

        $rows = [];
        $known = [];
        $ended = false;
        foreach ($this->report->items ?? [] as $result) {
            $end = in_array($result->code, self::ENDS, true);
            $ended = $ended || $end;
            $one = $this->sentAt($result);
            $key = $one === null ? null : self::standing($one['picture'], $states)['key'];
            // a picture is named once; what ended the call is never lost behind another size of it
            if ($one !== null && $result->outcome === ImportOutcome::Failed && ($end || ! isset($known[$key]))) {
                $rows[$known[$key] ??= count($rows)] = [$key, self::failed($one, $result->code->value ?? ImportProblem::Fault->value, $result->problem), $end];
            }
        }
        foreach (array_slice($this->pictures->unreadable, 0, self::MAX_FAILED) as $one) {
            $rows[] = [null, self::failed($one, ImportProblem::FieldsInvalid->value, $unreadable), false];
        }
        // an answer that is full is cut at its end: what ended the call stands first
        usort($rows, static fn (array $a, array $b): int => $b[2] <=> $a[2]);

        $failing = count($by['failed']) + count($this->pictures->unreadable);
        $answer = [
            'pictures' => count($by['here']) + count($by['left']) + $failing,
            'here' => count($by['here']),
            'brought' => $this->report?->count(ImportOutcome::Created) ?? 0,
            'left' => count($by['left']),
            'goes_on' => $this->report !== null && ! $ended && ($this->report->goesOn === true
                || ($by['left'] !== [] && $this->triedFirst($states))
                || ($this->foundOne() && $this->oneNotSent($states))),
            'failed' => [],
            'more_failed' => $failing,
            'without_alt' => count($by['bare']),
            'more_pictures' => $this->pictures->more,
            'items_missing' => $this->missing($ids),
            'covers_not_read' => $this->items->withoutCover,
            'run' => $this->report?->runUlid,
        ];
        $answer['failed'] = $rows === [] ? [] : AnswerLength::fitting(array_column(array_slice($rows, 0, self::MAX_FAILED), 1), $answer);
        // one that failed without its row being written is still among those left
        $named = array_filter(array_slice($rows, 0, count($answer['failed'])), static fn (array $row): bool => $row[0] === null || isset($by['failed'][$row[0]]));
        $answer['more_failed'] = $failing - count($named);

        return $answer;
    }

    /**
     * What a picture is known by here, and what became of it: the first of its addresses it came in from, as a
     * text finds it (LocalPictures); else its original's, with a failure at any of them.
     *
     * @param  array<string, State>  $states
     * @return array{key: string, state: State|null}
     */
    private static function standing(WpPicture $picture, array $states): array
    {
        $keys = array_column($picture->candidates, 'key');
        foreach ($keys as $key) {
            if (in_array($states[$key] ?? null, ['here', 'trash'], true)) {
                return ['key' => $key, 'state' => $states[$key]];
            }
        }
        $failed = array_find($keys, static fn (string $key): bool => isset($states[$key]));

        return ['key' => $failed ?? $keys[0], 'state' => $failed === null ? null : $states[$failed]];
    }

    /**
     * Whether something became of a picture of this call that was never tried before it. Asked of the pictures
     * themselves: files deleted for good meanwhile raise the number of those never tried.
     *
     * @param  array<string, State>  $states  after the call
     */
    private function triedFirst(array $states): bool
    {
        return array_any($this->sent, function (int $at) use ($states): bool {
            $picture = $this->pictures->found[$at]['picture'];

            return self::standing($picture, $this->before)['state'] === null && self::standing($picture, $states)['state'] !== null;
        });
    }

    /**
     * Whether one is left that this call did not send and that may come in: one in the Trash does not.
     *
     * @param  array<string, State>  $states  after the call
     */
    private function oneNotSent(array $states): bool
    {
        return array_any(
            array_diff_key($this->pictures->found, array_flip($this->sent)),
            static fn (array $one): bool => in_array(self::standing($one['picture'], $states)['state'], [null, 'failed'], true),
        );
    }

    /**
     * @param  array{id: int, address: string, ...}  $one
     * @return array{old_id: int, code: string, problem: string|null, old: array{address: string}}
     */
    private static function failed(array $one, string $code, ?string $problem): array
    {
        // a query can carry a signature; what is written into a text itself is no address but for its kind
        $most = str_starts_with(strtolower($one['address']), 'data:') ? '?#;,' : '?#';

        // far more than is given of it: an address of any length is not looked through to its end
        $address = mb_strcut(substr($one['address'], 0, strcspn($one['address'], $most)), 0, 8 * self::ADDRESS, 'UTF-8');

        return ['old_id' => $one['id'], 'code' => $code, 'problem' => $problem, 'old' => ['address' => (string) OldText::clean($address, self::ADDRESS)]];
    }

    /**
     * The items that could not be read, and those whose text could not be: of these the cover alone was looked at.
     *
     * @param  list<int>  $ids
     * @return list<array{old_id: int, code: string}>
     */
    private function missing(array $ids): array
    {
        $read = array_fill_keys(array_map(static fn ($item): int => $item->id, $this->items->items), true);
        $refused = array_column($this->items->problems, 'field', 'id');
        $missing = [];
        foreach ($ids as $id) {
            if (! isset($read[$id])) {
                $missing[] = ['old_id' => $id, 'code' => isset($refused[$id]) && $refused[$id] !== 'protected' ? 'answer_unreadable' : 'old_item_gone'];
            } elseif (in_array($id, $this->pictures->textNotRead, true)) {
                $missing[] = ['old_id' => $id, 'code' => 'answer_unreadable'];
            }
        }

        return $missing;
    }
}
