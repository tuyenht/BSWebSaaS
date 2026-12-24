<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Errors\AdminErrorPages;
use App\Modules\Notifications\Contracts\NoticeWording;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Traits\Localizable;

/**
 * The admin's words for coded notice facts: `roles` (list of role name + whether built in),
 * `screen_route` (read as `:screen`, the name the menu gives it) and an empty `staff` (support staff
 * with no name). A built-in role reads its translated label, a site's own role its own name; a screen
 * that no longer has a name reads "this item".
 */
final class NoticeWords implements NoticeWording
{
    use Localizable;

    #[\Override]
    public function words(array $data): array
    {
        $words = [];
        $roles = $data['roles'] ?? null;
        if (is_array($roles)) {
            $labels = [];
            foreach ($roles as $role) {
                if (is_array($role) && is_string($role['name'] ?? null)) {
                    $labels[] = RoleLabel::forName($role['name'], ($role['system'] ?? false) === true);
                }
            }
            $words['roles'] = implode(', ', $labels);
        }
        $route = $data['screen_route'] ?? null;
        if (is_string($route)) {
            $words['screen'] = AdminErrorPages::screenTitleOf($route) ?? Cast::string(__('errors.this_item'));
        }
        if (($data['staff'] ?? null) === '') {
            $words['staff'] = Cast::string(__('admin.support.staff'));
        }

        return $words;
    }

    #[\Override]
    public function wordsInEveryLanguage(array $data): array
    {
        if ($this->words($data) === []) {
            return []; // most notices hold text only: no language files are listed for them
        }

        $all = [];
        foreach (Locales::codes() as $code) {
            foreach ($this->withLocale($code, fn (): array => $this->words($data)) as $key => $text) {
                $all[$key][$text] = $text;
            }
        }

        return array_map(static fn (array $texts): string => implode(' ', $texts), $all);
    }
}
