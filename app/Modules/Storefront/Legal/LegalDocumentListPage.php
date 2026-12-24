<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\ResolvedCategory;
use Illuminate\Http\Request;

/**
 * The list of official documents: the page of the «Văn bản» section's own category (all of them) or of
 * another of its categories (a kind: its own documents), with its filters, twenty a page, newest day
 * issued first. The filters look in the whole section, whichever of its pages they are asked on and
 * however many categories it covers side by side. The form asks the section's own page, or this one
 * where that page has no address in the language.
 */
final readonly class LegalDocumentListPage
{
    public function __construct(
        private LegalDocumentPages $pages,
        private LegalDocumentReader $reader,
        private LegalDocumentPresenter $presenter,
        private PathBuilder $paths,
    ) {}

    /**
     * What the page shows. `found` false: the address goes on after no document of the list, or names a
     * filter value that is none.
     *
     * @return array{found: bool, filtered: bool, after: string|null, links: array{prevUrl: string|null, nextUrl: string|null}, view: array<string, mixed>}
     */
    public function read(Request $request, ResolvedCategory $category, string $locale, string $path): array
    {
        $taxonomy = $category->taxonomy;
        $filters = LegalDocumentFilters::from($request);
        $kinds = $this->reader->kinds($this->pages->categories(), $locale);
        $root = $this->pages->root();
        $all = array_keys($kinds);
        $own = $taxonomy->id === $root;

        $picked = $filters->kind === null ? null : self::kindAt($kinds, $filters->kind);
        $asked = match (true) {
            $picked !== null => self::under($kinds, $picked->id),
            $filters->kind !== null => [],
            $own || $filters->asked => $all,
            default => self::under($kinds, $taxonomy->id),
        };
        $page = $filters->invalid || $asked === [] ? null : $this->reader->page($locale, $asked, $kinds, $filters);
        $documents = $page['rows'] ?? [];
        $this->presenter->keepUntilChange($documents);

        $base = url($this->paths->publicUrl($path, $locale));
        $home = ! $own && $root !== null && ($kinds[$root]->slug ?? '') !== '' ? url($this->paths->publicUrl($this->paths->forTaxonomy($kinds[$root]->slug), $locale)) : $base;
        // «every kind» asked on the page of one kind stays asked on the pages after it
        $every = ! $own && $filters->asked && ! $filters->on() ? ['loai' => ''] : [];
        $at = static function (?string $after) use ($base, $filters, $every): string {
            $query = http_build_query([...$every, ...$filters->parameters(), ...($after !== null ? ['sau' => $after] : [])]);

            return $query === '' ? $base : $base.'?'.$query;
        };
        $rows = [];
        foreach ($documents as $document) {
            $rows[] = $this->presenter->row($document, $locale, $kinds, $root);
        }
        // a page that goes on after no document costs no read of the years and issuers
        $choices = $this->choices($locale, $kinds, $page === null && $filters->placed ? [] : $all, $taxonomy, $root, $filters);
        $named = $filters->parameters();

        return [
            'found' => $page !== null,
            'filtered' => $filters->asked,
            'after' => $page === null ? null : $filters->after,
            'links' => [
                'prevUrl' => $page !== null && $filters->after !== null ? $at($page['prev']) : null,
                'nextUrl' => ($page['next'] ?? null) !== null ? $at($page['next']) : null,
            ],
            'view' => [
                'action' => $home,
                'plain' => $base,
                'rows' => $rows,
                // nothing to look in yet: no filter, no page asked for, and no document
                'none' => $rows === [] && ! $filters->on() && ! $filters->invalid && $filters->after === null,
                'text' => $filters->text,
                'short' => $filters->short,
                // whether «Bỏ mọi lọc» has anything to drop
                'filtering' => $filters->on(),
                // the filters of the address that a select shows as chosen: not a value that is none of its choices,
                // nor the kind a kind's own page preselects
                'chosen' => count(array_filter($choices, static fn (array $choice): bool => isset($named[$choice['name']])
                    && in_array(true, array_column($choice['options'], 'on'), true))),
                'choices' => $choices,
            ],
        ];
    }

    /**
     * The four selects: the parameter each sends, its name (also its first, empty choice) and its choices,
     * those of the whole section. With $within empty a year or an issuer asked for is still its one choice, so
     * sending the form again does not lose it.
     *
     * @param  array<int, LegalDocumentKind>  $kinds
     * @param  list<int>  $within  the categories whose documents give the years and the issuers (none: no such choice)
     * @return list<array{name: string, label: string, options: list<array{value: string, label: string, on: bool}>}>
     */
    private function choices(string $locale, array $kinds, array $within, Taxonomy $taxonomy, ?int $root, LegalDocumentFilters $filters): array
    {
        $kind = $filters->kind ?? ($taxonomy->id === $root || $filters->asked ? null : ($kinds[$taxonomy->id]->slug ?? null));
        $option = static fn (string $value, string $label, bool $on): array => ['value' => $value, 'label' => $label, 'on' => $on];
        $named = [];
        foreach ($kinds as $one) {
            // one without a name in the language has no address to choose it by; its documents are in the list
            if ($one->id !== $root && $one->slug !== '') {
                $named[] = $option($one->slug, $one->name, $one->slug === $kind);
            }
        }
        $issuer = $filters->issuer === null ? null : mb_strtolower($filters->issuer);
        $years = $within === [] ? ($filters->year === null ? [] : [$filters->year]) : $this->reader->years($locale, $within);
        $issuers = $within === [] ? ($filters->issuer === null ? [] : [$filters->issuer]) : $this->reader->issuers($locale, $within);

        return [
            ['name' => 'loai', 'label' => __('storefront.legal_documents.kind'), 'options' => $named],
            ['name' => 'nam', 'label' => __('storefront.legal_documents.year'), 'options' => array_map(
                static fn (int $year): array => $option((string) $year, (string) $year, $year === $filters->year), $years)],
            ['name' => 'co_quan', 'label' => __('storefront.legal_documents.issuer'), 'options' => array_map(
                static fn (string $name): array => $option($name, $name, mb_strtolower($name) === $issuer), $issuers)],
            ['name' => 'hieu_luc', 'label' => __('storefront.legal_documents.validity'), 'options' => array_map(
                static fn (LegalDocumentState $state): array => $option($state->value, $state->label(), $state === $filters->state), LegalDocumentState::cases())],
        ];
    }

    /**
     * The categories of the section at or below $id.
     *
     * @param  array<int, LegalDocumentKind>  $kinds
     * @return list<int>
     */
    private static function under(array $kinds, int $id): array
    {
        return array_keys(array_filter($kinds, static fn (LegalDocumentKind $kind): bool => in_array($id, $kind->path, true)));
    }

    /** @param  array<int, LegalDocumentKind>  $kinds */
    private static function kindAt(array $kinds, string $slug): ?LegalDocumentKind
    {
        foreach ($kinds as $kind) {
            if ($kind->slug === $slug) {
                return $kind;
            }
        }

        return null;
    }
}
