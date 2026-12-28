<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Livewire\Attributes\Locked;

/**
 * The customer list of a promotion on its form and on its page: the box that finds customers by name or by
 * their owner's email (as the console's customer list does, a few at a time) and the pages of the list. The
 * component using it has checked the member first.
 */
trait PicksPromotionCustomers
{
    /** How many customers the search shows at most. */
    private const int SHOWN = 8;

    /** Matches are read this many at a time, past those that cannot be added, in this many reads at most. */
    private const int BATCH = 50;

    private const int READS = 5;

    public string $customerSearch = '';

    /** @var list<string> the cursor of each page of the list passed so far */
    #[Locked]
    public array $listTrail = [];

    #[Locked]
    public ?string $listNext = null;

    /** The next page of the list. */
    public function nextCustomers(): void
    {
        $this->operator();
        if ($this->listNext !== null) {
            $this->listTrail[] = $this->listNext;
        }
    }

    public function previousCustomers(): void
    {
        $this->operator();
        array_pop($this->listTrail);
    }

    /**
     * The customers the search finds, without those of $ulid's list (but with those in $back, about to be taken off
     * it) and those in $but: at most eight, their name and email only. `more`: others match, or may, past the ones
     * shown, so a longer search is needed to see them.
     *
     * @param  list<string>  $but
     * @param  list<string>  $back
     * @return array{rows: array<string, array{name: string, email: string}>, more: bool} the rows by ulid
     */
    protected function foundCustomers(User $actor, ?string $ulid, array $but = [], array $back = []): array
    {
        $rows = [];
        $after = '';
        for ($read = 0; $read < self::READS; $read++) {
            $page = app(CustomerDirectory::class)->matches(mb_substr($this->customerSearch, 0, 100), self::BATCH, $after);
            $found = [];
            foreach ($page['rows'] as $tenant) {
                $found[$tenant->ulid] = ['name' => $tenant->name, 'email' => Cast::string($tenant->getAttribute('owner_email'))];
            }
            $listed = $ulid === null ? [] : app(PromotionDesk::class)->listed($actor, $ulid, array_keys($found));
            $rows += array_diff_key($found, array_flip([...array_diff($listed, $back), ...$but]));
            $after = $page['older'] ?? '';
            if ($after === '' || count($rows) > self::SHOWN) {
                break;
            }
        }

        return ['rows' => array_slice($rows, 0, self::SHOWN, true), 'more' => $after !== '' || count($rows) > self::SHOWN];
    }

    /** The signed-in member, when they manage billing; anyone else is refused. */
    abstract private function operator(): User;
}
