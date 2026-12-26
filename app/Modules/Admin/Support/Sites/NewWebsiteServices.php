<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Notifications\ServiceQuoteRequestedNotification;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * «Dịch vụ thêm» beside an order for a further website: what the price list offers, and the request for a
 * quote of those ticked. It is no part of the order: ticks change no price, and a request that cannot be
 * sent takes nothing back.
 *
 * It leaves once the press is saved, so a press that is undone asks for nothing. The same services for the same
 * website are asked for once in CLAIM_HOURS, whatever the run; a run is marked once its request is on its way,
 * and that mark is what the order page speaks from.
 *
 * @phpstan-import-type ServiceRow from PublicPriceList
 */
final readonly class NewWebsiteServices
{
    /** The audit code of a request (AuditCatalog). */
    public const string ACTION = 'settings.new_website.services_asked';

    /** How long the same is not asked for again; longer than a run is followed. */
    private const int CLAIM_HOURS = 48;

    /**
     * The services of $list as the page shows them.
     *
     * @return list<array{code: string, name: string, price: string, note: string}>
     */
    public static function rows(PublicPriceList $list): array
    {
        return array_map(static fn (array $service): array => [
            'code' => $service['code'], 'name' => $service['name'], 'price' => self::price($service), 'note' => $service['fit'] ?? '',
        ], $list->services);
    }

    /**
     * The names of the services among $codes that $rows offer, by code, in the price list's order.
     *
     * @param  list<array{code: string, name: string, ...}>  $rows
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    public static function chosen(array $rows, array $codes): array
    {
        return array_column(array_filter($rows, static fn (array $row): bool => in_array($row['code'], $codes, true)), 'name', 'code');
    }

    /** Whether what was ticked with run $run was asked for. */
    public static function sent(string $run): bool
    {
        try {
            return Cache::has(self::key($run));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Ask for a quote of $codes for the website named $website at $host, ordered by run $run. Never throws: the
     * order stands whatever comes of this.
     *
     * @param  list<string>  $codes  those the price list does not offer now are left out
     */
    public function ask(User $asker, string $run, string $website, string $host, array $codes): void
    {
        if ($codes === []) {
            return;
        }
        try {
            // the names as the team that reads the mail has them; in a savepoint: a read that fails here leaves
            // the request's transaction usable
            $chosen = DB::transaction(static fn (): array => self::chosen(self::rows(NewWebsitePlans::priceList(ServiceQuoteRequestedNotification::language())), $codes));
            if ($chosen === []) {
                return;
            }
            $site = Cast::int(app(CurrentSite::class)->id());
            $mail = new ServiceQuoteRequestedNotification(Cast::string($asker->name), $asker->hasNoAddress() ? '' : $asker->email, $website, $host, array_values($chosen));
        } catch (Throwable $e) {
            self::unsent($e);

            return;
        }
        DB::afterCommit(static fn () => self::send($site, $run, $host, array_keys($chosen), $mail));
    }

    /** @param  list<string>  $codes */
    private static function send(int $site, string $run, string $host, array $codes, ServiceQuoteRequestedNotification $mail): void
    {
        try {
            $sorted = $codes;
            sort($sorted);
            $claim = self::key(hash('sha256', $site.'|'.$host.'|'.implode(',', $sorted)));
            $until = now()->addHours(self::CLAIM_HOURS);
            if (Cache::add($claim, true, $until)) {
                $sent = false;
                try {
                    $sent = RateLimiter::attempt('new-website-services:'.$site, Cast::int(config('support.help_requests_per_hour'), 3), static function () use ($mail): bool {
                        Notification::route('mail', app(PlatformBrand::class)->helpMailbox())->notify($mail);

                        return true;
                    }, 3600) === true;
                } finally {
                    if (! $sent) {
                        Cache::forget($claim);
                    }
                }
                if (! $sent) {
                    return;
                }
                rescue(static fn () => app(Tenancy::class)->enter($site, static fn () => Audit::record(self::ACTION, ['site_id' => $site, 'meta' => ['services' => $codes]])));
            }
            Cache::put(self::key($run), true, $until);
        } catch (Throwable $e) {
            self::unsent($e);
        }
    }

    /** The class alone: a message may carry an address. */
    private static function unsent(Throwable $e): void
    {
        Log::warning('A request for a quote of services was not sent.', ['exception' => $e::class]);
    }

    /**
     * The price as the price list says it, with how often it is paid.
     *
     * @param  ServiceRow  $service
     */
    private static function price(array $service): string
    {
        if ($service['state'] === 'soon') {
            return Cast::string(__('price_page.soon'));
        }
        if ($service['price'] === null) {
            return Cast::string(__('price_page.by_quote'));
        }
        $money = OrderText::vnd($service['price']);

        $said = $service['from'] ? Cast::string(__('price_page.from', ['price' => $money])) : $money;

        return match (true) {
            $service['recurrence'] !== 'monthly' => $said.Cast::string(__('price_page.once')),
            // a price by the piece, not a fee per month: the price list does not say it is monthly either
            $service['from'] => $said,
            default => $said.Cast::string(__('admin.nw.svc_monthly')),
        };
    }

    private static function key(string $of): string
    {
        return 'new-website-services:'.$of;
    }
}
