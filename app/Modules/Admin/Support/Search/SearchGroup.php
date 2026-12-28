<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

/**
 * One group of the admin search («Màn», a content type, «Sản phẩm», «Thành viên», «Cài đặt») with the
 * rows shown and, on the results page, how many there are.
 *
 * - $count stops at AdminSearch::CAP: past it, $capped is true and the page reads «100+».
 * - $lower: even the rarest word typed was too common to gather every match, so the newest items were
 *   examined instead and the count says "at least".
 * - $next: the cursor of «Xem thêm» (null when nothing follows); opaque, never a numeric id.
 * - $type: a content group's kind of entry ('page' or 'post'; null for the other groups), so the
 *   drop-down can draw a post's row as board 01 does («Bài viết · Tin tức · đã đăng»).
 */
final readonly class SearchGroup
{
    /**
     * @param  list<SearchHit>  $hits
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $hits,
        public ?int $count = null,
        public bool $capped = false,
        public bool $lower = false,
        public ?string $next = null,
        public ?string $type = null,
    ) {}

    /** The same group with its first $rows rows only, without counts or cursor (the quick results show neither). */
    public function first(int $rows): self
    {
        return new self($this->key, $this->label, array_slice($this->hits, 0, $rows), type: $this->type);
    }

    /**
     * @return array{key: string, label: string, count: int|null, capped: bool, lower: bool, next: string|null, hits: list<array{title: string, url: string, meta: string|null, status: string|null, locales: list<string>}>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'count' => $this->count,
            'capped' => $this->capped,
            'lower' => $this->lower,
            'next' => $this->next,
            'hits' => array_map(static fn (SearchHit $hit): array => $hit->toArray(), $this->hits),
        ];
    }
}
