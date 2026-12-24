<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Support\Carbon;

/**
 * «Hoạt động gần đây» on "Tổng quan": the newest rows of the website's own log. They come from
 * AuditLogFilter::forSite(), as those of «Nhật ký hoạt động» do, and are put in words by the same
 * AuditCatalog and AuditEntryView, so what that screen keeps from a website stays off this card too.
 *
 * The caller asks AuditLogFilter::mayReadSite() first, on every render.
 */
final readonly class RecentActivity
{
    public const int ROWS = 5;

    /** Codes whose label is a sentence with a subject of its own («Tên miền không còn trỏ về hệ thống»): a colon goes before it. */
    private const array OWN_SUBJECT = [
        'tenancy.domain.taken_over', 'tenancy.domain.failing', 'tenancy.domain.expiring', 'tenancy.domain.recovered', 'rbac.owner.recovered',
    ];

    public function __construct(private AuditCatalog $catalog, private BoundedRead $bounded, private PlatformBrand $brand) {}

    /**
     * Newest first: one read of the log and one of the names, under the log screen's time limit. `by`
     * is the person whose initials stand beside the row: the support staff member when there is one. `lead`
     * is who did it, with what the language puts before `what`.
     *
     * @return list<array{lead: string, by: string, what: string, at: Carbon|null}>
     */
    public function read(int $siteId): array
    {
        return $this->bounded->within(function () use ($siteId): array {
            $rows = AuditLogFilter::of('', [], [], [], '', '', '', false, '', '')->forSite($siteId)->rows()
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::ROWS)
                ->get(['created_at', 'action', 'actor_id', 'actor_label', 'impersonator_id', 'impersonator_label', 'meta']);

            $people = $rows->pluck('actor_id')->merge($rows->pluck('impersonator_id'))->filter()->unique()->values()->all();
            $names = [];
            foreach ($people === [] ? [] : User::query()->whereIn('id', $people)->get(['id', 'name']) as $user) {
                $names[$user->id] = $user->name;
            }
            $entries = new AuditEntryView($names, $this->brand->name());

            $list = [];
            foreach ($rows as $row) {
                $at = $row->getAttribute('created_at');
                $own = in_array($row->action, self::OWN_SUBJECT, true);
                $list[] = [
                    'lead' => Cast::string(__($own ? 'dash.act_who_own' : 'dash.act_who', ['who' => $entries->who($row)])),
                    'by' => $entries->staff($row) ?? $entries->member($row),
                    'what' => $this->sentence($this->catalog->label($row->action, onSite: true), $entries->target($row), $own),
                    'at' => $at instanceof Carbon ? $at : null,
                ];
            }

            return $list;
        });
    }

    /**
     * The log's label after the person's name, and what it was done to. The label loses its capital, except
     * one that opens «HTTPS», a sentence of its own, and a foreign word in Japanese or Chinese.
     */
    private function sentence(string $label, string $target, bool $own): string
    {
        $keep = $own || in_array(app()->getLocale(), ['ja', 'zh'], true);
        $what = ! $keep && preg_match('/^\p{Lu}(?!\p{Lu})/u', $label) === 1 ? mb_lcfirst($label) : $label;

        return $target === '' ? $what : Cast::string(__('dash.act_what', ['what' => $what, 'target' => $target]));
    }
}
