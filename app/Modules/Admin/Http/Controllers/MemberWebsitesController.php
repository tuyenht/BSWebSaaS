<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\DisplayName;
use App\Modules\Admin\Support\Sites\MemberWebsites;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The rows of the website switcher, asked for when its panel opens: the signed-in person's own websites and no
 * other. A row carries the address of that website's admin and nothing that signs anyone in: who is not signed in
 * there meets its own sign-in page. A support session acts as the member on one website only, so it has none.
 */
final class MemberWebsitesController
{
    public function __invoke(Request $request, CurrentSite $site, SupportSession $support, PaidWebsiteStarter $starter): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ! $support->active(), 403);

        return response()->json([
            'sites' => array_map(static fn (array $row): array => [
                'name' => $row['name'],
                'domain' => $row['domain'],
                'role' => $row['role'],
                'mark' => DisplayName::initials($row['name']),
                'tone' => $row['tone'],
                'current' => $row['current'],
                'url' => $row['current'] ? route('admin.dashboard') : 'https://'.$row['domain'].route('admin.dashboard', [], false),
            ], MemberWebsites::rows($user, $site->id(), $request->getHost())),
            // the last row leads to «Tạo website mới» only for who may order one now
            'create' => $starter->orderRefusal($user) === null ? route('admin.websites.new') : null,
        ])->header('Cache-Control', 'no-store, private');
    }
}
