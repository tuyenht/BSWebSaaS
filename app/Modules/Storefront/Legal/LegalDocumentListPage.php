<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\ResolvedCategory;
use Illuminate\Http\Request;

/**
 * The list of official documents: the page of the «Văn bản» section's own category (all of them) or of
 * one kind under it, with its filters, twenty a page, newest day issued first. The filter form always
 * asks the section's own page, so a kind picked on another kind's page replaces it.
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
        $within = self::under($kinds, $taxonomy->id);
        $root = $this->pages->root();

        // the kind asked for, among the ones of this page
        $picked = $filters->kind === null ? null : self::kindAt($kinds, $within, $filters->kind);
        $asked = match (true) {
            $filters->kind === null => $within,
            $picked === null => [],
            default => array_values(array_intersect(self::under($kinds, $picked->id), $within)),
        };
        $page = $filters->invalid || $asked === [] ? null : $this->reader->page($locale, $asked, $kinds, $filters);
        $documents = $page['rows'] ?? [];
        $this->presenter->keepUntilChange($documents);

        $base = url($this->paths->publicUrl($path, $locale));
        $home = $root !== null && isset($kinds[$root]) && $taxonomy->id !== $root ? url($this->paths->publicUrl($this->paths->forTaxonomy($kinds[$root]->slug), $locale)) : $base;
        $at = static function (?string $after) use ($base, $filters): string {
            $query = http_build_query([...$filters->parameters(), ...($after !== null ? ['sau' => $after] : [])]);

            return $query === '' ? $base : $base.'?'.$query;
        };
        $rows = [];
        foreach ($documents as $document) {
            $rows[] = $this->presenter->row($document, $locale, $kinds, $root);
        }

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
                'open' => $filters->chosen(),
                'choices' => $this->choices($locale, $kinds, $within, $taxonomy, $root, $filters),
            ],
        ];
    }

    /**
     * The four selects: the parameter each sends, its name (also its first, empty choice) and its choices.
     *
     * @param  array<int, LegalDocumentKind>  $kinds
     * @param  list<int>  $within
     * @return list<array{name: string, label: string, options: list<array{value: string, label: string, on: bool}>}>
     */
    private function choices(string $locale, array $kinds, array $within, Taxonomy $taxonomy, ?int $root, LegalDocumentFilters $filters): array
    {
        $kind = $filters->kind ?? ($taxonomy->id === $root ? null : ($kinds[$taxonomy->id]->slug ?? null));
        $option = static fn (string $value, string $label, bool $on): array => ['value' => $value, 'label' => $label, 'on' => $on];
        $named = [];
        foreach ($kinds as $one) {
            if ($one->id !== $root) {
                $named[] = $option($one->slug, $one->name, $one->slug === $kind);
            }
        }
        $issuer = $filters->issuer === null ? null : mb_strtolower($filters->issuer);

        return [
            ['name' => 'loai', 'label' => __('storefront.legal_documents.kind'), 'options' => $named],
            ['name' => 'nam', 'label' => __('storefront.legal_documents.year'), 'options' => array_map(
                static fn (int $year): array => $option((string) $year, (string) $year, $year === $filters->year), $within === [] ? [] : $this->reader->years($locale, $within))],
            ['name' => 'co_quan', 'label' => __('storefront.legal_documents.issuer'), 'options' => array_map(
                static fn (string $name): array => $option($name, $name, mb_strtolower($name) === $issuer), $within === [] ? [] : $this->reader->issuers($locale, $within))],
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

    /**
     * @param  array<int, LegalDocumentKind>  $kinds
     * @param  list<int>  $within
     */
    private static function kindAt(array $kinds, array $within, string $slug): ?LegalDocumentKind
    {
        foreach ($within as $id) {
            if ($kinds[$id]->slug === $slug) {
                return $kinds[$id];
            }
        }

        return null;
    }
}
