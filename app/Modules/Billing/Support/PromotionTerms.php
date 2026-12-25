<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use DateTimeInterface;

/**
 * The terms of a promotion as staff enter them, checked and tidied by from(): the only way to one. A draft
 * may still lack its start, its code and its benefits; SubmitPromotion asks for them.
 *
 *  - an end is the first instant the promotion no longer runs; no end: until it is stopped;
 *  - no number of uses, no budget: no such limit; each customer always has one (1 by default);
 *  - the code is trimmed and put in upper case first; `item` is a catalog code, null for every plan.
 */
final readonly class PromotionTerms
{
    public const int MAX_BENEFITS = 50;

    private const int MAX_USES = 2_147_483_647;

    /** @param list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}> $benefits */
    private function __construct(
        public string $name,
        public string $audience,
        public ?string $startsAt,
        public ?string $endsAt,
        public ?int $maxUses,
        public int $perAccountLimit,
        public ?int $budgetVnd,
        public ?string $code,
        public array $benefits,
    ) {}

    /**
     * @param  list<array{item: string|null, percent_bp?: int|null, amount_vnd?: int|null}>  $benefits
     *
     * @throws PromotionRefused name_required · text_too_long · audience_invalid · dates_invalid · limit_invalid ·
     *                          budget_invalid · code_invalid · too_many_benefits · benefit_invalid · benefit_twice
     */
    public static function from(
        string $name,
        string $audience = Promotion::EVERYONE,
        ?DateTimeInterface $startsAt = null,
        ?DateTimeInterface $endsAt = null,
        ?int $maxUses = null,
        int $perAccountLimit = 1,
        ?int $budgetVnd = null,
        ?string $code = null,
        array $benefits = [],
    ): self {
        $name = Promotions::text($name, 120) ?? throw new PromotionRefused(PromotionRefused::NAME_REQUIRED);
        if (! in_array($audience, [Promotion::EVERYONE, Promotion::ACCOUNTS], true)) {
            throw new PromotionRefused(PromotionRefused::AUDIENCE_INVALID);
        }
        $starts = $startsAt === null ? null : Catalog::at($startsAt);
        $ends = $endsAt === null ? null : Catalog::at($endsAt);
        // both in UTC to the microsecond, so the texts compare as the instants do
        if ($starts !== null && $ends !== null && $ends <= $starts) {
            throw new PromotionRefused(PromotionRefused::DATES_INVALID);
        }
        foreach ([$maxUses ?? 1, $perAccountLimit] as $limit) {
            if ($limit < 1 || $limit > self::MAX_USES) {
                throw new PromotionRefused(PromotionRefused::LIMIT_INVALID);
            }
        }
        if ($budgetVnd !== null && $budgetVnd < 1) {
            throw new PromotionRefused(PromotionRefused::BUDGET_INVALID);
        }

        return new self($name, $audience, $starts, $ends, $maxUses, $perAccountLimit, $budgetVnd, self::code($code), self::benefits($benefits));
    }

    /**
     * The terms by name, as the audit trail keeps them; the benefits in the order of their items, so two sets
     * compare whatever order they were typed in.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return [
            'name' => $this->name, 'code' => $this->code, 'audience' => $this->audience, 'starts_at' => $this->startsAt, 'ends_at' => $this->endsAt,
            'max_uses' => $this->maxUses, 'per_account_limit' => $this->perAccountLimit, 'budget_vnd' => $this->budgetVnd,
            'benefits' => self::inOrder($this->benefits),
        ];
    }

    /**
     * @param  list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>  $benefits
     * @return list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>
     */
    public static function inOrder(array $benefits): array
    {
        usort($benefits, static fn (array $a, array $b): int => ($a['item'] ?? '') <=> ($b['item'] ?? ''));

        return $benefits;
    }

    /** @throws PromotionRefused code_invalid */
    private static function code(?string $typed): ?string
    {
        $code = strtoupper(trim($typed ?? ''));
        if ($code === '') {
            return null;
        }
        if (preg_match('/\A[A-Z0-9]{4,20}\z/', $code) !== 1) {
            throw new PromotionRefused(PromotionRefused::CODE_INVALID);
        }

        return $code;
    }

    /**
     * @param  list<array{item: string|null, percent_bp?: int|null, amount_vnd?: int|null}>  $benefits
     * @return list<array{item: string|null, percent_bp: int|null, amount_vnd: int|null}>
     *
     * @throws PromotionRefused too_many_benefits · benefit_invalid · benefit_twice
     */
    private static function benefits(array $benefits): array
    {
        if (count($benefits) > self::MAX_BENEFITS) {
            throw new PromotionRefused(PromotionRefused::TOO_MANY_BENEFITS);
        }
        $checked = [];
        $seen = [];
        foreach ($benefits as $benefit) {
            $item = $benefit['item'];
            $percent = $benefit['percent_bp'] ?? null;
            $amount = $benefit['amount_vnd'] ?? null;
            if (($percent === null) === ($amount === null) || ($percent !== null && ($percent < 1 || $percent > 10_000)) || ($amount !== null && $amount < 1)) {
                throw new PromotionRefused(PromotionRefused::BENEFIT_INVALID, item: $item);
            }
            // '' stands for «every plan» here only: an item's code is never empty
            if (isset($seen[$item ?? ''])) {
                throw new PromotionRefused(PromotionRefused::BENEFIT_TWICE, item: $item);
            }
            $seen[$item ?? ''] = true;
            $checked[] = ['item' => $item, 'percent_bp' => $percent, 'amount_vnd' => $amount];
        }

        return $checked;
    }
}
