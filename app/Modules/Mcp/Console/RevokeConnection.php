<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Console;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\StopConnection;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\MaskedEmail;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * Operator tool: see which applications are connected to a website, and stop them at once. Without a
 * connection or a person it only lists the open ones, the newest first.
 *
 *   mcp:revoke av1.baoson.net
 *   mcp:revoke av1.baoson.net 01JZZZZZZZZZZZZZZZZZZZZZZA
 *   mcp:revoke av1.baoson.net --user=nhan-vien@example.com
 */
final class RevokeConnection extends Command
{
    /** Open connections shown; how many more there are is said below them. */
    private const int LISTED = 50;

    #[\Override]
    protected $signature = 'mcp:revoke
        {site : Mã website hoặc tên miền}
        {connection? : Mã kết nối cần thu hồi}
        {--user= : Thu hồi mọi kết nối của người có e-mail này}
        {--force : Không hỏi lại}';

    #[\Override]
    protected $description = 'Xem và thu hồi các kết nối MCP (Claude Code) của một website';

    public function handle(SiteDirectory $sites, Tenancy $tenancy, StopConnection $stop): int
    {
        $given = Cast::string($this->argument('site'));
        $connection = Str::upper(trim(Cast::string($this->argument('connection'))));
        $email = Str::lower(trim(Cast::string($this->option('user'))));

        $site = $sites->named($given);
        if ($site === null) {
            return $this->refused("Không tìm thấy website «{$given}».");
        }
        if ($connection !== '' && $email !== '') {
            return $this->refused('Chọn một: mã kết nối, hoặc --user.');
        }

        return match (true) {
            $connection !== '' => $this->stopOne($site, $connection, $tenancy, $stop),
            $email !== '' => $this->stopAllOf($site, $email, $tenancy, $stop),
            default => $this->list($site, $tenancy),
        };
    }

    /** @param  array{id: int, name: string}  $site */
    private function list(array $site, Tenancy $tenancy): int
    {
        [$rows, $more] = $tenancy->enter($site['id'], function (): array {
            $open = $this->open();
            $grants = $open->clone()->orderByDesc('created_at')->orderByDesc('id')->limit(self::LISTED)->get();
            $people = User::query()->select(['id', 'name', 'email'])->findMany($grants->pluck('user_id')->unique())->keyBy('id');
            $rows = [];
            foreach ($grants as $grant) {
                $person = $people->get($grant->user_id);
                $rows[] = [
                    $grant->ulid,
                    $person === null ? '' : $person->name.' ('.MaskedEmail::of($person->email).')',
                    implode(', ', $grant->scopes),
                    $this->time($grant->created_at),
                    $this->time($grant->last_used_at),
                ];
            }

            return [$rows, $open->count() - count($rows)];
        });

        if ($rows === []) {
            $this->info("Website {$site['name']} không có kết nối nào đang mở.");

            return self::SUCCESS;
        }
        $this->table(['Mã kết nối', 'Người cho phép', 'Quyền', 'Cho phép lúc', 'Dùng gần nhất'], $rows);
        if ($more > 0) {
            $this->line("Còn {$more} kết nối đang mở nữa, được cho phép trước các kết nối trên.");
        }

        return self::SUCCESS;
    }

    /** @param  array{id: int, name: string}  $site */
    private function stopOne(array $site, string $connection, Tenancy $tenancy, StopConnection $stop): int
    {
        $grant = $tenancy->enter($site['id'], static fn (): ?McpGrant => McpGrant::query()->where('ulid', $connection)->first(['id', 'revoked_at']));
        if ($grant === null) {
            return $this->refused("Không tìm thấy kết nối này ở website {$site['name']}.");
        }
        if ($grant->revoked_at === null && ! $this->agreed("Thu hồi kết nối {$connection} của website {$site['name']}?")) {
            return self::FAILURE;
        }

        $stopped = $grant->revoked_at === null && $tenancy->enter($site['id'], static fn (): bool => $stop->handle($grant->id, null, StopReason::Command));
        $this->info($stopped ? "Đã thu hồi kết nối {$connection}. Mã truy cập mất hiệu lực ngay." : 'Kết nối này đã được thu hồi trước đó.');

        return self::SUCCESS;
    }

    /** @param  array{id: int, name: string}  $site */
    private function stopAllOf(array $site, string $email, Tenancy $tenancy, StopConnection $stop): int
    {
        $person = User::query()->select(['id'])->where('email', $email)->first();
        if ($person === null) {
            return $this->refused("Không có tài khoản nào dùng e-mail {$email}.");
        }

        $live = fn (): Builder => $this->open()->where('user_id', $person->id);
        $count = $tenancy->enter($site['id'], static fn (): int => $live()->count());
        if ($count === 0) {
            $this->info("{$email} không có kết nối nào đang mở ở website {$site['name']}.");

            return self::SUCCESS;
        }
        if (! $this->agreed("Thu hồi {$count} kết nối của {$email} ở website {$site['name']}?")) {
            return self::FAILURE;
        }

        $stopped = $tenancy->enter($site['id'], static fn (): int => $live()->orderBy('oauth_client_id')->get(['id'])
            ->filter(static fn (McpGrant $grant): bool => $stop->handle($grant->id, null, StopReason::Command))->count());
        $this->info("Đã thu hồi {$stopped} kết nối của {$email}. Mã truy cập mất hiệu lực ngay.");

        return self::SUCCESS;
    }

    /**
     * The website's open connections. A password change ends the application and leaves the website's own row
     * as it was, so both are asked.
     *
     * @return Builder<McpGrant>
     */
    private function open(): Builder
    {
        return McpGrant::query()->whereNull('revoked_at')
            ->whereIn('oauth_client_id', Passport::client()->newQuery()->select('id')->where('revoked', false));
    }

    private function agreed(string $question): bool
    {
        if ($this->option('force') === true || $this->confirm($question)) {
            return true;
        }
        $this->warn('Không có gì thay đổi.');

        return false;
    }

    private function refused(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }

    private function time(?Carbon $at): string
    {
        return app(SiteTime::class)->forDisplay($at)?->format('d/m/Y H:i') ?? 'chưa';
    }
}
