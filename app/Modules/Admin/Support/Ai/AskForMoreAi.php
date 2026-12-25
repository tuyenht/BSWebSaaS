<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Billing\Actions\RequestAiTopup;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\AiTopupRequests;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * «Liên hệ để mua thêm» as a screen calls it, for the current website: asks for the right to open «Gói & mức
 * dùng», reads what the customer has left on the server and hands both to Billing. The figure is never taken
 * from the page; a meter that cannot be read is reported and the request goes without it.
 *
 * @phpstan-import-type OwnAiTopup from AiTopupRequests
 */
final readonly class AskForMoreAi
{
    public function __construct(private RequestAiTopup $request, private AiBookMeter $meter) {}

    /**
     * `sent` is false when a request of this kind was open already: `request` is then that one.
     *
     * @return array{sent: bool, request: OwnAiTopup}
     *
     * @throws AuthorizationException
     */
    public function ask(User $asker, AiTopupKind $kind, ?string $message = null): array
    {
        Gate::forUser($asker)->authorize(RequestAiTopup::PERMISSION);

        return $this->request->handle($asker, $kind, $message, $this->left($kind));
    }

    private function left(AiTopupKind $kind): ?int
    {
        try {
            // a savepoint: a read that fails must not end the website's transaction
            return DB::transaction(fn (): int => $this->meter->pool($kind->value)['left']);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
