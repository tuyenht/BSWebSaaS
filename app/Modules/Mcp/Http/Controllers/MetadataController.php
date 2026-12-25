<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Http\Controllers;

use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\ResourceAddress;
use Illuminate\Http\JsonResponse;

/**
 * The two files an application reads to find out how to connect (RFC 9728 and RFC 8414). Neither asks the
 * database: the answer for a website that does not exist is the same as for one that does.
 */
final class MetadataController
{
    public function resource(string $ulid): JsonResponse
    {
        abort_unless(ResourceAddress::isUlid($ulid), 404);

        return $this->file([
            'resource' => ResourceAddress::of($ulid),
            'authorization_servers' => [ResourceAddress::server()],
            'scopes_supported' => McpGrant::SCOPES,
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function server(): JsonResponse
    {
        $server = ResourceAddress::server();

        return $this->file([
            'issuer' => $server,
            'authorization_endpoint' => $server.'/mcp/oauth/authorize',
            'token_endpoint' => $server.'/mcp/oauth/token',
            'registration_endpoint' => $server.'/mcp/oauth/register',
            'scopes_supported' => McpGrant::SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }

    /** @param  array<string, string|list<string>>  $content */
    private function file(array $content): JsonResponse
    {
        return new JsonResponse($content, options: JSON_UNESCAPED_SLASHES);
    }
}
