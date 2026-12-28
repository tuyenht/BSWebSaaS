<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Controllers;

use App\Modules\Mcp\Actions\RegisterApplication;
use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\Models\McpGrant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An application registers itself: its metadata in, a client id out. */
final class RegisterController
{
    public function __invoke(Request $request, RegisterApplication $register): JsonResponse
    {
        try {
            $client = $register->handle($request->json()->all());
        } catch (OAuthRefusal $refused) {
            return $refused->response();
        }

        return new JsonResponse([
            'client_id' => $client->id,
            'client_id_issued_at' => now()->getTimestamp(),
            'client_name' => RegisterApplication::NAME,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', McpGrant::SCOPES),
        ], 201, options: JSON_UNESCAPED_SLASHES);
    }
}
