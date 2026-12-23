<?php

declare(strict_types=1);

namespace App\Modules\Cms\Redirects;

use App\Modules\Cms\Models\Redirect;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * «Nhập chuyển hướng từ tệp» on the «Chuyển hướng» screen: a CSV file of redirects (language, old
 * address, new address, kind), read, checked and written to the current site. The caller checks the
 * right (settings.manage) first.
 *
 * The file is judged by what it holds, never by its name or the type the browser gave: at most
 * MAX_BYTES, UTF-8 text with no control characters (finfo must call it text), at most MAX_ROWS rows.
 * Each row goes through the add dialog's checks and is written as it writes one (RedirectBook): the
 * old address must be on this website and not a sign-in or system path, the new one a page of this
 * website, or another website's https address only while the caller says the website may, no
 * address taken twice and no loop. Rows are checked and written one after another inside ONE
 * transaction, so a later row is checked against the earlier ones (a duplicate or a loop inside the
 * file is caught as well). The preview runs exactly that and rolls it back; the import commits it.
 * The redirects those checks follow are read up front in a few batched queries (RedirectLookup), so
 * a file costs about one write per good row, not a read per row and per step of a chain; the unique
 * index on the old address stays the last word on a row taken meanwhile. A row is written with no
 * savepoint of its own (RedirectBook::addInTransaction: an insert that does nothing on a conflict),
 * so MAX_ROWS rows never pile up subtransactions in the one transaction.
 *
 * Every row is stamped with the current site as the Redirect model would (the site scope and RLS);
 * the transaction starts only when the database session's site is the current site, and every row
 * written is checked to belong to it: a row can never land in another site.
 *
 * Two lists for one website run one after the other (takeTurn), so the second is checked against all the
 * first one wrote. The wait for that turn is at most LOCK_TIMEOUT, then a QueryException
 * (SQLSTATE 55P03) and nothing is written.
 */
final readonly class RedirectImport
{
    public const int MAX_BYTES = 1_048_576;

    public const int MAX_ROWS = 500;

    public const string LOCK_TIMEOUT = '5s';

    /** A cell longer than this is cut (an address column is at most RedirectBook::PATH_MAX). */
    private const int CELL_MAX = 2048;

    public function __construct(
        private RedirectBook $book,
        private SiteLocale $locales,
        private CurrentSite $site,
    ) {}

    /**
     * The rows of an uploaded file, or what is wrong with the file as a whole.
     *
     * @return array{error: string}|array{rows: list<array{line: int, cells: list<string>}>}
     */
    public function readFile(UploadedFile $file): array
    {
        $size = $file->getSize();
        if ($size === false || $size > self::MAX_BYTES) {
            return ['error' => (string) __('admin.rd.csv_err_size')];
        }
        $bytes = $file->get();

        return is_string($bytes) ? $this->read($bytes) : ['error' => (string) __('admin.rd.csv_err_type')];
    }

    /**
     * The rows of a file's content, or what is wrong with it as a whole. The first row that is not
     * blank is skipped when it is the column names (isHeader); any other row is a redirect, and a
     * row that cannot be one is reported with its line, never dropped. The cells are split on the
     * separator the first row uses most: a comma, a semicolon (Excel in some languages) or a tab.
     *
     * @return array{error: string}|array{rows: list<array{line: int, cells: list<string>}>}
     */
    public function read(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return ['error' => (string) __('admin.rd.csv_err_size')];
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (trim($bytes) === '') {
            return ['error' => (string) __('admin.rd.csv_err_empty')];
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($mime) || ! (str_starts_with($mime, 'text/') || $mime === 'application/csv')
            || ! mb_check_encoding($bytes, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes) === 1) {
            return ['error' => (string) __('admin.rd.csv_err_type')];
        }

        // the first line that is not blank (a file may open with an empty line)
        $first = preg_match('/^[^\n]*\S[^\n]*$/m', $bytes, $m) === 1 ? $m[0] : '';
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $separator = (string) array_key_first($counts);
        $separator = $counts[$separator] > 0 ? $separator : ',';

        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Could not open a memory stream.');
        }
        fwrite($stream, $bytes);
        rewind($stream);

        $rows = [];
        $line = 0;
        $headerSlot = true;
        try {
            while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
                $line++;
                $cells = array_map(static fn (?string $cell): string => mb_substr(trim((string) $cell), 0, self::CELL_MAX), $cells);
                if (implode('', $cells) === '') {
                    continue;
                }
                if ($headerSlot) {
                    $headerSlot = false;
                    if ($this->isHeader($cells)) {
                        continue;
                    }
                }
                if (count($rows) === self::MAX_ROWS) {
                    return ['error' => (string) __('admin.rd.csv_err_rows', ['max' => self::MAX_ROWS])];
                }
                $rows[] = ['line' => $line, 'cells' => $cells];
            }
        } finally {
            fclose($stream);
        }

        return $rows === [] ? ['error' => (string) __('admin.rd.csv_err_empty')] : ['rows' => $rows];
    }

    /**
     * Whether a row is the column names, not a redirect: its first cell is a word that is neither an
     * enabled language nor shaped like a language code («ngon_ngu», «language», «言語»), and its old
     * address holds no "/". A first row of «vi,gioi-thieu.html,…» or «,gioi-thieu.html,…» is a
     * redirect (an address needs no "/"), and «fr,…» is one with a language that is off, reported.
     *
     * @param  list<string>  $cells
     */
    private function isHeader(array $cells): bool
    {
        $lang = strtolower($cells[0] ?? '');

        return $lang !== ''
            && ! in_array($lang, $this->locales->enabled(), true)
            && preg_match('/\A[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?\z/', $lang) !== 1
            && ! str_contains($cells[1] ?? '', '/');
    }

    /**
     * Wait until no other list is being written to the current website, and hold its turn to the end of
     * the transaction. run() takes it before it reads anything; a caller that locks rows of its own for
     * the list takes it before them, so every list takes its locks in one order. Call it inside a
     * transaction; the transaction's own lock_timeout is put back once the turn is taken.
     */
    public function takeTurn(): void
    {
        $previous = DB::scalar("select current_setting('lock_timeout')");
        DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['redirects:'.$this->site->id()]);
        DB::select("select set_config('lock_timeout', ?, true)", [is_string($previous) ? $previous : '0']);
    }

    /**
     * Check every row and write the good ones, in one transaction: committed when $write, rolled
     * back otherwise (the preview: what an import would do now, row by row). `errors` holds a sentence
     * for each refused row that names its line, `problems` the reasons alone, by line.
     *
     * @param  list<array{line: int, cells: list<string>}>  $rows
     * @param  list<string>  $hosts  the site's own host names
     * @param  bool  $external  whether another website's address may be a new address here
     * @return array{ok: list<array{locale: string, from: string, to: string, code: int}>, errors: list<string>, problems: array<int, string>}
     */
    public function run(array $rows, array $hosts, bool $external, bool $write): array
    {
        $siteId = $this->site->id();
        $session = DB::selectOne("select current_setting('app.current_site_id', true) as site");
        $scoped = is_object($session) && isset($session->site) && is_string($session->site) ? $session->site : '';
        if ($scoped !== (string) $siteId) {
            throw new RuntimeException('The database session is not scoped to the current site.');
        }

        $enabled = $this->locales->enabled();
        $default = $this->locales->default();
        $ok = $errors = $problems = [];
        $lookup = new RedirectLookup;
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            $this->takeTurn();
            // the redirects the rows' checks follow, read in a few queries rather than per row and step
            $wanted = [];
            foreach ($rows as $row) {
                $locale = count($row['cells']) >= 3 ? $this->locale($row['cells'][0], $default) : '';
                if (in_array($locale, $enabled, true)) {
                    $wanted[] = [$locale, $row['cells'][1], $row['cells'][2]];
                }
            }
            $this->book->preload($lookup, $wanted, $hosts);

            foreach ($rows as $row) {
                [$problem, $saved] = $this->one($row['cells'], $enabled, $default, $hosts, $external, $lookup);
                if ($saved === null) {
                    $errors[] = (string) __('admin.rd.csv_line', ['line' => $row['line'], 'problem' => $problem]);
                    $problems[$row['line']] = $problem;

                    continue;
                }
                if ($saved->site_id !== $siteId) {
                    throw new RuntimeException('A redirect was written outside the current site.');
                }
                $lookup->put($saved->locale, $saved->from_path, $saved->to_path);
                $ok[] = ['locale' => $saved->locale, 'from' => $saved->from_path, 'to' => $saved->to_path, 'code' => $saved->status_code];
            }
            $write ? $connection->commit() : $connection->rollBack();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return ['ok' => $ok, 'errors' => $errors, 'problems' => $problems];
    }

    /**
     * One row: what is wrong with it, or the row written.
     *
     * @param  list<string>  $cells
     * @param  list<string>  $enabled
     * @param  list<string>  $hosts
     * @return array{0: string, 1: Redirect|null}
     */
    private function one(array $cells, array $enabled, string $default, array $hosts, bool $external, RedirectLookup $lookup): array
    {
        if (count($cells) < 3) {
            return [(string) __('admin.rd.csv_err_cols'), null];
        }
        [$lang, $from, $to] = $cells;
        $kind = $cells[3] ?? '';

        $locale = $this->locale($lang, $default);
        if (! in_array($locale, $enabled, true)) {
            return [(string) __('admin.rd.csv_err_lang', ['lang' => $lang, 'list' => implode(', ', $enabled)]), null];
        }
        if (! in_array($kind, ['', '301', '302'], true)) {
            return [(string) __('admin.rd.csv_err_kind', ['kind' => $kind]), null];
        }
        $code = $kind === '302' ? 302 : 301;

        $problems = $this->book->problems(null, $locale, $from, $to, $hosts, $external, $lookup);
        if ($problems !== []) {
            return [(string) ($problems['from'] ?? $problems['to'] ?? ''), null];
        }
        $saved = $this->book->addInTransaction($locale, $from, $to, $code, $hosts, $external);

        return $saved === null ? [(string) __('admin.rd.csv_err_busy'), null] : ['', $saved];
    }

    /** A row's language: the website's default when the cell is empty. */
    private function locale(string $lang, string $default): string
    {
        return $lang === '' ? $default : strtolower($lang);
    }
}
