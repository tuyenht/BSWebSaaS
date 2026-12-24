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
     * it) and those in $but: at most eight, their name and email only.
     *
     * @param  list<string>  $but
     * @param  list<string>  $back
     * @return array<string, array{name: string, email: string}> by ulid
     */
    protected function foundCustomers(User $actor, ?string $ulid, array $but = [], array $back = []): array
    {
        $found = [];
        foreach (app(CustomerDirectory::class)->matches(mb_substr($this->customerSearch, 0, 100), 8)['rows'] as $tenant) {
            $found[$tenant->ulid] = ['name' => $tenant->name, 'email' => Cast::string($tenant->getAttribute('owner_email'))];
        }
        $listed = $ulid === null ? [] : app(PromotionDesk::class)->listed($actor, $ulid, array_keys($found));

        return array_diff_key($found, array_flip([...array_diff($listed, $back), ...$but]));
    }

    /** The signed-in member, when they manage billing; anyone else is refused. */
    abstract private function operator(): User;
}
