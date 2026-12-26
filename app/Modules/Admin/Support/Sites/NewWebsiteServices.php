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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * «Dịch vụ thêm» beside an order for a further website: what the price list offers, and the request for a
 * quote of those ticked. It is no part of the order: ticks change no price, and a request that cannot be
 * sent takes nothing back.
 *
 * One request per run: the run's reference is claimed in the cache before the mail is queued, and that claim
 * is what tells the order page that it was sent.
 *
 * @phpstan-import-type ServiceRow from PublicPriceList
 */
final readonly class NewWebsiteServices
{
    /** The audit code of a request (AuditCatalog). */
    public const string ACTION = 'settings.new_website.services_asked';

    /** Longer than a run is followed. */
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

    /** Whether the request of run $run was sent. */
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
     * Ask for a quote of $codes for the website named $website at $host, ordered by run $run. $before is what
     * this returned last on the same page: the same website and services asked again, by a new run, send
     * nothing. Returns what to pass next time, $before when nothing was sent.
     *
     * @param  list<string>  $codes
     */
    public function ask(User $asker, string $run, string $website, string $host, array $codes, string $before): string
    {
        if ($codes === []) {
            return $before;
        }
        try {
            $sorted = $codes;
            sort($sorted);
            $asked = hash('sha256', json_encode([$host, $sorted], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            // an earlier run of this page asked for exactly this
            if ($asked === $before) {
                Cache::add(self::key($run), true, now()->addHours(self::CLAIM_HOURS));

                return $before;
            }
            if (! Cache::add(self::key($run), true, now()->addHours(self::CLAIM_HOURS))) {
                return $before;
            }
            try {
                // in a savepoint: a read that fails here leaves the request's transaction usable
                $sentCodes = DB::transaction(fn (): array => $this->mail($asker, $website, $host, $codes));
            } catch (Throwable $e) {
                Cache::forget(self::key($run));

                throw $e;
            }
            if ($sentCodes === []) {
                Cache::forget(self::key($run));

                return $before;
            }
        } catch (Throwable $e) {
            // the class alone: a message may carry an address
            Log::warning('A request for a quote of services was not sent.', ['exception' => $e::class]);

            return $before;
        }
        Audit::record(self::ACTION, ['site_id' => app(CurrentSite::class)->id(), 'meta' => ['services' => $sentCodes]]);

        return $asked;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string> the codes asked for; none when none of $codes is offered now, and then nothing is sent
     */
    private function mail(User $asker, string $website, string $host, array $codes): array
    {
        // the names as the team that reads the mail has them
        $locale = ServiceQuoteRequestedNotification::language();
        $chosen = self::chosen(self::rows(NewWebsitePlans::priceList($locale)), $codes);
        if ($chosen === []) {
            return [];
        }
        Notification::route('mail', app(PlatformBrand::class)->helpMailbox())->notify(new ServiceQuoteRequestedNotification(
            Cast::string($asker->name),
            $asker->hasNoAddress() ? '' : $asker->email,
            $website,
            $host,
            array_values($chosen),
        ));

        return array_keys($chosen);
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

        return ($service['from'] ? Cast::string(__('price_page.from', ['price' => $money])) : $money)
            .Cast::string(__($service['recurrence'] === 'monthly' ? 'admin.nw.svc_monthly' : 'price_page.once'));
    }

    private static function key(string $run): string
    {
        return 'new-website-services:'.$run;
    }
}
