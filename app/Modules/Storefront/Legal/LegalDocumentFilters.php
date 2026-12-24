<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Storefront\Search\SearchText;
use Illuminate\Http\Request;

/**
 * What the address of the documents list asks for, read once and checked: the words typed (`q`), a kind
 * of document by its address (`loai`), the year issued (`nam`), the issuer (`co_quan`), the state
 * (`hieu_luc`) and the document the page goes on after (`sau`, a ulid). An empty value, which the plain
 * form sends for every field left alone, asks for nothing. A value that is no such thing (`invalid`)
 * matches no document; it is never shown again on the page. Words shorter than the site search takes are
 * not looked for (`short`): the list is as if nothing was typed, and the page says why. The pages have no numbers: an address that asks
 * for another than the first by one (`numbered`) is none of theirs. An address that names a filter, set or empty,
 * asks the whole section, on whichever of its pages it is opened.
 */
final readonly class LegalDocumentFilters
{
    public const array KEYS = ['q', 'loai', 'nam', 'co_quan', 'hieu_luc'];

    /**
     * @param  string  $text  the words looked for: what was typed, spaces squeezed and cut to the field's length
     * @param  string  $short  what was typed, when it is too short to be looked for
     * @param  string|null  $after  the document the page goes on after, as the address gives it (nothing says yet that there is one)
     * @param  bool  $asked  the address names a filter, set or empty: it is not the plain list's own address
     * @param  bool  $placed  the address names a document to go on after, real or not
     * @param  bool  $numbered  the address asks for a page other than the first by its number (`page`, read as ListPage::position() does)
     */
    private function __construct(
        public string $text,
        public string $short,
        public ?string $kind,
        public ?int $year,
        public ?string $issuer,
        public ?LegalDocumentState $state,
        public ?string $after,
        public bool $asked,
        public bool $placed,
        public bool $numbered,
        public bool $invalid,
    ) {}

    public static function from(Request $request): self
    {
        $invalid = false;
        $raw = [];
        foreach ([...self::KEYS, 'sau'] as $key) {
            $value = $request->query($key);
            if ($value !== null && (! is_string($value) || preg_match('//u', $value) !== 1)) {
                $invalid = true;
                $value = null;
            }
            $raw[$key] = trim((string) $value);
        }

        $kind = preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $raw['loai']) === 1 && strlen($raw['loai']) <= 255 ? $raw['loai'] : null;
        $year = preg_match('/^[1-9][0-9]{3}$/', $raw['nam']) === 1 && (int) $raw['nam'] < 9999 ? (int) $raw['nam'] : null;
        $issuer = $raw['co_quan'] !== '' && mb_strlen($raw['co_quan']) <= 255 && ! str_contains($raw['co_quan'], "\0") ? LegalDocumentData::normalized($raw['co_quan']) : null;
        $state = LegalDocumentState::tryFrom($raw['hieu_luc']);
        $after = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $raw['sau']) === 1 ? strtoupper($raw['sau']) : null;
        foreach (['loai' => $kind, 'nam' => $year, 'co_quan' => $issuer, 'hieu_luc' => $state, 'sau' => $after] as $key => $read) {
            $invalid = $invalid || ($raw[$key] !== '' && $read === null);
        }

        $placed = ! in_array($request->query('sau'), [null, ''], true);
        $page = $request->query('page');
        $number = is_string($page) ? filter_var($page, FILTER_VALIDATE_INT) : false;

        $text = str_replace("\0", '', SearchText::from($raw['q'])->text);
        $short = $text !== '' && mb_strlen($text) < SearchText::MIN_LENGTH ? $text : '';

        return new self(
            $short === '' ? $text : '', $short,
            $kind, $year, $issuer, $state, $after,
            array_intersect(self::KEYS, array_map('strval', array_keys($request->query->all()))) !== [],
            $placed,
            ! $placed && $number !== false && $number !== 1,
            $invalid,
        );
    }

    /** Whether anything narrows the list. */
    public function on(): bool
    {
        return $this->text !== '' || $this->kind !== null || $this->year !== null || $this->issuer !== null || $this->state !== null;
    }

    /** How many of the four choices are set: the number the phone's «Lọc» button says. */
    public function chosen(): int
    {
        return count(array_filter([$this->kind, $this->year, $this->issuer, $this->state], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * The filters as address parameters, for the paging links.
     *
     * @return array<string, int|string>
     */
    public function parameters(): array
    {
        return array_filter([
            'q' => $this->text,
            'loai' => $this->kind,
            'nam' => $this->year,
            'co_quan' => $this->issuer,
            'hieu_luc' => $this->state?->value,
        ], static fn (int|string|null $value): bool => $value !== null && $value !== '');
    }
}
