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
 * model page given to websites once did. The page is the one the storefront's privacy links point a
 * Vietnamese reader at (PrivacyPolicyLink). The caller asks only when such a tool is on. An edited
 * sentence no longer matches.
 */
final class PrivacyPageReminder
{
    /** The part of the sentence that is untrue once a tool is on. */
    public const string OLD_SENTENCE = 'không dùng công cụ theo dõi';

    /** The page's text as it is read: a line break is a space, bold and link marks are left out, any run of spaces is one. */
    private const string TEXT_READ = <<<'SQL'
        regexp_replace(regexp_replace(regexp_replace(body::text, '<br[^>]*>|\\[nrt]', ' ', 'gi'), '</?[a-z][^>]*>|\*', '', 'gi'), '(\s|\u00a0|&nbsp;)+', ' ', 'g')
        SQL;

    public function __construct(
        private readonly PrivacyPolicyLink $privacy,
        private readonly SiteLocale $locales,
    ) {}

    /**
     * The page to correct: its Vietnamese title and, for a member who may edit it, the editor's address
     * on its Vietnamese text. Null when there is nothing to correct, or visitors cannot open Vietnamese.
     *
     * @return array{title: string, url: string|null}|null
     */
    public function for(User $user): ?array
    {
        $page = $this->locales->isPublic('vi') ? $this->privacy->page('vi') : null;
        if ($page === null) {
            return null;
        }

        $title = EntryTranslation::query()
            ->where('entry_id', $page->id)
            ->where('locale', 'vi')
            ->where('status', 'published')
            ->whereRaw(self::TEXT_READ.' ilike ?', ['%'.self::OLD_SENTENCE.'%'])
            ->value('title');
        if ($title === null) {
            return null;
        }

        $url = null;
        if (Gate::forUser($user)->allows('update', $page)) {
            $locale = $this->locales->default() === 'vi' ? [] : ['locale' => 'vi'];
            $url = route('admin.entries.edit', ['ulid' => $page->ulid] + $locale);
        }

        return ['title' => Cast::string($title), 'url' => $url];
    }
}
