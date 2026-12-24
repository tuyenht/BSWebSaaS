<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http;

use App\Modules\Shared\Contracts\AuthenticatorNotice;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Cần bật ứng dụng xác thực trước»: how to turn the app on in another tab, while this one keeps the request.
 * Nothing of the request has been read yet, so the screen names no website, looks nothing up and stores
 * nothing; its buttons and languages carry the request exactly as the browser sent it.
 */
final readonly class AuthenticatorFirst implements AuthenticatorNotice
{
    /** Added to the request by «Tôi đã bật, tiếp tục», so the screen can answer that the app is still off. */
    private const string AGAIN = 'again=1';

    public function answer(Request $request): Response
    {
        $query = $request->server->getString('QUERY_STRING');
        $again = in_array(self::AGAIN, explode('&', $query), true);

        return response()->view('mcp::authenticator', [
            'site' => null,
            'query' => $query,
            'notYet' => $again,
            'continue' => '?'.($again ? $query : ltrim($query.'&'.self::AGAIN, '&')),
        ], 403);
    }
}
