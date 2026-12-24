<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Locales;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The language switcher of both planes' top bars: the session's language (applied by SetLocale), kept
 * to the codes that have a lang/{code}.json file.
 *
 * A signed-in member's pick is saved as theirs too, so a mail written later by a worker reads in the
 * language they chose. This is a plain GET address, which another website can make a browser open, so
 * the account is written only for the admin's own wire:navigate link: its X-Livewire-Navigate header
 * cannot be sent from another website, nor by an image or a typed address. During a support session
 * the account belongs to the customer: only the session changes.
 */
final class LocaleSwitchController
{
    public function __invoke(Request $request, SupportSession $support): RedirectResponse
    {
        $code = $request->query('set');

        if (is_string($code) && in_array($code, Locales::codes(), true)) {
            $request->session()->put('locale', $code);

            $member = Auth::user();
            if ($member instanceof User && $request->headers->has('X-Livewire-Navigate') && ! $support->active()
                && ($member->preferences['locale'] ?? null) !== $code) {
                UserPreferences::set($member, ['locale'], $code);
            }
        }

        return back(fallback: AdminPlane::route('login'));
    }
}
