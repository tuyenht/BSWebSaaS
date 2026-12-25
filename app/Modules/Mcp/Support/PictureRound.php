<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\ImportedItems;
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
 *  - `goes_on` comes to an end: it is true only when this call brought a picture in, or tried one for the first
 *    time and wrote that down, while others were never tried; both can happen only once for a picture. Or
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

    /** What is answered of a picture without a download. */
    private const array NOT_TRIED = [ImportProblem::NotReached, ImportProblem::WebsiteClosed, ImportProblem::AlreadyHere, ImportProblem::FileInTrash];

    /**
     * @param  int  $fresh  addresses never tried before this call
     * @param  list<Found>  $sent
     */
    private function __construct(private WpItems $items, private WpPictures $pictures, private int $fresh = 0, private array $sent = [], private ?ImportReport $report = null) {}

    public static function of(WpItems $items, WpPictures $pictures): self
    {
        return new self($items, $pictures);
    }

    /** @return list<string> every key one of the pictures may be known by */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->pictures->found as $one) {
            array_push($keys, ...array_column($one['picture']->candidates, 'key'));
        }

        return array_values(array_unique($keys));
    }

    /**
     * The round with the pictures this call is to try: those never tried, each once; then further sizes of them;
     * then those that failed or are in the Trash, the one tried longest ago first.
     *
     * @param  array<string, State>  $states
     */
    public function choose(array $states, int $most): self
    {
        $places = array_flip(array_keys($states));
        $new = $sizes = $again = $order = [];
        foreach ($this->pictures->found as $one) {
            ['key' => $key, 'state' => $state] = self::standing($one['picture'], $states);
            if ($state === 'here') {
                continue;
            }
            if ($state !== null) {
                $again[] = $one;
                $order[] = $places[$key];
            } elseif (isset($new[$key])) {
                $sizes[] = $one;
            } else {
                $new[$key] = $one;
            }
        }
        asort($order);

        return new self($this->items, $this->pictures, count($new) + count($sizes), array_slice([
            ...array_values($new), ...$sizes, ...array_map(static fn (int $place): array => $again[$place], array_keys($order)),
        ], 0, $most));
    }

    /** @return list<ImportedPicture> */
    public function batch(): array
    {
        return array_map(static fn (array $one): ImportedPicture => new ImportedPicture($one['address']), $this->sent);
    }

    public function reported(ImportReport $report): self
    {
        return new self($this->items, $this->pictures, $this->fresh, $this->sent, $report);
    }

    /** How many pictures this call tried to bring in. */
    public function tried(): int
    {
        return count(array_filter($this->report->items ?? [], static fn (ImportItemResult $row): bool => ! in_array($row->code, self::NOT_TRIED, true)));
    }

    /**
     * Whether nothing at all was tried though there was something new to try: sent again, the call would say the same.
     *
     * @param  array<string, State>  $states  after the call
     */
    public function stoodStill(array $states): bool
    {
        return $this->report !== null && $this->tried() === 0 && $this->fresh > 0 && $this->freshLeft($states) >= $this->fresh;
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
            $ended = $ended || in_array($result->code, self::ENDS, true);
            $one = $this->sent[$result->position - 1] ?? null;
            $key = $one === null ? null : self::standing($one['picture'], $states)['key'];
            if ($one !== null && $result->outcome === ImportOutcome::Failed && ! isset($known[$key])) {
                $known[$key] = true;
                $rows[] = [$key, self::failed($one, $result->code->value ?? ImportProblem::Fault->value, $result->problem)];
            }
        }
        foreach (array_slice($this->pictures->unreadable, 0, self::MAX_FAILED) as $one) {
            $rows[] = [null, self::failed($one, ImportProblem::FieldsInvalid->value, $unreadable)];
        }

        $failing = count($by['failed']) + count($this->pictures->unreadable);
        $answer = [
            'pictures' => count($by['here']) + count($by['left']) + $failing,
            'here' => count($by['here']),
            'brought' => $this->report?->count(ImportOutcome::Created) ?? 0,
            'left' => count($by['left']),
            'goes_on' => ! $ended && ($this->report?->goesOn === true || ($by['left'] !== [] && $this->freshLeft($states) < $this->fresh)),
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

    /** @param  array<string, State>  $states */
    private function freshLeft(array $states): int
    {
        return count(array_filter($this->pictures->found, static fn (array $one): bool => self::standing($one['picture'], $states)['state'] === null));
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
