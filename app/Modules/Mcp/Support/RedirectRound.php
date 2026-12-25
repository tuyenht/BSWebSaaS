<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Shared\Support\Cast;

/**
 * One call of import_redirects: the redirects that were given to the import, typed by the application or looked up
 * here ($found), and what came of each. No step asks a database.
 */
final readonly class RedirectRound
{
    public const int MAX_ROWS = 100;

    /** Created rows named before all others in a trial of what was looked up, so that a person sees what will happen. */
    public const int NAMED = 10;

    /** The most characters given of each address: more than a redirect here can have. */
    private const int ADDRESS = 300;

    /** No row is shorter than this in an answer, so no more than MOST / SHORTEST of them are made ready for one. */
    private const int SHORTEST = 100;

    private const array FIELDS = ['locale' => 0, 'from' => 0, 'to' => 0, 'code' => 0];

    private const string LOCALE = '/\A(?=.{2,12}\z)[a-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*\z/';

    /** @param  list<ImportedRedirect>  $redirects */
    public function __construct(private array $redirects, private bool $found, private ?ImportReport $report = null) {}

    /**
     * The rows of a call; null when one of them does not have the right form. What is wrong with an address, or
     * with two rows for one, is said by the import for its row alone.
     *
     * @return non-empty-list<ImportedRedirect>|null
     */
    public static function rows(mixed $rows): ?array
    {
        if (! is_array($rows) || $rows === [] || ! array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            return null;
        }
        $redirects = [];
        foreach ($rows as $row) {
            if (! is_array($row) || array_diff_key($row, self::FIELDS) !== []) {
                return null;
            }
            $code = $row['code'] ?? 301;
            foreach (['locale', 'from', 'to'] as $field) {
                if (! is_string($row[$field] ?? null) || strlen($row[$field]) > SourceAddress::MAX_LENGTH) {
                    return null;
                }
            }
            if (! in_array($code, [301, 302], true) || preg_match(self::LOCALE, $row['locale']) !== 1) {
                return null;
            }
            $redirects[] = new ImportedRedirect($row['locale'], $row['from'], $row['to'], (string) $code);
        }

        return $redirects;
    }

    /**
     * Typed rows whose old address is written in full, as list_old_items gives it: the import takes its path only.
     *
     * @param  non-empty-list<ImportedRedirect>  $rows
     */
    public static function typed(array $rows, string $host): self
    {
        return new self(array_map(static fn (ImportedRedirect $row): ImportedRedirect => new ImportedRedirect(
            $row->locale, SourceAddress::pathOn(trim($row->from), [$host]) ?? $row->from, $row->to, $row->code,
        ), $rows), false);
    }

    /** @return list<ImportedRedirect> */
    public function batch(): array
    {
        return $this->redirects;
    }

    public function reported(ImportReport $report): self
    {
        return new self($this->redirects, $this->found, $report);
    }

    /** How many redirects the import tried to add: neither those it found here nor those it did not come to. */
    public function tried(): int
    {
        return $this->report === null ? 0 : $this->report->count(ImportOutcome::Created) + $this->report->count(ImportOutcome::Failed);
    }

    /**
     * The counts are over every redirect of the call; `more_items` is how many have no row for want of room.
     *
     * @param  string|null  $cursor  where to go on, for a call that looked them up
     * @return non-empty-array<string, mixed>
     */
    public function answer(bool $trial, ?string $cursor, string $language): array
    {
        $results = $this->ranked($trial);
        $answer = [
            'trial' => $trial,
            'run' => $this->report?->runUlid,
            'created' => $this->report?->count(ImportOutcome::Created) ?? 0,
            'skipped' => $this->report?->count(ImportOutcome::Skipped) ?? 0,
            'failed' => $this->report?->count(ImportOutcome::Failed) ?? 0,
            'not_reached' => $this->report?->count(ImportOutcome::NotReached) ?? 0,
            'items' => [],
            'more_items' => count($results),
            ...($this->found ? ['next_cursor' => $cursor] : []),
        ];
        $rows = array_map(
            fn (ImportItemResult $result): array => $this->row($result, $language),
            array_slice($results, 0, intdiv(AnswerLength::MOST, self::SHORTEST)),
        );
        $answer['items'] = AnswerLength::fitting($rows, $answer);
        $answer['more_items'] -= count($answer['items']);
        usort($answer['items'], static fn (array $one, array $other): int => $one['position'] <=> $other['position']);

        return $answer;
    }

    /**
     * What a person has to act on first: what failed, then what was skipped for a reason, then what was created, last
     * what was here before. Of each, the first one of every reason stands before the second of any.
     *
     * @return list<ImportItemResult>
     */
    private function ranked(bool $trial): array
    {
        $results = $this->report->items ?? [];
        $ranks = $seen = [];
        foreach ($results as $place => $result) {
            $nth = $seen[$result->outcome->value.' '.$result->problem] = ($seen[$result->outcome->value.' '.$result->problem] ?? 0) + 1;
            $ranks[] = [match (true) {
                $result->outcome === ImportOutcome::Created => $trial && $this->found && $nth <= self::NAMED ? 0 : 3,
                $result->outcome !== ImportOutcome::Skipped => 1,
                $result->code !== ImportProblem::AlreadyHere => 2,
                default => 4,
            }, $nth, $place];
        }
        sort($ranks);

        return array_map(static fn (array $rank): ImportItemResult => $results[$rank[2]], $ranks);
    }

    /** @return array{position: int, locale: string, outcome: string, code: string|null, problem: string|null, next: string|null, old: array{from: string|null, to: string|null}} */
    private function row(ImportItemResult $result, string $language): array
    {
        $redirect = $this->redirects[$result->position - 1];

        return [
            'position' => $result->position,
            'locale' => $redirect->locale,
            'outcome' => $result->outcome->value,
            'code' => $result->code?->value,
            // the core's own sentence about a language speaks of a file, or of the change a person makes in the editor
            'problem' => $result->code === ImportProblem::LanguageOff ? Cast::string(__('import.language_not_here', [], $language)) : OldText::clean($result->problem, OldText::PROBLEM),
            'next' => $result->code === null ? null : self::next($result->code),
            'old' => ['from' => OldText::clean($redirect->from, self::ADDRESS), 'to' => OldText::clean($redirect->to, self::ADDRESS)],
        ];
    }

    /** What the application is to do about a redirect, in English: as for a draft, but for what is different here. */
    public static function next(ImportProblem $code): ?string
    {
        return match ($code) {
            ImportProblem::SourceChanged => 'nothing is written over: tell the person, who can change the redirect here.',
            ImportProblem::FieldsInvalid => 'tell the person the problem. Only when it can be put right (the page here is published now, or an address was mistyped), send this one again in rows; else leave it out.',
            ImportProblem::NotReached => 'the time was up before any was begun: send the same call again after a minute, with the same cursor if it had one; after three times, stop and tell the person.',
            ImportProblem::ConnectionLost, ImportProblem::Fault => 'none of this call was kept: send the same call again later, with the same cursor if it had one; after three times, stop and tell the person.',
            default => DraftRound::next($code),
        };
    }
}
