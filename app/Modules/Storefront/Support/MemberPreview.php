<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\SignedInSession;
use App\Modules\Storefront\Http\Middleware\StorefrontSession;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A public address that answers 404 only because what it names is not on the website yet: its
 * language is switched on for editors but not open to visitors (`site_locales.is_public` off), or
 * its page, post or product exists but is not published. A signed-in member of this website who may
 * preview that item is sent (302) to the admin's preview of it instead (admin.entries.preview /
 * admin.catalog.preview, addressed by ulid, with the language), so a link a colleague shares, or one
 * typed by hand, opens what it names.
 *
 * Everyone else gets the 404 exactly as before. Only a request that brought the session cookie has a
 * session here (StorefrontSession), so a visitor without one costs nothing: no query runs. With a
 * session, the member check comes first (the same rule as the admin's door, EnsureTenantMember, and
 * the maintenance gate, on a session the admin would still let on: SignedInSession): a cookie with no one signed in behind it, or a member of another website,
 * reads nothing about the address, so whether the item exists never shows. The item is looked up
 * only inside the current website (BelongsToSite + RLS), one in the Trash counts as missing, and the
 * permission is the one the preview route asks (EntryPolicy::preview, which needs entries.view; the
 * catalog's `update` with catalog.manage on a site whose plan has the catalog). The redirect is the
 * member's own: `private, no-store`, never kept at the edge.
 */
final readonly class MemberPreview
{
    public function __construct(
        private SiteLocale $locale,
        private PlatformAccess $platform,
        private Entitlement $entitlement,
        private SignedInSession $session,
    ) {}

    /**
     * The preview of the item at ($locale, $path), the language and path the storefront resolved; a
     * path that opens with a language the site has but does not show yet is read in that language.
     * Null when there is no such item or the request is not a member's who may preview it.
     */
    public function forAddress(Request $request, string $locale, string $path): ?RedirectResponse
    {
        $user = $this->member($request);
        if ($user === null) {
            return null;
        }

        [$locale, $path] = $this->hiddenLanguage($locale, $path) ?? [$locale, $path];

        $route = SiteRoute::query()->where('locale', $locale)->where('path', $path)->first(['entry_id', 'product_id']);
        if ($route === null) {
            return null;
        }
        if ($route->entry_id !== null) {
            return $this->entry($user, $route->entry_id, $locale);
        }

        return $route->product_id !== null ? $this->product($user, $route->product_id, $locale) : null;
    }

    /** The preview of a product whose public address answered 404 in $locale (not published, or not in that language). */
    public function forProduct(Request $request, int $productId, string $locale): ?RedirectResponse
    {
        $user = $this->member($request);

        return $user === null ? null : $this->product($user, $productId, $locale);
    }

    /**
     * The signed-in member of this website (a role on it) or the platform's super admin behind the request's
     * session, while that session still holds by the admin's rules (SignedInSession: not signed out
     * from another device, not under an old password, not an ended support session, from an address
     * the website's admin lets in); null otherwise.
     */
    private function member(Request $request): ?User
    {
        if (! $request->hasSession()) {
            return null;
        }
        $user = $request->user();

        return $user instanceof User && $this->session->stillValid($request) && ($this->platform->isSuperAdmin($user) || $user->roles()->exists()) ? $user : null;
    }

    /**
     * [language, path] when $path, read in the main language, opens with a language the site has
     * switched on but not opened to visitors (the storefront reads such an address whole, in the main
     * language, and misses); null otherwise.
     *
     * @return array{0: string, 1: string}|null
     */
    private function hiddenLanguage(string $locale, string $path): ?array
    {
        if ($locale !== $this->locale->default()) {
            return null;
        }
        $segments = explode('/', ltrim($path, '/'));
        $first = $segments[0];
        if ($first === '' || $first === $locale || ! $this->locale->isEnabled($first) || $this->locale->isPublic($first)) {
            return null;
        }

        return [$first, '/'.implode('/', array_slice($segments, 1))];
    }

    private function entry(User $user, int $entryId, string $locale): ?RedirectResponse
    {
        $entry = Entry::query()->whereKey($entryId)->first();
        if ($entry === null || $entry->translationFor($locale) === null || ! Gate::forUser($user)->allows('preview', $entry)) {
            return null;
        }

        return $this->to(route('admin.entries.preview', ['ulid' => $entry->ulid, 'locale' => $locale], absolute: false));
    }

    private function product(User $user, int $productId, string $locale): ?RedirectResponse
    {
        if (! in_array('catalog', $this->entitlement->entitledModuleKeys(), true)) {
            return null;
        }
        $product = Product::query()->whereKey($productId)->first();
        if ($product === null || $product->translationFor($locale) === null || ! Gate::forUser($user)->allows('update', $product)) {
            return null;
        }

        return $this->to(route('admin.catalog.preview', ['ulid' => $product->ulid, 'locale' => $locale], absolute: false));
    }

    private function to(string $url): RedirectResponse
    {
        return redirect()->to($url, 302)->withHeaders(['Cache-Control' => StorefrontSession::PRIVATE]);
    }
}
