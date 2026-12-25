<?php

declare(strict_types=1);

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\BuyerSave;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Saves the invoice details a customer typed on a page of its website, outside that page's transaction
 * (BuyerSave queues it and is told how it ended). SaveBillingAccount::forCustomer() asks again who may.
 *
 * The details are personal data: the job is encrypted on the queue, an error is reported by its kind alone
 * (a database error names the values it refused), and nothing is thrown on, so no failed job keeps them. It is
 * tried once: the customer is waiting, and presses again.
 */
final class SaveCustomerBuyer implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public const int TIMEOUT = 20;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = true;

    /** Seconds the one-job-per-customer lock lasts at most (a lost job frees it). */
    public int $uniqueFor = BuyerSave::ANSWER_WITHIN;

    /** @param  array<string, mixed>  $buyer  as SaveBillingAccount takes it */
    public function __construct(
        public readonly string $save,
        /** The customer's ulid. */
        public readonly string $customer,
        /** The ulid of the website it was pressed on. */
        public readonly string $site,
        public readonly int $userId,
        /** When it was pressed (Unix seconds). */
        public readonly int $pressedAt,
        #[SensitiveParameter]
        public readonly array $buyer,
    ) {}

    public function uniqueId(): string
    {
        return $this->customer;
    }

    public function handle(SaveBillingAccount $accounts, BuyerSave $saves): void
    {
        // past this the page may stop waiting and say nothing was saved: so nothing is
        if (now()->getTimestamp() > $this->pressedAt + BuyerSave::START_WITHIN) {
            $saves->end($this, BuyerSave::FAILED);

            return;
        }

        $saves->end($this, $this->saved($accounts));
    }

    /** Killed for running too long, or never run. */
    public function failed(?Throwable $e): void
    {
        app(BuyerSave::class)->end($this, BuyerSave::FAILED);
    }

    private function saved(SaveBillingAccount $accounts): string
    {
        try {
            $user = User::query()->find($this->userId);
            if (! $user instanceof User) {
                return BuyerSave::NOT_ALLOWED;
            }
            $accounts->forCustomer($user, $this->site, $this->buyer);

            return BuyerSave::SAVED;
        } catch (BillingAccountRefused $e) {
            return $e->reason;
        } catch (ValidationException) {
            return BillingAccountRefused::INVALID;
        } catch (AuthorizationException|CheckoutRefused) {
            return BuyerSave::NOT_ALLOWED;
        } catch (Throwable $e) {
            report(new RuntimeException('A customer\'s invoice details could not be saved: '.$e::class.' (SQLSTATE '.(BillingRefusal::sqlState($e) ?? 'none').').'));

            return BuyerSave::FAILED;
        }
    }
}
