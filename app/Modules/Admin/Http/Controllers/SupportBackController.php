<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
use App\Modules\Admin\Support\Sites\SitePermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The console end of a support sign-in that did not go through (design 20, the start box): a website
 * refused the link or ended the session and sent the support desk's browser here with a code and
 * its own ulid. The browser lands on the website list; while the start it came from is still pending
 * (StartDialog keeps it 10 minutes in this session), is for that same website, and the code is one
 * the box knows, the box opens again on that website, with the reason kept and the code said.
 * Anything else is the plain list; an ended session it does not reopen says so in the frame's notice.
 */
final readonly class SupportBackController
{
    public function __construct(private SitePermissions $permissions) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $code = $request->query('e');
        $site = $request->query('s');
        $pending = StartDialog::pending($request->session());
        if (is_string($code) && in_array($code, StartDialog::BACK_CODES, true)
            && $pending !== null && is_string($site) && $site === $pending['site']
            && $this->permissions->canImpersonate($request->user())) {
            $request->session()->flash(StartDialog::BACK, $code);
        } elseif ($code === 'ended' && $this->permissions->canImpersonate($request->user())) {
            $request->session()->flash('admin.notice', __('admin.support.ended'));
        }

        return redirect()->route('platform.sites.index');
    }
}
