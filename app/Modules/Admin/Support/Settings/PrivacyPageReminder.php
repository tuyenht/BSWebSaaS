<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Support\Facades\Gate;

/**
 * Whether the website's privacy page still says in Vietnamese that it uses no tracking tools, as the
 * shipped page text does. The page is the one the storefront's privacy links point at
 * (PrivacyPolicyLink). The caller asks only when such a tool is on. An edited sentence no longer
 * matches.
 */
final class PrivacyPageReminder
{
    /** The words of the shipped privacy page (database/page-templates, database/content-packs). */
    public const string OLD_SENTENCE = 'không dùng cookie quảng cáo và không dùng công cụ theo dõi';

    public function __construct(
        private readonly PrivacyPolicyLink $privacy,
        private readonly SiteLocale $locales,
    ) {}

    /**
     * The page to correct: its title and, for a member who may edit it, the editor's address on its
     * Vietnamese text. Null when there is nothing to correct.
     *
     * @return array{title: string, url: string|null}|null
     */
    public function for(User $user): ?array
    {
        $page = $this->privacy->page();
        if ($page === null) {
            return null;
        }

        $stillSaid = EntryTranslation::query()
            ->where('entry_id', $page->id)
            ->where('locale', 'vi')
            ->where('status', 'published')
            ->whereRaw('body::text ilike ?', ['%'.self::OLD_SENTENCE.'%'])
            ->exists();
        if (! $stillSaid) {
            return null;
        }

        $url = null;
        if (Gate::forUser($user)->allows('update', $page)) {
            $locale = $this->locales->default() === 'vi' ? [] : ['locale' => 'vi'];
            $url = route('admin.entries.edit', ['ulid' => $page->ulid] + $locale);
        }

        return ['title' => Cast::string($page->getAttribute('title')), 'url' => $url];
    }
}
