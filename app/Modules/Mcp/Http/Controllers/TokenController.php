<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Controllers;

use App\Modules\Mcp\Actions\ExchangeToken;
use App\Modules\Mcp\Exceptions\OAuthRefusal;
use App\Modules\Mcp\Support\OAuthParameters;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** A code or a refresh token in, an access token out. Only a form body is read: never the address, which gets logged. */
final class TokenController
{
    public function __invoke(Request $request, ExchangeToken $exchange): HttpResponse
    {
        $given = $request->getContentTypeFormat() === 'form' ? OAuthParameters::parse($request->getContent()) : null;

        try {
            $answer = $exchange->handle($given ?? throw new OAuthRefusal('invalid_request', 'Send a form body (application/x-www-form-urlencoded) with each parameter once.'));
        } catch (OAuthRefusal $refused) {
            return $refused->response();
        }

        return new Response((string) $answer->getBody(), $answer->getStatusCode(), ['Content-Type' => 'application/json; charset=UTF-8']);
    }
}
