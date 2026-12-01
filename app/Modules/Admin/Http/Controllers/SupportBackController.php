<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
use App\Modules\Admin\Support\Sites\SitePermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The console end of a support sign-in that did not go through (design 20, the start box): a website
 * refused the link or ended the session and sent the support desk's browser here with a code. The
 * browser lands on the website list; while the start it came from is still pending (StartDialog keeps
 * it 10 minutes in this session) and the code is one the box knows, the box opens again on that
 * website, with the reason kept and the code said. Anything else is the plain list.
 */
final readonly class SupportBackController
{
    public function __construct(private SitePermissions $permissions) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $code = $request->query('e');
        if (is_string($code) && in_array($code, StartDialog::BACK_CODES, true)
            && StartDialog::pending($request->session()) !== null
            && $this->permissions->canImpersonate($request->user())) {
            $request->session()->flash(StartDialog::BACK, $code);
        }

        return redirect()->route('platform.sites.index');
    }
}
