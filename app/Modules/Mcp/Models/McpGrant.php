<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * An outside application (a Claude MCP client) one of the platform's staff let work in this website, and what it may do. The
 * ulid is its public reference; the bigint id never leaves the server. An application belongs to one website
 * for good, and the database lets the app change only scopes, code_traded_at, last_used_at, revoked_at and
 * revoked_by_id and never delete a row; once revoked_at is set the row no longer changes (save() then writes 0
 * rows without an error). No updated_at: the four times say what happened. site_id → RLS.
 *
 * Only who, which application and what it may do can be mass-assigned; use and revocation are set by name.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int $user_id who allowed it; the application acts as this person
 * @property string $oauth_client_id the application (oauth_clients, a uuid)
 * @property list<string> $scopes one or more of SCOPES, in that order
 * @property Carbon|null $created_at
 * @property Carbon|null $code_traded_at when the last consent's code became tokens: those in use were given out from then on
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by_id
 */
final class McpGrant extends Model
{
    use BelongsToSite;
    use HasUlidColumn;

    public const UPDATED_AT = null;

    /** What an application may be allowed to do: read, import drafts and files, write redirects. */
    public const array SCOPES = ['mcp:read', 'mcp:import', 'mcp:redirects'];

    #[\Override]
    protected $table = 'mcp_grants';

    #[\Override]
    protected $fillable = ['user_id', 'oauth_client_id', 'scopes'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'code_traded_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'revoked_by_id' => 'integer',
        ];
    }

    /**
     * The column is a Postgres varchar[]. Written each scope once and in SCOPES order; a word outside the
     * list is refused here, before it could be read as part of the array's own syntax.
     *
     * @return Attribute<list<string>, list<string>>
     */
    protected function scopes(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): array {
                $inner = trim(Cast::string($value), '{}');

                return $inner === '' ? [] : array_map(static fn (string $scope): string => trim($scope, '"'), explode(',', $inner));
            },
            set: static function (mixed $value): string {
                $scopes = Cast::strings($value);
                $unknown = array_diff($scopes, self::SCOPES);
                if ($unknown !== []) {
                    throw new InvalidArgumentException('Unknown MCP scope: '.implode(', ', $unknown));
                }

                return '{'.implode(',', array_intersect(self::SCOPES, $scopes)).'}';
            },
        );
    }
}
