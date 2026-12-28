<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Leads;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\LeadAnswers;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

/**
 * «Tải danh sách về máy»: the leads of a filter (status group, search, forms, time) as a text file that
 * Excel opens in separate columns whatever the Windows regional format is (tab-separated, UTF-16LE
 * with a byte-order mark: Excel splits such a file on tabs, where a comma file collapses into one
 * column when the list separator is not a comma, as in Vietnamese), one row per lead: its code,
 * name, email, phone, form, page, the time it was sent (in the site's zone), its status, the rest of
 * its answers, and where the customer came from (LeadSource's six columns, empty when nothing is
 * stored). Never a database id, nor the visitor's IP or browser, nor an ad click id.
 *
 * Written while the response streams, after the request's own tenant transaction has ended: every
 * read here enters the site again through Tenancy::enter (its own short transaction, SET LOCAL,
 * the same assertion as a request), CHUNK leads at a time by keyset on (created_at, ulid), newest
 * first, so a site with millions of leads holds one chunk in memory and never an OFFSET. A lead
 * without a time (none is written so today) comes first, by its code. A file has MAX_SECONDS,
 * its first read included: past it no further lead is written and the file ends with its «unfinished»
 * line. Each statement may run for the time left when its read began, one second at least (read()).
 *
 * A cell that starts with = + - @ (half or full width), a tab or a carriage return gets a leading
 * apostrophe, so a spreadsheet shows what the visitor typed instead of running it as a formula.
 */
final readonly class LeadCsvExport
{
    public const int CHUNK = 1000;

    /** The longest one file is written for (10 minutes); past it the file ends as unfinished. */
    public const int MAX_SECONDS = 600;

    /** What a line needs, and nothing more. */
    private const array COLUMNS = ['id', 'ulid', 'form_id', 'name', 'email', 'phone', 'source_url', 'status', 'is_held', 'data', 'created_at'];

    /** The contact columns have their own cells: the answers cell holds the rest. */
    private const array OWN_CELLS = ['name', 'email', 'phone'];

    public function __construct(private Tenancy $tenancy, private SiteTime $time) {}

    /** The file's name: today in the site's own calendar ("lien-he-23-11-2026.csv"). */
    public static function fileName(SiteTime $time): string
    {
        return Cast::string(__('leads.export_file', ['date' => $time->now()->format('d-m-Y')])).'.csv';
    }

    /**
     * A cell as a spreadsheet must take it: text, never a formula. A value of digits that starts
     * with 0 (a phone number) would become a number and lose its zero, and one of 12 digits or more
     * (an ad platform's campaign id) would be shown in exponent form and lose its last digits, so
     * both go out as a constant text formula, ="0912345678", which Excel, Sheets and LibreOffice
     * show as the text.
     */
    public static function cell(string $value): string
    {
        if (preg_match('/^(0\d+|\d{12,})$/D', $value) === 1) {
            return '="'.$value.'"';
        }

        if (preg_match('/^-\d{1,15}(\.\d{1,6})?$/D', $value) === 1) {
            return $value; // a plain negative number (a «Số» answer) is a number, not a formula
        }

        return in_array(mb_substr($value, 0, 1), ['=', '+', '-', '@', '＝', '＋', '－', '＠', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * Write the file to $out, counting the leads written in $written as it goes (so a caller that
     * catches a failure still knows how far it got). Returns false when the browser went away before
     * the end (the rest is not read) or when MAX_SECONDS ran out with leads left to write (the file
     * then ends with its «unfinished» line), true when the file is whole.
     *
     * A search that gathers its leads (LeadListQuery::gatheredIds(), at most its gather limit)
     * takes their ids once and reads them CHUNK at a time by id; any other list walks by keyset.
     *
     * @param  array{tab: string, search: string, forms: list<string>, when: string, from: string, to: string}  $filter
     * @param  resource  $out
     */
    public function write(int $siteId, array $filter, string $locale, $out, int &$written = 0): bool
    {
        $deadline = CarbonImmutable::now()->addSeconds(self::MAX_SECONDS);
        // UTF-16LE byte-order mark, before anything can fail: the «unfinished» line that ends a failed
        // file is UTF-16LE too (see put())
        fwrite($out, "\xFF\xFE");
        $tab = in_array($filter['tab'], LeadListQuery::TABS, true) ? $filter['tab'] : 'all';
        /** @var array{0: Collection<int, Form>, 1: LeadListQuery, 2: string, 3: string, 4: list<int>|null, 5: string} $read */
        $read = $this->read($siteId, $deadline, function () use ($filter, $tab): array {
            [$forms, $hidden] = LeadListQuery::knownForms();
            $list = LeadListQuery::of($filter['search'], $filter['forms'], $filter['when'], $filter['from'], $filter['to'], $forms, $hidden, $this->time)->pinNow();

            return [$forms, $list, $this->time->zone(), $this->time->dateFormat(), $list->gatheredIds($tab), app(SiteLocale::class)->default()];
        });
        [$forms, $list, $zone, $dayFormat, $ids, $default] = $read;
        $byId = $forms->keyBy('id');

        $this->put($out, [
            ...array_map(fn (string $key): string => Cast::string(__('leads.csv_'.$key)), ['ref', 'name', 'email', 'phone', 'form', 'page', 'sent', 'status', 'answers']),
            ...array_map(fn (string $field): string => Cast::string(__('leads.'.LeadSource::LABELS[$field])), LeadSource::FIELDS),
        ]);

        $written = 0;
        $undated = true;
        $cursor = null;
        $page = 0;
        while (true) {
            if ($ids !== null) {
                $part = array_slice($ids, $page * self::CHUNK, self::CHUNK);
                $page++;
                [$rows, $sources] = $part === [] ? [new BaseCollection, []] : $this->read($siteId, $deadline, fn (): array => $this->withSources($this->byIds($part)));
            } else {
                [$rows, $sources] = $this->read($siteId, $deadline, fn (): array => $this->withSources($this->chunk($list, $tab, $undated, $cursor)));
            }
            foreach ($rows as $row) {
                // asked per lead: a slow reader can make one chunk last, and a file whose last lead is
                // written is whole however long it took
                if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                    $this->unfinished($out);

                    return false;
                }
                $source = $sources[Cast::int($row->id)] ?? [];
                // Facebook puts its id on the links of ordinary posts too: the cell does not call it an ad
                if (($source['ad'] ?? '') === 'Facebook') {
                    $source['ad'] = Cast::string(__('leads.source_facebook'));
                }
                $this->put($out, [
                    ...$this->line($row, $byId->get(Cast::int($row->form_id)), $locale, $zone, $dayFormat, $default),
                    ...array_map(fn (string $field): string => $source[$field] ?? '', LeadSource::FIELDS),
                ]);
                $written++;
            }
            flush();
            if (connection_aborted() === 1) {
                return false;
            }
            if ($ids !== null) {
                if (count($part) < self::CHUNK) {
                    break;
                }

                continue;
            }
            if ($rows->count() < self::CHUNK) {
                if (! $undated) {
                    break;
                }
                $undated = false;
                $cursor = null;

                continue;
            }
            $last = $rows->last();
            if ($last === null) {
                break;
            }
            $cursor = [Cast::string($last->created_at), Cast::string($last->ulid)];
        }

        return true;
    }

    /**
     * One read of the file, in the website's own transaction. Each statement may run for the time the
     * file has left (a second at least, so a file whose last lead is written can see that none follows);
     * the limit ends with the transaction, and a statement past it fails, which ends the file.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function read(int $siteId, CarbonImmutable $deadline, Closure $read): mixed
    {
        return $this->tenancy->enter($siteId, function () use ($deadline, $read): mixed {
            $left = max(1000, (int) CarbonImmutable::now()->diffInMilliseconds($deadline));
            DB::select("select set_config('statement_timeout', ?, true)", [(string) $left]);

            return $read();
        });
    }

    /**
     * The last line of a file that could not be finished, so whoever opens it sees it is not whole.
     *
     * @param  resource  $out
     */
    public function unfinished($out): void
    {
        $this->put($out, [Cast::string(__('leads.csv_unfinished'))]);
    }

    /**
     * A chunk with where its customers came from: one statement for the whole chunk, never one per
     * lead, in the chunk's own transaction.
     *
     * @param  BaseCollection<int, \stdClass>  $rows
     * @return array{0: BaseCollection<int, \stdClass>, 1: array<int, array<string, string>>}
     */
    private function withSources(BaseCollection $rows): array
    {
        return [$rows, LeadSource::of(array_values($rows->map(fn (\stdClass $row): int => Cast::int($row->id))->all()))];
    }

    /**
     * The next CHUNK leads after $cursor: the undated ones by code, then the rest newest first.
     *
     * @param  array{0: string, 1: string}|null  $cursor  created_at and ulid of the last lead written
     * @return BaseCollection<int, \stdClass>
     */
    private function chunk(LeadListQuery $list, string $tab, bool $undated, ?array $cursor): BaseCollection
    {
        $query = LeadListQuery::inTab($list->base(), $tab)->toBase()->select(self::COLUMNS);
        if ($undated) {
            $query->whereNull('created_at')->orderByDesc('ulid');
            if ($cursor !== null) {
                $query->where('ulid', '<', $cursor[1]);
            }
        } else {
            $query->whereNotNull('created_at')->orderByDesc('created_at')->orderByDesc('ulid');
            if ($cursor !== null) {
                $query->whereRaw('(created_at, ulid) < (?::timestamptz, ?)', $cursor);
            }
        }

        return $query->limit(self::CHUNK)->get();
    }

    /**
     * Leads by id (a gathered search's), in the list's order.
     *
     * @param  list<int>  $ids
     * @return BaseCollection<int, \stdClass>
     */
    private function byIds(array $ids): BaseCollection
    {
        return LeadListQuery::leads()->toBase()->select(self::COLUMNS)->whereIn('id', $ids)
            ->orderByRaw('created_at desc nulls first')->orderByDesc('ulid')->get();
    }

    /** @return list<string> */
    private function line(\stdClass $row, ?Form $form, string $locale, string $zone, string $dayFormat, string $default): array
    {
        $data = json_decode(Cast::string($row->data), true);
        $answers = array_filter(LeadAnswers::for($form, is_array($data) ? $data : [], $locale, default: $default), fn (array $a): bool => ! in_array($a['key'], self::OWN_CELLS, true));
        $sent = Cast::string($row->created_at);
        $local = $sent === '' ? null : CarbonImmutable::parse($sent)->setTimezone($zone);
        $formName = FormDraft::text($form?->name, $locale, $default);

        return [
            Cast::string($row->ulid),
            Cast::string($row->name),
            Cast::string($row->email),
            Cast::string($row->phone),
            $formName !== '' ? $formName : Cast::string(__('leads.form_untitled')),
            Cast::string($row->source_url),
            $local === null ? '' : SiteTime::formatDay($local, $dayFormat, $locale).' '.$local->format('H:i'),
            Cast::string(__('leads.st_'.($row->status === 'spam' && (bool) $row->is_held ? 'held' : Cast::string($row->status)))),
            implode("\n", array_map(fn (array $a): string => $a['label'].': '.$a['value'], array_values($answers))),
        ];
    }

    /**
     * One line: tab-separated and ending in CR LF (as Excel writes its own Unicode text), a cell with a
     * tab, quote or line break quoted, then converted from UTF-8 to UTF-16LE (the row is built in
     * memory first, so the response stream needs no filter).
     *
     * @param  resource  $out
     * @param  list<string>  $cells
     */
    private function put($out, array $cells): void
    {
        $buffer = fopen('php://memory', 'w+b');
        if ($buffer === false) {
            throw new \RuntimeException('Cannot open the memory buffer for a lead line.');
        }
        fputcsv($buffer, array_map(self::cell(...), $cells), "\t", '"', '', "\r\n");
        rewind($buffer);
        $line = (string) stream_get_contents($buffer);
        fclose($buffer);

        fwrite($out, mb_convert_encoding($line, 'UTF-16LE', 'UTF-8'));
    }
}
