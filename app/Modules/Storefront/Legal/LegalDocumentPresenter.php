<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Official documents as the pages print them: days in the website's format, the state in words, no id. */
final readonly class LegalDocumentPresenter
{
    public function __construct(private PathBuilder $paths, private SiteTime $time) {}

    /**
     * @param  array<int, LegalDocumentKind>  $kinds
     * @param  int|null  $root  the section's own category, which is no kind
     * @return array{number: string, title: string, url: string|null, issued: string, issuedAt: string, from: string, fromAt: string, issuer: string, kind: string, state: string, stateLabel: string}
     */
    public function row(LegalDocumentDetail $document, string $locale, array $kinds, ?int $root): array
    {
        $kind = Cast::int($document->getAttribute('kind_id') ?? 0);
        $path = $document->getAttribute('path');

        return [
            ...$this->facts($document, $locale),
            'title' => Cast::string($document->getAttribute('title') ?? ''),
            'url' => is_string($path) ? $this->paths->publicUrl($path, $locale) : null,
            'kind' => $kind === $root ? '' : ($kinds[$kind]->name ?? ''),
        ];
    }

    /** @return array{number: string, issued: string, issuedAt: string, from: string, fromAt: string, issuer: string, state: string, stateLabel: string} */
    public function facts(LegalDocumentDetail $document, string $locale): array
    {
        $day = fn (?CarbonImmutable $day): string => $day === null ? '' : SiteTime::formatDay($day, $this->time->dateFormat(), $locale);
        $state = LegalDocumentState::of($document, $this->time->now()->toDateString());

        return [
            'number' => (string) $document->doc_number,
            'issued' => $day($document->issued_on),
            'issuedAt' => $document->issued_on?->toDateString() ?? '',
            'from' => $day($document->inForceFrom()),
            'fromAt' => $document->inForceFrom()?->toDateString() ?? '',
            'issuer' => (string) $document->issuer,
            'state' => $state->value,
            'stateLabel' => $state->label(),
        ];
    }

    /**
     * Keep the page no longer than the midnight, in the website's time zone, that puts one of $documents
     * in force, nor than $until: nothing is written then, so no purge would follow.
     *
     * @param  iterable<LegalDocumentDetail>  $documents
     */
    public function keepUntilChange(iterable $documents, ?DateTimeInterface $until = null): void
    {
        $today = $this->time->now()->toDateString();
        $ends = $until === null ? [] : [CarbonImmutable::instance($until)];
        foreach ($documents as $document) {
            if (LegalDocumentState::of($document, $today) === LegalDocumentState::NotYet) {
                $ends[] = CarbonImmutable::parse((string) $document->inForceFrom()?->toDateString(), $this->time->zone())->startOfDay();
            }
        }
        usort($ends, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);
        app(PageEndTime::class)->until($ends[0] ?? null);
    }
}
