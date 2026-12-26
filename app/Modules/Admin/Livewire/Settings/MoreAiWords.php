<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Support\Ai\AskForMoreAi;
use App\Modules\Billing\Actions\RequestAiTopup;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\AiTopupRequests;
use App\Modules\Billing\Support\AiTopupStatus;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Mua thêm dung lượng» on «Gói & mức dùng» while a website cannot pay online: the card and the dialog «Liên hệ để
 * mua thêm», where a member asks the platform for more AI words.
 *
 * settings.manage on every request. The card is drawn, the dialog opened and a request sent only for the website's
 * own people (AiTopupRequests) who handle its billing (CustomerBillingPolicy), and what was asked before is read once
 * the dialog is open. While a request is open the dialog shows it and sends none.
 *
 * @phpstan-import-type OwnAiTopup from AiTopupRequests
 */
final class MoreAiWords extends Component
{
    public bool $isOpen = false;

    public string $message = '';

    /** The last try did not go through: the message stays for another. */
    #[Locked]
    public bool $failed = false;

    /** The code of the request just sent; '' before. */
    #[Locked]
    public string $sent = '';

    public function boot(): void
    {
        // the livewire/update endpoint bypasses route middleware: the page's own check again
        abort_unless(Gate::allows(RequestAiTopup::PERMISSION), 403);
    }

    public function start(): void
    {
        abort_unless($this->mayAsk(), 403);
        $this->failed = false;
        $this->sent = '';
        $this->isOpen = true;
    }

    public function send(): void
    {
        abort_unless($this->mayAsk(), 403);
        if (! $this->isOpen || $this->sent !== '') {
            return;
        }
        if (app(SupportSession::class)->active()) {
            $this->dispatch('bs-toast', text: Cast::string(__('admin.support.locked')));

            return;
        }
        $this->failed = false;
        $this->message = mb_substr($this->message, 0, RequestAiTopup::MESSAGE_MAX);
        try {
            $answer = app(AskForMoreAi::class)->ask($this->member(), AiTopupKind::Words, $this->message);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->failed = true;

            return;
        }
        // one that was open already is shown as such, with whoever sent it, and the words written here were not sent
        if ($answer['sent']) {
            $this->message = '';
        }
        $this->sent = $answer['sent'] ? $answer['request']['code'] : '';
        $this->dispatch('pu-focus', id: 'pu-ask-close');
    }

    public function render(): View
    {
        $mayAsk = $this->mayAsk();
        $open = $before = null;
        if ($mayAsk && $this->isOpen && $this->sent === '') {
            // what cannot be read is left out and the form stands: sending gives back an open request anyway.
            // In a savepoint: a statement that fails must not end the transaction of the page.
            try {
                [$open, $before] = DB::transaction(fn (): array => $this->asked());
            } catch (QueryException $e) {
                report($e);
            }
        }

        return view('admin::livewire.settings.more-ai-words', ['mayAsk' => $mayAsk, 'open' => $open, 'before' => $before, 'time' => app(SiteTime::class)]);
    }

    /**
     * The open request and, without one, the last one that is done.
     *
     * @return array{OwnAiTopup|null, OwnAiTopup|null}
     */
    private function asked(): array
    {
        $requests = app(AiTopupRequests::class);
        $open = $requests->open($this->member(), AiTopupKind::Words);
        $before = $open !== null ? null : array_find(
            $requests->recent($this->member(), AiTopupRequests::MOST),
            static fn (array $request): bool => $request['kind'] === AiTopupKind::Words && $request['status'] === AiTopupStatus::Done,
        );

        return [$open, $before];
    }

    /**
     * Who handles the website's billing: more words are paid for. Not platform staff without a role on the
     * website, whom the gate may let through.
     */
    private function mayAsk(): bool
    {
        if (! Gate::allows('view', CustomerBilling::class)) {
            return false;
        }
        try {
            app(AiTopupRequests::class)->authorize($this->member());

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
