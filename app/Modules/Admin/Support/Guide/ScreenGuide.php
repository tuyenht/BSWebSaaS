<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Guide;

use App\Modules\Admin\Support\SectionWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

/**
 * The «Hướng dẫn» of the screens whose guide is the design's plain one (the board's guide.js step sets):
 * the member's role box (what their permissions let them do on the screen), the screen's purpose, one
 * part «Cách làm ở màn này» whose steps point at the screen's data-guide="…" marks, and the screen's
 * common questions. A step whose mark the screen did not draw (no permission, an empty list, hidden at
 * this width) is skipped in the browser, so the steps listed are always the member's own.
 *
 * Every word is in lang/*.json under guide.<screen>.*: purpose, none (the role box with no permission
 * of the list), p<i> (what permission i allows), <step>_t and <step> (a step's title and text, where
 * [[@]] is the label the marked control carries), q<i> / a<i> (a question and its answer). A Settings
 * section reads guide.settings.* for the parts every section shares and guide.settings_<section>.* for
 * its own steps and questions; its purpose is the section's own description (admin.set.desc.*). A
 * screen with `words` reads any key it lacks from that screen's words (the product categories, whose
 * tree is the post categories' own). A step the design lists without «Chỉ cho tôi» is listed-only
 * (`list`): read in the drawer, passed by in a tour. A step in `off` reads <step>_off for a member
 * without that ability (its control is drawn locked). A step in `fill` needs the screen to give the
 * word it names (print()'s `fill`) and is left out without it. A step in `need` is left out for a
 * member without that ability, whose screen does not draw its control at all.
 */
final class ScreenGuide
{
    /**
     * perms: [ability (several joined by "|": any of them), the key of what it allows]; steps: id =>
     * the data-guide mark(s) it points at, the first one shown wins (mark => text key when the marks
     * read differently); faq: how many questions; wf: the screen speaks of the website's approval flow
     * in its role box (the dashboard); words, list, off, fill, need: see above.
     *
     * @var array<string, array{perms: list<array{0: string, 1: string}>, steps: array<string, string|list<string>|array<string, string>>, faq: int, wf?: bool, words?: string, list?: list<string>, off?: array<string, string>, fill?: array<string, string>, need?: array<string, string>}>
     */
    private const SCREENS = [
        'dashboard' => [
            'perms' => [['entries.create', 'p1'], ['entries.publish', 'p2'], ['entries.approve', 'p3'], ['users.invite', 'p4']],
            'steps' => ['todo' => 'dash-todo', 'start' => 'dash-start', 'review' => 'dash-review', 'returned' => 'dash-returned', 'mine' => 'dash-mine', 'quick' => 'dash-quick', 'help' => 'dash-help'],
            'faq' => 2,
            'wf' => true,
        ],
        // the console's «Tổng quan»: a figure's card, then the list of what needs attention
        'overview' => [
            'perms' => [['platform.tenants.view', 'p1'], ['platform.sites.view', 'p2']],
            'steps' => ['figures' => 'ov-figure', 'attention' => 'ov-attention'],
            'faq' => 0,
        ],
        'customers' => [
            'perms' => [['platform.billing.manage', 'p1']],
            // «Đổi gói…» sits in the row's ⋮, locked with its reason for a member who may not change plans
            'steps' => ['search' => 'search', 'filter' => 'filter-button', 'open' => 'row-open', 'plan' => 'row-more', 'more' => 'row-more'],
            'faq' => 2,
            'list' => ['search', 'plan'],
            'off' => ['plan' => 'platform.billing.manage'],
        ],
        'sites' => [
            'perms' => [['platform.sites.manage', 'p1'], ['platform.sites.impersonate', 'p2']],
            'steps' => ['search' => 'search', 'open' => 'row-open', 'status' => 'filter'],
            // the board's first question (creating a website) and its third (a website's own language limit)
            // wait for their backend: there is no create flow and no language-limit control yet
            'faq' => 1,
            'list' => ['search', 'status'],
        ],
        'products' => [
            'perms' => [['catalog.manage', 'p1']],
            // the phone's select-all box reads differently from a row's box
            'steps' => ['add' => 'add', 'tabs' => 'tabs', 'filter' => 'filter-button', 'open' => 'row-open', 'more' => 'row-more', 'search' => 'search',
                'bulk' => ['bulk-all' => 'bulk_all', 'row-check' => 'bulk']],
            'faq' => 2,
            'list' => ['search', 'bulk'],
        ],
        // scope: the role line of a member who works in a few categories only, naming them
        'cats' => [
            'perms' => [['taxonomies.manage', 'p1']],
            'steps' => ['scope' => 'scope', 'add' => 'add', 'chips' => 'chips', 'edit' => 'row-edit', 'child' => 'row-child', 'more' => 'row-more', 'search' => 'search', 'order' => 'rows'],
            'faq' => 2,
            'list' => ['search', 'order'],
            'fill' => ['scope' => 'list'],
            // a member who only sees the categories reads that the order is not theirs to change
            'off' => ['order' => 'taxonomies.manage'],
        ],
        // the product categories: the same tree, its questions only the keyboard keys
        'catalog_cats' => [
            'perms' => [['taxonomies.manage', 'p1']],
            'steps' => ['scope' => 'scope', 'add' => 'add', 'chips' => 'chips', 'edit' => 'row-edit', 'child' => 'row-child', 'more' => 'row-more', 'search' => 'search', 'order' => 'rows'],
            'faq' => 1,
            'words' => 'cats',
            'list' => ['search', 'order'],
            'fill' => ['scope' => 'list'],
            // a member who only sees the categories reads that the order is not theirs to change
            'off' => ['order' => 'taxonomies.manage'],
        ],
        'menus' => [
            'perms' => [['menus.manage', 'p1']],
            'steps' => ['add' => 'add-items', 'drag' => 'rows', 'more' => 'row-more', 'save' => ['save', 'save-b'], 'site' => 'site'],
            'faq' => 3,
            'list' => ['site'],
        ],
        'media' => [
            'perms' => [['media.upload', 'p1'], ['media.delete.any|media.delete.own', 'p2'], ['media.purge', 'p3']],
            'steps' => ['upload' => 'add', 'filter' => 'filter-button', 'sort' => 'sort', 'open' => 'row-open', 'search' => 'search'],
            'faq' => 3,
            'list' => ['search'],
        ],
        'forms' => [
            'perms' => [['forms.manage', 'p1']],
            'steps' => ['add' => 'add', 'tabs' => 'tabs', 'search' => 'search', 'open' => 'row-open', 'switch' => 'row-switch', 'more' => 'row-more'],
            'faq' => 2,
        ],
        'leads' => [
            'perms' => [['forms.view', 'p1'], ['forms.manage', 'p2']],
            // «Tải danh sách về máy» sits in the head's ⋮
            'steps' => ['tabs' => 'tabs', 'search' => 'search', 'call' => 'call', 'export' => 'more', 'older' => 'older'],
            'faq' => 2,
            'list' => ['search', 'export', 'older'],
            // a member who only reads leads has no ⋮ at all
            'need' => ['export' => 'forms.manage'],
        ],
        'workflow' => [
            'perms' => [['platform.workflows.manage', 'p1']],
            'steps' => ['switch' => 'row-switch', 'pick' => 'row-pick', 'diagram' => ['row-diagram', 'row-diagram-s'], 'save' => ['save', 'save-b'], 'reload' => 'reload'],
            'faq' => 2,
        ],
        'members' => [
            'perms' => [['users.invite', 'p1'], ['users.manage', 'p2']],
            // «Xóa khỏi website…» sits in the row's ⋮
            'steps' => ['add' => 'add', 'tabs' => 'tabs', 'roles' => 'filter-button', 'edit' => 'row-edit', 'more' => 'row-more', 'search' => 'search', 'remove' => 'row-more'],
            'faq' => 4,
            'list' => ['search', 'remove'],
        ],
        'audit' => [
            'perms' => [],
            'steps' => ['search' => 'search', 'filter' => 'filter-button', 'support' => ['support', 'filter-button']],
            'faq' => 2,
            'list' => ['search', 'support'],
        ],
        'staff' => [
            'perms' => [['platform.users.manage', 'p1']],
            'steps' => ['add' => 'add', 'more' => 'row-more'],
            'faq' => 2,
        ],
        // a website's own log
        'activity' => [
            'perms' => [['activity.view', 'p1']],
            'steps' => ['search' => 'search', 'filter' => 'filter-button', 'support' => ['support', 'filter-button'], 'open' => 'row-open', 'export' => 'export'],
            'faq' => 2,
            'list' => ['search', 'support', 'export'],
        ],
        'plans' => [
            'perms' => [['platform.billing.manage', 'p1']],
            'steps' => ['add' => 'add', 'sold' => 'row-switch', 'types' => 'types', 'more' => 'row-more'],
            'faq' => 3,
            'list' => ['types'],
        ],
        'pricing' => [
            'perms' => [['platform.billing.manage', 'p1']],
            'steps' => ['packs' => 'tabs', 'prices' => 'tabs', 'addons' => 'tabs'],
            'faq' => 2,
        ],
        'payments' => [
            'perms' => [['platform.billing.manage', 'p1']],
            'steps' => ['find' => 'search', 'record' => 'row-record', 'review' => 'tabs', 'invoices' => 'tabs'],
            'faq' => 2,
            'list' => ['record'],
            // a member who only reads payments has no «Ghi nhận tiền»
            'need' => ['record' => 'platform.billing.manage'],
        ],
    ];

    /**
     * A Settings section's own steps and questions beside the shared ones; the shared steps come first
     * (the (i) note, the section menu's search), the save bar's last.
     *
     * @var array<string, array{steps: array<string, string|list<string>|array<string, string>>, faq: int, list?: list<string>}>
     */
    private const SECTIONS = [
        // help: «Nhờ hỗ trợ trỏ giúp», in a domain's open pointing steps
        'domains' => ['steps' => ['add' => 'add', 'list' => 'list-head', 'next' => 'row-next', 'more' => 'row-more', 'help' => 'help'], 'faq' => 2, 'list' => ['help']],
        'redirects' => ['steps' => ['add' => 'add', 'tabs' => 'tabs', 'filter' => 'filter-button', 'edit' => 'row-edit', 'more' => 'row-more', 'search' => 'search', 'bulk' => 'row-check'], 'faq' => 1,
            'list' => ['search', 'bulk']],
        // the platform's own «Thông tin»: its two groups of fields
        'system-info' => ['steps' => ['name' => 'platform-name', 'support' => 'platform-support'], 'faq' => 2],
    ];

    /** @return list<string> the screens with a plain guide */
    public static function screens(): array
    {
        return array_keys(self::SCREENS);
    }

    /**
     * Every mark a screen's steps point at, for the check that each one is drawn somewhere.
     *
     * @return array<string, list<string>>
     */
    public static function targets(): array
    {
        $out = [];
        foreach (self::SCREENS as $screen => $def) {
            $out[$screen] = array_merge(...array_map(self::marksOf(...), array_values($def['steps'])));
        }
        foreach (self::SECTIONS as $section => $def) {
            $out['settings.'.$section] = array_merge(['set-info', 'set-search', 'save'], ...array_map(self::marksOf(...), array_values($def['steps'])));
        }

        return $out;
    }

    /** @return list<string> the Settings sections with steps of their own */
    public static function sections(): array
    {
        return array_keys(self::SECTIONS);
    }

    /**
     * What a screen prints for its guide part on its first draw: the guide of the member signed in, or
     * null on the redraws that follow (the part keeps what it printed through them, wire:ignore) and for
     * nobody signed in. `only` names the steps the screen draws this time, when it leaves whole parts
     * out for a member (the dashboard's cards), so the guide never names a part the member cannot see.
     * `workflows` names the website's active approval flows on a screen that speaks of them (none: it
     * publishes straight away; null: not known, so the role box says nothing of them). `fill` gives the
     * words a step's text takes (the categories a member works in); `section` names the content section the
     * screen shows, whose own words are read where it has some (SectionWords).
     *
     * @param  list<string>|null  $only
     * @param  list<string>|null  $workflows
     * @param  array<string, string>  $fill
     * @return array<string, mixed>|null
     */
    public static function print(string $screen, string $title, ?array $only = null, ?array $workflows = null, array $fill = [], ?string $section = null): ?array
    {
        $user = self::firstDrawUser();

        return $user === null ? null : self::for($screen, $user, $title, $only, $workflows, $fill, $section)->toArray($user, self::siteId());
    }

    /**
     * The same for a Settings section; `saves` says the section has the save bar.
     *
     * @return array<string, mixed>|null
     */
    public static function printSection(string $section, string $title, bool $saves): ?array
    {
        $user = self::firstDrawUser();

        return $user === null ? null : self::section($section, $user, $title, $saves)->toArray($user, self::siteId());
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>|null  $workflows
     * @param  array<string, string>  $fill
     */
    public static function for(string $screen, User $user, string $title, ?array $only = null, ?array $workflows = null, array $fill = [], ?string $section = null): Guide
    {
        $def = self::SCREENS[$screen] ?? ['perms' => [], 'steps' => [], 'faq' => 0];
        $words = $def['words'] ?? null;
        $t = fn (string $key): string => self::t($words !== null && ! Lang::has('guide.'.$screen.'.'.$key) ? $words : $screen, $key, $fill, $section);
        $flows = ($def['wf'] ?? false) ? $workflows : null;
        $role = self::role($user, $def['perms'], $t, $flows);
        $steps = $only === null ? $def['steps'] : array_intersect_key($def['steps'], array_flip($only));
        // a step whose words the screen did not give is not this member's (the scope of one who works everywhere)
        $steps = array_diff_key($steps, array_filter($def['fill'] ?? [], fn (string $word): bool => ($fill[$word] ?? '') === ''));
        $steps = array_diff_key($steps, array_flip(self::locked($user, $def['need'] ?? [])));

        // the scenario the first-visit offer remembers: a change of role or of approval flow offers it again
        $scenario = $screen.'|'.($role['name'] ?? '-').($flows === null ? '' : '|'.($flows === [] ? '-' : implode(',', $flows)));
        $guide = new Guide($screen, $title, $scenario, $role, $t('purpose'));
        $guide->part('main', Cast::string(__('guide.screen.part_main')), self::steps($steps, $t, $def['list'] ?? [], self::locked($user, $def['off'] ?? [])));

        return $guide->faq(self::questions($def['faq'], $t));
    }

    public static function section(string $section, User $user, string $title, bool $saves): Guide
    {
        $own = self::SECTIONS[$section] ?? ['steps' => [], 'faq' => 0];
        $shared = fn (string $key): string => self::t('settings', $key);
        $mine = fn (string $key): string => self::t('settings_'.$section, $key);
        $role = self::role($user, [['settings.manage', 'p1']], $shared);
        $purpose = Lang::has('admin.set.desc.'.$section) ? Cast::string(__('admin.set.desc.'.$section))
            : (Lang::has('admin.set.sd.'.$section) ? Cast::string(__('admin.set.sd.'.$section)) : $shared('purpose'));

        $guide = new Guide('settings.'.$section, $title, 'settings.'.$section.'|'.($role['name'] ?? '-'), $role, $purpose);
        $guide->part('main', Cast::string(__('guide.screen.part_main')), array_merge(
            self::steps(['info' => 'set-info', 'nav' => 'set-search'], $shared),
            self::steps($own['steps'], $mine, $own['list'] ?? []),
            $saves ? self::steps(['save' => 'save'], $shared) : [],
        ));

        return $guide->faq(array_merge($saves ? self::questions(3, $shared) : [], self::questions($own['faq'], $mine)));
    }

    /**
     * The role box: the member's highest role and what the screen's permissions let them do, joined
     * (the first letter lowered, as it follows "nhóm quyền X:"); a member holding none of them reads
     * the screen's "none" words. No role box for someone with no role here (platform staff on a website).
     * With the website's approval flows known, the note says whether posts go through one, and with
     * none, sending for review and approving are left out: there is no step for them.
     *
     * @param  list<array{0: string, 1: string}>  $perms
     * @param  \Closure(string): string  $t
     * @param  list<string>|null  $flows
     * @return array{name: string, may: string, note: string}|null
     */
    private static function role(User $user, array $perms, \Closure $t, ?array $flows = null): ?array
    {
        $name = RoleLabel::topOf($user);
        if ($name === null) {
            return null;
        }
        $may = [];
        foreach ($perms as [$abilities, $key]) {
            if ($flows === [] && in_array($abilities, ['entries.approve', 'entries.submit'], true)) {
                continue;
            }
            foreach (explode('|', $abilities) as $ability) {
                if ($user->can($ability)) {
                    $may[] = $t($key);
                    break;
                }
            }
        }

        return [
            'name' => $name,
            'may' => GuideText::lower($may === [] ? $t('none') : implode(Cast::string(__('guide.list.sep')), $may)),
            'note' => Cast::string(__('guide.screen.note')).match (true) {
                $flows === null => '',
                $flows === [] => ' '.Cast::string(__('guide.screen.wf_off')),
                default => ' '.Cast::string(__('guide.screen.wf_on', ['flows' => implode(Cast::string(__('guide.list.sep')), $flows)])),
            },
        ];
    }

    /**
     * @param  array<string, string|list<string>|array<string, string>>  $steps
     * @param  \Closure(string): string  $t
     * @param  list<string>  $list  the listed-only steps
     * @param  list<string>  $locked  the steps whose control this member sees locked
     * @return list<array<string, mixed>>
     */
    private static function steps(array $steps, \Closure $t, array $list = [], array $locked = []): array
    {
        $out = [];
        foreach ($steps as $id => $targets) {
            $own = in_array($id, $locked, true) ? $id.'_off' : $id;
            $variants = [];
            foreach (self::readings($targets, $own) as [$target, $key]) {
                $variants[] = Guide::on($target, $t($id.'_t'), $t($key));
            }
            $out[] = Guide::step($id, $variants, tour: ! in_array($id, $list, true));
        }

        return $out;
    }

    /**
     * A step's marks, each with the key of its words: one mark, a list read alike, or mark => key.
     *
     * @param  string|list<string>|array<string, string>  $targets
     * @return list<array{0: string, 1: string}>
     */
    private static function readings(string|array $targets, string $key): array
    {
        if (is_string($targets)) {
            return [[$targets, $key]];
        }
        if (array_is_list($targets)) {
            return array_map(fn (string $target): array => [$target, $key], $targets);
        }
        $out = [];
        foreach ($targets as $target => $own) {
            $out[] = [(string) $target, $own];
        }

        return $out;
    }

    /**
     * @param  string|list<string>|array<string, string>  $targets
     * @return list<string>
     */
    private static function marksOf(string|array $targets): array
    {
        return array_column(self::readings($targets, ''), 0);
    }

    /**
     * @param  array<string, string>  $off
     * @return list<string>
     */
    private static function locked(User $user, array $off): array
    {
        return array_keys(array_filter($off, fn (string $ability): bool => ! $user->can($ability)));
    }

    /**
     * @param  \Closure(string): string  $t
     * @return list<array{0: string, 1: string}>
     */
    private static function questions(int $n, \Closure $t): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = [$t('q'.$i), $t('a'.$i)];
        }

        return $out;
    }

    /** @param  array<string, string>  $fill */
    private static function t(string $screen, string $key, array $fill = [], ?string $section = null): string
    {
        return SectionWords::text($section, 'guide.'.$screen.'.'.$key, $fill);
    }

    private static function firstDrawUser(): ?User
    {
        if (Livewire::isLivewireRequest()) {
            return null;
        }
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private static function siteId(): int
    {
        $site = app(CurrentSite::class);

        return $site->hasId() ? $site->id() : 0;
    }
}
