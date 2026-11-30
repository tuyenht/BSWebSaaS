<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Redirects;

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
 * Each row goes through the same checks and the same write as the add dialog (RedirectBook): the
 * old address must be on this website and not a sign-in or system path, the new one a page of this
 * website, or another website's https address only while the caller says the website may, no
 * address taken twice and no loop. Rows are checked and written one after another inside ONE
 * transaction, so a later row is checked against the earlier ones (a duplicate or a loop inside the
 * file is caught as well). The preview runs exactly that and rolls it back; the import commits it.
 *
 * Every row is written through the Redirect model, so its site is the current site (the site scope
 * and RLS); the transaction starts only when the database session's site is the current site, and
 * every row written is checked to belong to it: a row can never land in another site.
 */
final readonly class RedirectImport
{
    public const int MAX_BYTES = 1_048_576;

    public const int MAX_ROWS = 500;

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
     * The rows of a file's content, or what is wrong with it as a whole. The first row is skipped
     * when it is the column names (its old address holds no "/"). The cells are split on the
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

        $first = strtok($bytes, "\n");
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
        try {
            while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
                $line++;
                $cells = array_map(static fn (?string $cell): string => mb_substr(trim((string) $cell), 0, self::CELL_MAX), $cells);
                if (implode('', $cells) === '') {
                    continue;
                }
                if ($line === 1 && ! str_contains($cells[1] ?? '', '/')) {
                    continue;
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
     * Check every row and write the good ones, in one transaction: committed when $write, rolled
     * back otherwise (the preview: what an import would do now, row by row).
     *
     * @param  list<array{line: int, cells: list<string>}>  $rows
     * @param  list<string>  $hosts  the site's own host names
     * @param  bool  $external  whether another website's address may be a new address here
     * @return array{ok: list<array{locale: string, from: string, to: string, code: int}>, errors: list<string>}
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
        $ok = $errors = [];
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            foreach ($rows as $row) {
                [$problem, $saved] = $this->one($row['cells'], $enabled, $default, $hosts, $external);
                if ($saved === null) {
                    $errors[] = (string) __('admin.rd.csv_line', ['line' => $row['line'], 'problem' => $problem]);

                    continue;
                }
                if ($saved->site_id !== $siteId) {
                    throw new RuntimeException('A redirect was written outside the current site.');
                }
                $ok[] = ['locale' => $saved->locale, 'from' => $saved->from_path, 'to' => $saved->to_path, 'code' => $saved->status_code];
            }
            $write ? $connection->commit() : $connection->rollBack();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return ['ok' => $ok, 'errors' => $errors];
    }

    /**
     * One row: what is wrong with it, or the row written.
     *
     * @param  list<string>  $cells
     * @param  list<string>  $enabled
     * @param  list<string>  $hosts
     * @return array{0: string, 1: Redirect|null}
     */
    private function one(array $cells, array $enabled, string $default, array $hosts, bool $external): array
    {
        if (count($cells) < 3) {
            return [(string) __('admin.rd.csv_err_cols'), null];
        }
        [$lang, $from, $to] = $cells;
        $kind = $cells[3] ?? '';

        $locale = $lang === '' ? $default : strtolower($lang);
        if (! in_array($locale, $enabled, true)) {
            return [(string) __('admin.rd.csv_err_lang', ['lang' => $lang, 'list' => implode(', ', $enabled)]), null];
        }
        if (! in_array($kind, ['', '301', '302'], true)) {
            return [(string) __('admin.rd.csv_err_kind', ['kind' => $kind]), null];
        }
        $code = $kind === '302' ? 302 : 301;

        $problems = $this->book->problems(null, $locale, $from, $to, $hosts, $external);
        if ($problems !== []) {
            return [(string) ($problems['from'] ?? $problems['to'] ?? ''), null];
        }
        $saved = $this->book->save(null, $locale, $from, $to, $code, $hosts, $external);

        return $saved === null ? [(string) __('admin.rd.csv_err_busy'), null] : ['', $saved];
    }
}
