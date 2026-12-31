<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Support\Ai\Console\AiMoney;
use App\Modules\Admin\Support\Ai\Console\AiPriceEditor;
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

    /** @var list<Row> read as the dialog opens */
    #[Locked]
    public array $prHistory = [];

    /** @var array<array-key, mixed> the amounts in USD as they are typed, by the keys of AiPriceEditor::COLUMNS */
    public array $prTyped = [];

    /** @var array<string, string> what the dialog itself put in the fields: one that still holds it was not typed in */
    #[Locked]
    public array $prFilled = [];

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
        $this->prHistory = $prices->history($channel);
        $this->prKinds = $prices->kinds($channel, $this->prHistory);
        $from = array_find($this->prHistory, static fn (array $row): bool => $row['state'] === 'next')
            ?? array_find($this->prHistory, static fn (array $row): bool => $row['state'] === 'now');
        $this->fillPrices($from['price'] ?? []);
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
        $before = $prices->before($prices->find($this->prUlid), $this->prFrom);
        if ($before !== null) {
            $this->fillPrices($before);
        }
    }

    /** «Thêm giá mới» */
    public function savePrice(): void
    {
        $user = $this->mayEditProviders();
        abort_if($this->prUlid === '', 404);
        $this->resetErrorBag();
        $prices = app(AiPriceEditor::class);
        $amounts = [];
        foreach ($this->prKinds as $kind) {
            $typed = $this->prTyped[$kind] ?? '';
            $amount = AiPriceEditor::amount($kind, is_scalar($typed) ? Cast::string($typed) : '', $prices->mayBeEmpty($kind, $this->prKinds, $this->prHistory));
            if (is_string($amount)) {
                $this->addError('prTyped.'.$kind, __('admin.aic.pr_wrong_'.$amount));
            } else {
                $amounts[$kind] = $amount;
            }
        }
        $begins = $prices->mayBegin($this->prFrom);
        $read = count($amounts) === count($this->prKinds);
        $from = $begins && $read ? $prices->add($user, $this->prUlid, $this->prFrom, $amounts) : null;
        if (! $begins || ($read && $from === null)) {
            $this->addError('prFrom', __('admin.aic.pr_wrong_from'));
        }
        if ($from === null) {
            return;
        }
        $name = $this->prName;
        $this->closePrice();
        $time = app(SiteTime::class);
        // it waits for a price that begins later today: the day alone would say it counts already
        $later = $from->isAfter(now()->addSeconds(5)) && $time->forDisplay($from)?->isSameDay($time->now()) === true;
        $this->notify(__('admin.aic.pr_added', ['name' => $name, 'date' => $time->forDisplay($from)?->format($later ? 'H:i d/m/Y' : 'd/m/Y') ?? '']));
    }

    /** @param  array<string, int>  $price  column => micro-USD */
    private function fillPrices(array $price): void
    {
        foreach ($this->prKinds as $kind) {
            $micro = $price[AiPriceEditor::COLUMNS[$kind]] ?? 0;
            $text = $micro === 0 ? '' : AiMoney::typed($micro);
            if (($this->prTyped[$kind] ?? '') === ($this->prFilled[$kind] ?? '')) {
                $this->prTyped[$kind] = $text;
            }
            $this->prFilled[$kind] = $text;
        }
    }

    private function closePrice(): void
    {
        $this->reset('prOpen', 'prUlid', 'prName', 'prKinds', 'prHistory', 'prTyped', 'prFilled', 'prFrom');
        $this->resetErrorBag();
    }
}
