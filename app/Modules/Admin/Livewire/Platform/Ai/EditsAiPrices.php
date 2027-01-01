<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Support\Ai\Console\AiMoney;
use App\Modules\Admin\Support\Ai\Console\AiPriceEditor;
use App\Modules\Admin\Support\Ai\Console\AiPricesChanged;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Livewire\Attributes\Locked;

/**
 * The «Model» tab's «Giá vốn» dialog: a model's prices by date, and a new one (AiPriceEditor holds the rules). Every
 * method asks for platform.ai.manage again. Whoever may see costs but not manage has no «Model» tab
 * (AiConsoleAccess::tabs()), so the dialog has no state for reading only.
 *
 * @phpstan-import-type Row from AiPriceEditor
 */
trait EditsAiPrices
{
    public bool $prOpen = false;

    #[Locked]
    public string $prUlid = '';

    #[Locked]
    public string $prName = '';

    /** @var list<string> what the dialog asks for, keys of AiPriceEditor::COLUMNS */
    #[Locked]
    public array $prKinds = [];

    /** @var list<Row> read as the dialog opens, and again when another price was added since */
    #[Locked]
    public array $prHistory = [];

    /** How many prices the model had as they were read (AiPriceEditor::count()). */
    #[Locked]
    public int $prKnown = 0;

    /** @var array<array-key, mixed> the amounts in USD as they are typed, by the keys of AiPriceEditor::COLUMNS */
    public array $prTyped = [];

    /** @var array<string, string> what the dialog itself put in the fields: one that still holds it was not typed in */
    #[Locked]
    public array $prFilled = [];

    /** The day (YYYY-MM-DD) whose amounts took the place of others in the fields, '' while none did: the dialog says so. */
    #[Locked]
    public string $prRefilled = '';

    /** The day the new price begins, YYYY-MM-DD. */
    public string $prFrom = '';

    /** «Giá»: the amounts of the price to come, else of the one in force, to start from. */
    public function openPrice(string $ulid): void
    {
        $this->mayEditProviders();
        $prices = app(AiPriceEditor::class);
        $channel = $prices->find($ulid);
        $this->closePrice();
        $this->prUlid = $channel->ulid;
        $this->prName = $channel->model->display_name ?? '';
        $this->readPrices($channel);
        $this->fillPrices($this->priceToStartFrom());
        $this->prOpen = true;
    }

    /**
     * With the day chosen, the fields nobody typed in hold the amounts that count on it: a price for today must not
     * take over one that was planned for later.
     */
    public function updatedPrFrom(): void
    {
        $this->mayEditProviders();
        $prices = app(AiPriceEditor::class);
        if ($this->prUlid === '' || ! $prices->mayBegin($this->prFrom)) {
            return;
        }
        $this->resetErrorBag(); // another day may ask for other fields: what was wrong is told again as it is saved
        $before = $prices->before($prices->find($this->prUlid), $this->prFrom);
        if ($before !== null && ($this->fillPrices($before) || $this->prRefilled !== '')) {
            $this->prRefilled = $this->prFrom;
        }
    }

    /**
     * «Thêm giá mới»
     *
     * @param  array<array-key, mixed>|null  $seen  the amounts on the screen as the button was pressed. A day chosen
     *                                              just before may have changed them on the way here: nobody has read
     *                                              those yet, so they are not saved, and the dialog says so.
     */
    public function savePrice(?array $seen = null): void
    {
        $user = $this->mayEditProviders();
        abort_if($this->prUlid === '', 404);
        $this->resetErrorBag();
        if ($seen !== null && array_any($this->prKinds, fn (string $kind): bool => ($seen[$kind] ?? '') !== ($this->prTyped[$kind] ?? ''))) {
            $this->addError('prFrom', __('admin.aic.pr_wrong_seen'));

            return;
        }
        $prices = app(AiPriceEditor::class);
        $amounts = [];
        foreach ($this->prKinds as $kind) {
            $typed = $this->prTyped[$kind] ?? '';
            $amount = AiPriceEditor::amount($kind, is_scalar($typed) ? Cast::string($typed) : '', $prices->mayBeEmpty($kind, $this->prKinds, $this->prHistory, $this->prFrom));
            if (is_string($amount)) {
                $this->addError('prTyped.'.$kind, __('admin.aic.pr_wrong_'.$amount));
            } else {
                $amounts[$kind] = $amount;
            }
        }
        $begins = $prices->mayBegin($this->prFrom);
        $read = count($amounts) === count($this->prKinds);
        try {
            $from = $begins && $read ? $prices->add($user, $this->prUlid, $this->prFrom, $amounts, $this->prKnown) : null;
        } catch (AiPricesChanged) {
            $channel = $prices->find($this->prUlid);
            $this->readPrices($channel);
            $before = $prices->before($channel, $this->prFrom);
            // where none counts on that day, they start from the price to come, as in openPrice()
            $changed = $this->fillPrices($before ?? $this->priceToStartFrom());
            $this->prRefilled = $before !== null && ($changed || $this->prRefilled !== '') ? $this->prFrom : '';
            $this->addError('prFrom', __('admin.aic.pr_wrong_stale'));

            return;
        }
        if (! $begins || ($read && $from === null)) {
            $this->addError('prFrom', __('admin.aic.pr_wrong_from'));
        }
        if ($from === null) {
            return;
        }
        $name = $this->prName;
        // the nearest price to come after this one: it counts whole, with amounts of its own
        $next = $prices->nextAfter($this->prUlid, $from);
        $this->closePrice();
        $time = app(SiteTime::class);
        // it waits for a price that begins later today: the day alone would say it counts already
        $later = $from->isAfter(now()->addSeconds(5)) && $time->forDisplay($from)?->isSameDay($time->now()) === true;
        $words = ['name' => $name, 'date' => $time->forDisplay($from)?->format($later ? 'H:i d/m/Y' : 'd/m/Y') ?? ''];
        $this->notify($next === null ? __('admin.aic.pr_added', $words)
            : __('admin.aic.pr_added_until', [...$words, 'next' => $time->forDisplay($next)?->format('d/m/Y') ?? '']));
    }

    /** @return array<string, int> the amounts of the price to come, else of the one in force */
    private function priceToStartFrom(): array
    {
        $row = array_find($this->prHistory, static fn (array $row): bool => $row['state'] === 'next')
            ?? array_find($this->prHistory, static fn (array $row): bool => $row['state'] === 'now');

        return $row['price'] ?? [];
    }

    private function readPrices(AiModelChannel $channel): void
    {
        $prices = app(AiPriceEditor::class);
        $this->prKnown = $prices->count($channel); // first: one added while the rest is read is then found at the save
        $this->prHistory = $prices->history($channel);
        $this->prKinds = $prices->kinds($channel, $this->prHistory);
    }

    /**
     * Fills the fields nobody typed in. One that was typed in, or emptied, is left alone for good, also when the amount
     * of another day happens to be the same.
     *
     * @param  array<string, int>  $price  column => micro-USD
     * @return bool whether a field holds another amount now
     */
    private function fillPrices(array $price): bool
    {
        $changed = false;
        foreach ($this->prKinds as $kind) {
            $micro = $price[AiPriceEditor::COLUMNS[$kind]] ?? 0;
            $text = $micro === 0 ? '' : AiMoney::typed($micro);
            if (($this->prTyped[$kind] ?? '') === ($this->prFilled[$kind] ?? '')) {
                $changed = $changed || $text !== ($this->prFilled[$kind] ?? '');
                $this->prTyped[$kind] = $this->prFilled[$kind] = $text;
            }
        }

        return $changed;
    }

    private function closePrice(): void
    {
        $this->reset('prOpen', 'prUlid', 'prName', 'prKinds', 'prHistory', 'prKnown', 'prTyped', 'prFilled', 'prRefilled', 'prFrom');
        $this->resetErrorBag();
    }
}
