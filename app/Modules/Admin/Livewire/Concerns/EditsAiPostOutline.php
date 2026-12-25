<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use Livewire\Attributes\Locked;

/**
 * The outline step of the writing panel. A row is held under a key of its own that no edit changes, so a field
 * keeps its focus and its text while rows move; $order is the order they stand in. An edit is sent to
 * AiPostDrafts::editOutline() when a field is left and before the post is written: it costs nothing.
 */
trait EditsAiPostOutline
{
    /** Words planned for a row the person adds. */
    private const int NEW_ROW_WORDS = 150;

    /** @var array<string, array<string, mixed>> what the browser holds; outlineRows() puts it in shape */
    public array $rows = [];

    /**
     * @var array<string, array{words: int, part: string|null}> what the server planned for each row: its words are
     *                                                          its price, so neither is read from the browser
     */
    #[Locked]
    public array $planned = [];

    /** @var list<string> */
    #[Locked]
    public array $order = [];

    #[Locked]
    public int $nextRow = 1;

    /** The rows as the server last kept them, to send only what changed. */
    #[Locked]
    public string $kept = '';

    /** Send the outline as it stands, when it changed and every row has a heading; else it stays on screen. */
    public function keepOutline(): void
    {
        if ($this->step !== 'outline' || ! $this->canEditOutline()) {
            return;
        }
        $rows = $this->outlineRows();
        $blank = array_filter($rows, static fn (PostOutlineRow $row): bool => trim($row->heading) === '');
        if ($blank === [] && self::mark($rows) !== $this->kept) {
            $this->sendOutline($rows);
        }
    }

    public function moveRow(string $key, int $by): void
    {
        if (! $this->canEditOutline()) {
            return;
        }
        $at = array_search($key, $this->order, true);
        $to = $at === false ? -1 : $at + ($by < 0 ? -1 : 1);
        if ($at === false || ! isset($this->order[$to])) {
            return;
        }
        $order = $this->order;
        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
        $this->order = array_values($order);
        $this->keepOutline();
    }

    public function removeRow(string $key): void
    {
        if (! $this->canEditOutline() || count($this->order) < 2) {
            return;
        }
        $this->order = array_values(array_diff($this->order, [$key]));
        unset($this->rows[$key], $this->planned[$key]);
        $this->keepOutline();
    }

    public function removePoint(string $key, int $at): void
    {
        if (! $this->canEditOutline()) {
            return;
        }
        $points = is_array($this->rows[$key]['points'] ?? null) ? $this->rows[$key]['points'] : [];
        if (! in_array($key, $this->order, true) || ! array_key_exists($at, $points)) {
            return;
        }
        unset($points[$at]);
        $this->rows[$key]['points'] = array_values($points);
        $this->keepOutline();
    }

    /** An empty row at the end; it is sent once it has a heading. */
    public function addRow(): void
    {
        if (count($this->order) >= PostOutline::MAX_ROWS || ! $this->canEditOutline()) {
            return;
        }
        $key = 'r'.$this->nextRow++;
        $this->rows[$key] = ['heading' => '', 'question' => '', 'points' => []];
        $this->planned[$key] = ['words' => self::NEW_ROW_WORDS, 'part' => null];
        $this->order[] = $key;
        $this->dispatch('ai-writer-row-added', key: $key);
    }

    /**
     * Write the post from the outline on screen: what was edited is kept first, and priced by the server. $at: the
     * state of the draft at the press.
     */
    public function write(mixed $at = null): void
    {
        if ($this->step !== 'outline' || $this->seen === null || $this->isActive() || ! $this->mayStart($at)) {
            return;
        }
        $rows = $this->outlineRows();
        if (self::mark($rows) !== $this->kept && ! $this->sendOutline($rows)) {
            return;
        }
        $this->take($this->drafts()->write($this->user(), $this->seen['ulid'], $this->seen['run'], $this->seen));
    }

    /** @param  list<PostOutlineRow>  $rows */
    private function sendOutline(array $rows): bool
    {
        if ($this->seen === null) {
            return false;
        }
        $since = $this->ownSince;
        $result = $this->drafts()->editOutline($this->user(), $this->seen['ulid'], $this->seen['run'], $rows);
        $this->take($result, $result['ok']);
        if ($result['ok']) {
            $this->kept = self::mark($rows);
            // the run this raised is the person's own doing: a press made just before it still counts
            $this->ownSince = $since;
        }

        return $result['ok'];
    }

    /** Whether the outline may still change: it is there, nothing runs, and no row is written. */
    private function canEditOutline(): bool
    {
        if ($this->seen === null || $this->order === [] || $this->isActive() || $this->seen['status'] === AiPostDraftStatus::Done->value) {
            return false;
        }

        if ($this->seen['status'] === AiPostDraftStatus::Outlined->value) {
            return true;
        }
        $draft = $this->draft();

        return $draft !== null && array_filter(array_column($draft['rows'], 'written')) === [];
    }

    /** @param  list<array{heading: string, question: string, points: list<string>, words: int, part: string|null, ...}>  $rows */
    private function loadRows(array $rows): void
    {
        $this->rows = [];
        $this->planned = [];
        $this->order = [];
        foreach ($rows as $row) {
            $key = 'r'.$this->nextRow++;
            $this->rows[$key] = ['heading' => $row['heading'], 'question' => $row['question'], 'points' => $row['points']];
            $this->planned[$key] = ['words' => $row['words'], 'part' => $row['part']];
            $this->order[] = $key;
        }
        $this->kept = self::mark($this->outlineRows());
    }

    /**
     * The rows as they are sent: the texts trimmed, an emptied sub-point left out. The limits and the parts are
     * asked by AiPostDrafts.
     *
     * @return list<PostOutlineRow>
     */
    private function outlineRows(): array
    {
        return array_map(function (string $key): PostOutlineRow {
            $row = $this->shaped($key);

            return new PostOutlineRow(
                trim($row['heading']), trim($row['question']),
                array_values(array_filter(array_map(trim(...), $row['points']), static fn (string $point): bool => $point !== '')),
                $this->planned[$key]['words'], PostExtra::tryFrom($this->planned[$key]['part'] ?? ''),
            );
        }, $this->order);
    }

    /**
     * Row $key as the browser left it, in shape.
     *
     * @return array{heading: string, question: string, points: list<string>}
     */
    private function shaped(string $key): array
    {
        $row = is_array($this->rows[$key] ?? null) ? $this->rows[$key] : [];
        $text = static fn (mixed $value): string => is_string($value) ? $value : '';

        return [
            'heading' => $text($row['heading'] ?? null), 'question' => $text($row['question'] ?? null),
            'points' => array_map($text, is_array($row['points'] ?? null) ? array_values($row['points']) : []),
        ];
    }

    /** @param  list<PostOutlineRow>  $rows */
    private static function mark(array $rows): string
    {
        return hash('xxh128', serialize(array_map(static fn (PostOutlineRow $row): array => $row->toStorage(), $rows)));
    }

    /** @return array<string, mixed> */
    private function outlineData(): array
    {
        $outline = new PostOutline($this->outlineRows());
        $rows = array_combine($this->order, array_map($this->shaped(...), $this->order));
        $this->rows = $rows;

        return [
            'cards' => array_combine($this->order, $outline->rows),
            // the fields are bound by place: a sub-point left empty keeps its place, so no other field moves
            'points' => array_map(static fn (array $row): array => $row['points'], $rows),
            'editable' => $this->canEditOutline(),
            'words' => $outline->words(),
            'price' => $outline->words() * AiPostDrafts::wordsPerWord(),
            'perWord' => AiPostDrafts::wordsPerWord(),
            'full' => count($this->order) >= PostOutline::MAX_ROWS,
        ];
    }
}
