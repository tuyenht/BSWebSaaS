<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Billing\Support\BankName;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\OrderStanding;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One order of the current website, at its own address by its code: how to pay it while it waits, or what
 * became of it, and its lines. Read-only, through CustomerBilling: another website's order is not found, as one
 * that does not exist. A member without `billing.manage` is told whom to ask and nothing about the order.
 *
 * Where to send money is shown only while a transfer sent now would pay the order (OrderStanding, the one the list
 * tells). While it is shown the page asks again by itself, so an account the money would not count at any more, or
 * one staff have confirmed the transfer to, does not stay on the screen.
 * A first plan's order and one of services, past their time to pay, are told until when a transfer already sent
 * still counts, without the account, and then, while staff still confirm such a transfer, that it is being
 * checked, in both with the day after which a new order is taken when none is now; a renewal paid late keeps the
 * account, as its reminder mail does; a plan change takes no money past its time to pay, so it is over at once.
 */
#[Layout('admin::layouts.app')]
final class BillingOrder extends Component
{
    #[Locked]
    public string $code = '';

    public function mount(string $code): void
    {
        $this->code = $code;
    }

    public function render(CustomerBilling $billing): View
    {
        $user = auth()->user();
        $found = null;
        $pay = null;
        if ($user instanceof User && Gate::allows('view', CustomerBilling::class)) {
            // first how to pay it, then where it stands: confirmed in between, it reads as paid
            $pay = $billing->payment($user, $this->code);
            $found = $billing->order($user, $this->code);
            abort_if($found === null, 404);
        }
        $title = $found === null ? Cast::string(__('admin.bl.title')) : Cast::string(__('admin.bl.order_title', ['code' => $found['order']['code']]));

        $view = view('admin::livewire.settings.billing-order', $found === null
            ? ['locked' => true]
            : ['locked' => false, 'order' => $found['order'], 'lines' => $found['lines'], 'rate' => self::rate($found['lines']), ...self::standing($found['order'], $pay)]);
        $view->title($title);

        return $view;
    }

    /**
     * What stands in the place of «Chuyển khoản» or above it, and the transfer when it is shown.
     *
     * @param  array{standing: OrderStanding, late_until: CarbonImmutable|null}  $order
     * @param  array{transfer: array{to: TransferInstructions, qr_text: string, qr_svg: string}|null}|null  $pay
     * @return array{standing: string, chip: 'open'|'paid'|'expired'|'cancelled', lateUntil: CarbonImmutable|null, ordering: bool, pays: bool, transfer: list<array{key: string, value: string, copy: string, mono: bool}>, qr: string|null}
     */
    private static function standing(array $order, ?array $pay): array
    {
        // no way to pay it: never asked for, whatever changed between the two reads
        $standing = $pay === null && $order['standing']->asksTransfer() ? OrderStanding::Expired : $order['standing'];
        $pays = $standing->asksTransfer();
        $transfer = $pays ? ($pay['transfer'] ?? null) : null;
        $to = $transfer['to'] ?? null;

        return [
            'standing' => $standing->value,
            'chip' => OrderText::state($standing),
            'lateUntil' => $order['late_until'],
            // a new order is spoken of only while customers may place one
            'ordering' => in_array($standing, [OrderStanding::Late, OrderStanding::Checking], true) && CheckoutSwitch::enabled(),
            'pays' => $pays,
            'transfer' => $to === null ? [] : [
                ['key' => 'bank', 'value' => BankName::of($to->bankBin) ?? $to->bankBin, 'copy' => BankName::of($to->bankBin) ?? $to->bankBin, 'mono' => false],
                ['key' => 'account', 'value' => trim(chunk_split($to->accountNumber, 4, ' ')), 'copy' => $to->accountNumber, 'mono' => true],
                ['key' => 'holder', 'value' => $to->accountName, 'copy' => $to->accountName, 'mono' => false],
                ['key' => 'amount', 'value' => OrderText::vnd($to->amountVnd), 'copy' => (string) $to->amountVnd, 'mono' => false],
                ['key' => 'content', 'value' => $to->content, 'copy' => $to->content, 'mono' => true],
            ],
            'qr' => $transfer === null ? null : 'data:image/svg+xml;base64,'.base64_encode($transfer['qr_svg']),
        ];
    }

    /**
     * The VAT rate of the order, from its lines; null when they do not all share one.
     *
     * @param  list<array{vat_rate_bp: int}>  $lines
     */
    private static function rate(array $lines): ?string
    {
        $rates = array_values(array_unique(array_column($lines, 'vat_rate_bp')));

        return count($rates) === 1 ? OrderText::rate($rates[0]) : null;
    }
}
