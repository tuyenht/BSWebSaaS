<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Media;

use Illuminate\Http\Client\RequestException;
use RuntimeException;
use Throwable;

/**
 * A picture source gave no access token for the code of a pick. It says the answer's status and OAuth's own
 * error code only: the fault it comes from is not kept, because the HTTP client puts the start of the
 * answer's body in its message and the whole answer beside it.
 */
final class PickCodeNotExchanged extends RuntimeException
{
    /** The error codes of a token request (RFC 6749, 5.2); another one is not repeated. */
    private const array KNOWN = ['invalid_request', 'invalid_client', 'invalid_grant', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope'];

    public static function from(Throwable $fault): self
    {
        if (! $fault instanceof RequestException) {
            return new self('The picture source could not be asked for an access token ('.class_basename($fault).').');
        }
        $body = $fault->response->json();
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        return new self('The picture source refused an access token (HTTP '.$fault->response->status()
            .', '.(is_string($error) && in_array($error, self::KNOWN, true) ? $error : 'unnamed error').').');
    }

    public static function withoutToken(): self
    {
        return new self('The picture source answered without an access token that lasts.');
    }
}
