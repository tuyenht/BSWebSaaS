<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Enums\StopScreen;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\OAuth\LoopbackRedirect;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\AdminAddressRule;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

/**
 * Whether this person may let this application work in this website now. Asked when the screen is drawn and
 * again when they choose, both times inside the website's own context: the person must be platform staff and
 * hold a role on the website itself (a super admin too), and an application belongs to one website and one
 * person for good. A website that limits where its admin may be opened from is connected to only from there.
 */
final readonly class ConsentRules
{
    /** What a website may be for an application to be connected to it, and to call it. */
    public const array OPEN = ['provisioning', 'active', 'paused'];

    public function __construct(private SiteDirectory $sites, private PlatformAccess $platform, private AdminAddressRule $addresses) {}

    /** @param  bool  $lock  holds the application's row until the transaction ends, against a stop or a second choice */
    public function refusal(ConsentRequest $asked, int $siteId, User $user, Request $request, bool $lock = false): ?StopScreen
    {
        $application = $this->application($asked, $lock);
        $site = $this->sites->connectable($asked->websiteUlid);
        // the website before the application: a closed one answers as one that does not exist, whoever asks
        if ($site === null || $site['id'] !== $siteId || ! in_array($site['status'], self::OPEN, true)) {
            return StopScreen::Closed;
        }
        if ($application === null) {
            return StopScreen::Expired;
        }

        if (! $this->platform->isOperator($user) || ! $user->roles()->exists()) {
            return StopScreen::NotMember;
        }
        if (! $this->addresses->admits($request)) {
            return StopScreen::OutsideNetwork;
        }

        $grant = McpGrant::query()->where('oauth_client_id', $application->id)->first(['user_id', 'revoked_at']);
        if ($grant === null) {
            return $this->usedElsewhere($application) ? StopScreen::OtherWebsite : null;
        }

        return $grant->revoked_at === null && $grant->user_id === $user->id ? null : StopScreen::Expired;
    }

    /** The application, unless it was stopped or never registered the address it wants the answer at. */
    private function application(ConsentRequest $asked, bool $lock): ?Client
    {
        $application = Passport::client()->newQuery()->whereKey($asked->clientId)->where('revoked', false)
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->first();

        return $application !== null && LoopbackRedirect::isOneOf($asked->redirectUri, $application->redirect_uris) ? $application : null;
    }

    /** It was given a code or a token before, and this website holds no connection of it. */
    private function usedElsewhere(Client $application): bool
    {
        return Passport::token()->newQuery()->where('client_id', $application->id)->exists()
            || Passport::authCode()->newQuery()->where('client_id', $application->id)->exists();
    }
}
