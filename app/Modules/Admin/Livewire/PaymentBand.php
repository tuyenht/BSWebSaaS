<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Support\Billing\PaymentBand as Words;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

/**
 * The band under the top bar of a website's admin that says how the payment of its plan stands
 * (FirstPayment::forPage(), worded by Support\Billing\PaymentBand). It has no public property: what it reads
 * is drawn and forgotten, never part of the snapshot a browser keeps. An order's own page says all of it, so
 * the band stays away there; a member who may not see orders reads no band on any order's page.
 */
final class PaymentBand extends Component
{
    /**
     * «Đã hiểu»: the order $mark stands for (paid, or run out) is put away for this member on this website. Only the mark
     * of the order told now is taken (a stale page changes nothing), and never in a support session, whose
     * account is the customer's.
     */
    public function seen(string $mark, FirstPayment $payment, CurrentSite $site, SupportSession $support): void
    {
        $support->forbid();
        $user = auth()->user();
        abort_unless($user instanceof User && Gate::allows('view', CustomerBilling::class), 403);

        $told = $payment->figures($user)['mark'];
        if ($told === null || ! hash_equals($told, $mark)) {
            return;
        }
        UserPreferences::set($user, Words::seenPath($site->id()), $told);
        UserPreferences::reload($user);
        $this->dispatch('payment-put-away');   // its button is gone: the focus goes to the page under it
    }

    public function render(FirstPayment $payment, CurrentSite $site): View
    {
        $user = auth()->user();
        $band = $user instanceof User && $site->hasId()
            ? Words::of($payment->forPage($user, Words::seen($user, $site->id())))
            : null;
        if ($band !== null && request()->routeIs('admin.billing.order')) {
            $code = request()->route('code');
            $band = $band['code'] === null || (is_string($code) && strcasecmp(trim($code), $band['code']) === 0) ? null : $band;
        }

        return view('admin::livewire.payment-band', ['band' => $band]);
    }
}
