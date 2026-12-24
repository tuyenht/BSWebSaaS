<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Notifications\Contracts\NoticeWording;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Traits\Localizable;

/**
 * The admin's words for coded notice facts: `by_platform` (who acted, read as `:actor` where no name is
 * stored: SitePersonName::ofFacts()), `roles` (list of role name + whether built in),
 * `screen_route` (read as `:screen`, the name the menu gives it), an empty `staff` (support staff
 * with no name), `feature_key` (read as `:feature`, the name the plan screens give it; beside it an
 * empty `actor` reads «(không tên)») and a plan's room in bytes (`limit_bytes`, `left_bytes`, read as
 * `:limit` and `:left`). A built-in role reads its translated label, a site's own role its own name; a
 * screen or a feature that no longer has a name reads "this item".
 */
final class NoticeWords implements NoticeWording
{
    use Localizable;

    #[\Override]
    public function words(array $data): array
    {
        return array_map(static fn (array $labels): string => implode(', ', $labels), $this->labels($data));
    }

    #[\Override]
    public function wordsInEveryLanguage(array $data): array
    {
        if ($this->labels($data) === []) {
            return []; // most notices hold text only: no language files are listed for them
        }

        // each label once: a site's own role is the same word in every language, and the line is cut short
        $all = [];
        foreach (Locales::codes() as $code) {
            foreach ($this->withLocale($code, fn (): array => $this->labels($data)) as $key => $labels) {
                $all[$key] = array_values(array_unique([...$all[$key] ?? [], ...$labels]));
            }
        }

        return array_map(static fn (array $labels): string => implode(' ', $labels), $all);
    }

    /**
     * The coded facts of $data, each as its labels in the current language.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, list<string>>
     */
    private function labels(array $data): array
    {
        $facts = [];
        $actor = SitePersonName::ofFacts($data);
        if ($actor !== null) {
            $facts['actor'] = [$actor];
        }
        $roles = $data['roles'] ?? null;
        if (is_array($roles)) {
            $labels = [];
            foreach ($roles as $role) {
                if (is_array($role) && is_string($role['name'] ?? null)) {
                    $labels[] = RoleLabel::forName($role['name'], ($role['system'] ?? false) === true);
                }
            }
            $facts['roles'] = $labels;
        }
        $route = $data['screen_route'] ?? null;
        if (is_string($route)) {
            $facts['screen'] = [AdminErrorPages::screenTitleOf($route) ?? Cast::string(__('errors.this_item'))];
        }
        if (($data['staff'] ?? null) === '') {
            $facts['staff'] = [Cast::string(__('admin.support.staff'))];
        }
        $feature = $data['feature_key'] ?? null;
        if (is_string($feature)) {
            $facts['feature'] = [FeatureRegistry::has($feature) ? PlanFeatureText::name($feature) : Cast::string(__('errors.this_item'))];
            if (($data['actor'] ?? null) === '') {
                $facts['actor'] = [Cast::string(__('entries.unnamed'))];
            }
        }
        $limit = $data['limit_bytes'] ?? null;
        if (is_int($limit)) {
            $facts['limit'] = [Bytes::ofPlan($limit, $limit)];
            if (is_int($data['left_bytes'] ?? null)) {
                $facts['left'] = [Bytes::ofPlan($data['left_bytes'], $limit)];
            }
        }

        return $facts;
    }
}
