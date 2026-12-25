<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Events\AiTopupRequested;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\AiTopupRequests;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

/**
 * «Liên hệ để mua thêm»: a member asks the platform for more AI words or images for the CURRENT website.
 * Allowed to the website's own people who may open «Gói & mức dùng» there (settings.manage). Never in a support
 * session, nor to platform staff without a role on the website, whom the gate may let through (a super admin
 * passes every one): nobody asks in a customer's name.
 *
 * One request per website and kind is open at a time: asking again while it is open gives that one back,
 * writes nothing and tells nobody. Two presses at once are settled by the partial UNIQUE index: the insert
 * runs behind a savepoint, waits for the other transaction, then reads what it left.
 *
 * The request and its line in the log are one transaction; the staff are told once it is committed
 * (AiTopupRequested).
 *
 * @phpstan-import-type OwnAiTopup from AiTopupRequests
 */
final readonly class RequestAiTopup
{
    /** What «Gói & mức dùng» asks for. */
    public const string PERMISSION = 'settings.manage';

    /** The audit code (AuditCatalog). */
    public const string AUDIT = 'settings.ai_topup.requested';

    public const int MESSAGE_MAX = 500;

    /** Without 0/O and 1/I/L, which are read one for the other. */
    public const string CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const int CODE_LENGTH = 6;

    /** How often the insert is tried: a code drawn twice, or an open request closed the moment it was met. */
    private const int ATTEMPTS = 5;

    public function __construct(
        private CurrentSite $site,
        private AiTopupRequests $requests,
        private SupportSession $support,
        private PermissionRegistrar $registrar,
        private MembershipLock $lock,
    ) {}

    /**
     * $left: the words or images the customer still has, read by the server; null when they could not be read.
     * `sent` is false when the request given back was open already.
     *
     * @return array{sent: bool, request: OwnAiTopup}
     *
     * @throws AuthorizationException
     */
    public function handle(User $asker, AiTopupKind $kind, ?string $message, ?int $left): array
    {
        $this->support->forbid();
        // roles are read for the permission team, which must be this website
        if ($this->registrar->getPermissionsTeamId() !== $this->site->id()) {
            throw new AuthorizationException;
        }
        if ($this->lock->outsideStaff($asker, $this->site->id())) {
            throw new AuthorizationException;
        }
        Gate::forUser($asker)->authorize(self::PERMISSION);
        $message = self::message($message);
        $left = $left === null ? null : max(0, $left);

        return DB::transaction(function () use ($asker, $kind, $message, $left): array {
            for ($attempt = 1; ; $attempt++) {
                $open = $this->requests->open($kind);
                if ($open !== null) {
                    return ['sent' => false, 'request' => $open];
                }
                $code = self::code();
                try {
                    // a savepoint: what the index refuses is not the end of the caller's transaction
                    $ulid = DB::transaction(fn (): string => $this->insert($asker, $kind, $message, $left, $code));
                    break;
                } catch (QueryException $e) {
                    if ($attempt >= self::ATTEMPTS || ! in_array(BillingRefusal::constraint($e), ['ai_topup_requests_one_open', 'ai_topup_requests_code_unique'], true)) {
                        throw $e;
                    }
                }
            }

            Audit::recordOrFail(self::AUDIT, [
                'site_id' => $this->site->id(),
                'actor_id' => Cast::int($asker->getKey()),
                'actor_label' => $asker->email,
                'meta' => ['request' => $ulid, 'code' => $code, 'kind' => $kind->value],
            ]);
            $customer = Cast::string(DB::table('tenants')->where('id', DB::table('sites')->select('tenant_id')->where('id', $this->site->id()))->value('name'));
            DB::afterCommit(static fn () => event(new AiTopupRequested($ulid, $code, $kind, $customer)));

            return ['sent' => true, 'request' => $this->requests->open($kind) ?? throw new LogicException('A request just written is open.')];
        });
    }

    /** @return string the ulid */
    private function insert(User $asker, AiTopupKind $kind, ?string $message, ?int $left, string $code): string
    {
        $ulid = (string) Str::ulid();
        // the customer is the website's own, read from the website's row
        $written = DB::affectingStatement(<<<'SQL'
            insert into ai_topup_requests (ulid, code, site_id, tenant_id, requested_by, kind, message, left_when_sent)
            select ?, ?, s.id, s.tenant_id, ?, ?, ?, ? from sites s where s.id = ?
            SQL, [$ulid, $code, Cast::int($asker->getKey()), $kind->value, $message, $left, $this->site->id()]);
        if ($written !== 1) {
            throw new LogicException('The website in context has a row.');
        }

        return $ulid;
    }

    /** The message as it is kept: no control characters but line ends, none that turns the
     * reading direction round, trimmed, at most MESSAGE_MAX characters; null for none. */
    private static function message(?string $message): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($message ?? ''));
        $text = (string) preg_replace('/(?!\n)[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', $text);
        $text = Str::trim(mb_substr(Str::trim($text), 0, self::MESSAGE_MAX));

        return $text === '' ? null : $text;
    }

    /** Random, so that a code tells nobody how many requests there are. */
    private static function code(): string
    {
        $code = 'MT-';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return $code;
    }
}
