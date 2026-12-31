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

    /** @var array<array-key, mixed> the amounts in USD as they are typed, by the keys of */
    public array $prTyped = [];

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
        foreach ($this->prKinds as $kind) {
            $micro = $from['price'][AiPriceEditor::COLUMNS[$kind]] ?? 0;
            $this->prTyped[$kind] = $micro === 0 ? '' : AiMoney::typed($micro);
        }
        $this->prOpen = true;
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
            $amount = AiPriceEditor::amount($kind, is_scalar($typed) ? Cast::string($typed) : '');
            if (is_string($amount)) {
                $this->addError('prTyped.'.$kind, __('admin.aic.pr_wrong_'.$amount));
            } else {
                $amounts[$kind] = $amount;
            }
        }
        $begins = $prices->mayBegin($this->prFrom);
        $from = $begins && $this->getErrorBag()->isEmpty() ? $prices->add($user, $this->prUlid, $this->prFrom, $amounts) : null;
        if (! $begins || ($from === null && $this->getErrorBag()->isEmpty())) {
            $this->addError('prFrom', __('admin.aic.pr_wrong_from'));
        }
        if ($from === null) {
            return;
        }
        $name = $this->prName;
        $this->closePrice();
        $this->notify(__('admin.aic.pr_added', ['name' => $name, 'date' => app(SiteTime::class)->forDisplay($from)?->format('d/m/Y') ?? '']));
    }

    private function closePrice(): void
    {
        $this->reset('prOpen', 'prUlid', 'prName', 'prKinds', 'prHistory', 'prTyped', 'prFrom');
        $this->resetErrorBag();
    }
}
