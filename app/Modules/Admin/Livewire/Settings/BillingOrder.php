<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Billing\Support\BankName;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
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
 * Where to send money is shown only while a transfer sent now would pay the order (CustomerBilling::payment()).
 * A first plan's order past its time to pay is told until when a transfer already sent still counts, without
 * the account; a renewal or a service paid late keeps it, as its reminder mail does; a plan change takes no
 * money past its time to pay, so it is over at once.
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
        if ($user instanceof User && Gate::allows('view', CustomerBilling::class)) {
            $found = $billing->order($user, $this->code);
            abort_if($found === null, 404);
        }
        $title = $found === null ? Cast::string(__('admin.bl.title')) : Cast::string(__('admin.bl.order_title', ['code' => $found['order']['code']]));

        $view = view('admin::livewire.settings.billing-order', $found === null || ! $user instanceof User
            ? ['locked' => true]
            : ['locked' => false, 'order' => $found['order'], 'lines' => $found['lines'], 'rate' => self::rate($found['lines']), ...self::standing($found['order'], $billing->payment($user, $this->code))]);
        $view->title($title);

        return $view;
    }

    /**
     * What stands in the place of «Chuyển khoản» or above it, and the transfer when it is shown.
     *
     * @param  array{code: string, status: string, amount_vnd: int, expires_at: CarbonImmutable, received_vnd: int|null, overpaid_vnd: int|null}  $order
     * @param  array{amount_vnd: int, expires_at: CarbonImmutable, late: bool, late_until: CarbonImmutable|null, transfer: array{to: TransferInstructions, qr_text: string, qr_svg: string}|null}|null  $pay
     * @return array{standing: 'waiting'|'today'|'late'|'late_open'|'paid'|'overpaid'|'expired'|'cancelled', chip: 'open'|'paid'|'expired'|'cancelled', lateUntil: CarbonImmutable|null, pays: bool, transfer: list<array{key: string, value: string, copy: string, mono: bool}>, qr: string|null}
     */
    private static function standing(array $order, ?array $pay): array
    {
        $now = CarbonImmutable::now();
        $lateUntil = $pay['late_until'] ?? null;
        $standing = match (true) {
            $order['status'] === 'paid' => ($order['overpaid_vnd'] ?? 0) > 0 ? 'overpaid' : 'paid',
            $order['status'] === 'cancelled' => 'cancelled',
            $pay === null, $pay['late'] && $lateUntil !== null && $lateUntil->lessThanOrEqualTo($now) => 'expired',
            $pay['late'] => $lateUntil === null ? 'late_open' : 'late',
            $pay['expires_at']->setTimezone(SiteTime::DEFAULT_ZONE)->toDateString() === $now->setTimezone(SiteTime::DEFAULT_ZONE)->toDateString() => 'today',
            default => 'waiting',
        };
        $pays = in_array($standing, ['waiting', 'today', 'late_open'], true);
        $transfer = $pays ? ($pay['transfer'] ?? null) : null;
        $to = $transfer['to'] ?? null;

        return [
            'standing' => $standing,
            'chip' => match ($standing) {
                'waiting', 'today' => 'open',
                'paid', 'overpaid' => 'paid',
                'cancelled' => 'cancelled',
                default => 'expired',
            },
            'lateUntil' => $lateUntil,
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
