<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Support\BuyerSave;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * «Thanh toán & hóa đơn»: the current website's orders, who its customer's invoices are made out to, and the
 * e-invoices issued. Everything is read through CustomerBilling (`billing.manage`, held to the website and its
 * customer) and written by BuyerSave alone.
 *
 * The page opens for any member of the website and tells one without the right whom to ask; it reads nothing
 * for them, and every action asks the right again. Of an order the browser gets its code, never an id.
 *
 * Saving the invoice details is queued (BuyerSave): the page asks how it ended until it is told, or until
 * nothing can be saved any more; a save that failed, or whose answer never came or is not kept any more, is
 * looked up in the stored details. What was typed stays in the form unless it was saved or nothing can be told.
 */
#[Layout('admin::layouts.app')]
final class Billing extends Component
{
    public const array TABS = ['orders', 'buyer', 'invoices'];

    /** Every row shown is read again in one query, which gives so many rows at the most. */
    private const int MAX_PAGES = CustomerBilling::MAX_PAGE / CustomerBilling::PAGE;

    #[Url]
    public string $tab = 'orders';

    /** Pages of the open list shown, one under the other. */
    #[Locked]
    public int $pages = 1;

    /** @var array<string, string> the invoice details as typed, by SaveBillingAccount::FIELDS */
    public array $form = ['buyer_kind' => 'person', 'buyer_name' => '', 'tax_code' => '', 'address' => '', 'invoice_email' => ''];

    #[Locked]
    public bool $filled = false;

    /** The save the page waits for, and since when (Unix seconds). */
    #[Locked]
    public ?string $saving = null;

    #[Locked]
    public int $savingSince = 0;

    /** How the last save ended (a BuyerSave outcome). */
    #[Locked]
    public ?string $saved = null;

    public function mount(): void
    {
        $this->tab = self::tabOf($this->tab);
    }

    public function updatedTab(): void
    {
        $this->allowed();
        $this->tab = self::tabOf($this->tab);
        $this->pages = 1;
        $this->saved = null;
    }

    /** A field left: its own error is told or taken away, the others are left as they stand. */
    public function updatedForm(mixed $value, ?string $field = null): void
    {
        $this->editor();
        if ($field === null || ! in_array($field, SaveBillingAccount::FIELDS, true)) {
            return;
        }
        $this->saved = $this->saved === BuyerSave::SAVED ? null : $this->saved;
        if ($field === 'buyer_kind') {
            $this->resetErrorBag(['form.buyer_kind', 'form.tax_code', 'form.address']);

            return;
        }
        $this->resetErrorBag('form.'.$field);
        try {
            SaveBillingAccount::buyer(str_repeat('0', 26), $this->input());
        } catch (ValidationException $e) {
            $message = $e->validator->errors()->first($field);
            if ($message !== '') {
                $this->addError('form.'.$field, $message);
            }
        }
    }

    /** «Xem thêm đơn»: the next 20 under those shown. */
    public function more(): void
    {
        $this->allowed();
        $this->pages = min($this->pages + 1, self::MAX_PAGES);
        $this->dispatch('bl-more', row: ($this->pages - 1) * CustomerBilling::PAGE);
    }

    public function save(BuyerSave $saves): void
    {
        $user = $this->editor();
        if ($this->saving !== null) {
            return;
        }
        $this->saved = null;
        $this->resetErrorBag();
        try {
            $this->saving = $saves->start($user, $this->input());
            $this->savingSince = now()->getTimestamp();
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $field => $messages) {
                $this->addError('form.'.$field, Cast::string($messages[0] ?? ''));
            }
            $this->dispatch('bl-focus', id: 'bl-'.array_key_first($e->validator->errors()->messages()));
        } catch (BillingAccountRefused $e) {
            $this->saved = $e->reason;
            $this->dispatch('bl-focus', id: 'bl-result');
        }
    }

    /**
     * Asked while a save is under way: how it ended. One told as failed, or not answered by the last moment it could
     * have been, is looked up in the stored details: it may have broken once they were stored, and it failed unless
     * they are those typed. Once an answer would not be kept any more nothing is said when they do not tell it.
     */
    public function answer(BuyerSave $saves): void
    {
        $user = $this->allowed();
        if ($this->saving === null) {
            return;
        }
        $outcome = $saves->outcome($user, $this->saving);
        $waited = now()->getTimestamp() - $this->savingSince;
        if ($outcome === null && $waited <= BuyerSave::ANSWER_WITHIN) {
            return;
        }
        if ($outcome === null && $waited >= BuyerSave::ANSWER_KEPT) {
            $outcome = $this->traced($user);
        } elseif ($outcome === null || $outcome === BuyerSave::FAILED) {
            $outcome = $this->traced($user) ?? BuyerSave::FAILED;
        }
        $this->saving = null;
        $this->saved = $outcome;
        // what was typed stays only when it was not saved; else the form takes the stored details again
        $this->filled = $this->filled && $outcome !== null && $outcome !== BuyerSave::SAVED;
        // the button was off meanwhile: the keyboard goes on from the result, or from the form when none is told
        $this->dispatch('bl-focus', id: $outcome === null ? 'bl-buyer_name' : 'bl-result');
    }

    public function render(CustomerBilling $billing, BuyerSave $saves): View
    {
        $user = auth()->user();
        $open = $user instanceof User && Gate::allows('view', CustomerBilling::class);
        $data = ['locked' => ! $open, 'orders' => null, 'invoices' => null, 'buyer' => null, 'mayEdit' => false, 'ownersAlone' => false, 'failure' => null];
        if ($open) {
            $data = [...$data, ...match ($this->tab) {
                'buyer' => $this->buyerTab($billing, $saves, $user),
                'invoices' => ['invoices' => self::block(fn (): array => $this->shown($billing->invoiceList($user, limit: $this->rows())))],
                default => ['orders' => self::block(fn (): array => $this->shown($billing->orders($user, limit: $this->rows())))],
            }];
        }
        $view = view('admin::livewire.settings.billing', $data);
        $view->title(Cast::string(__('admin.bl.title')));

        return $view;
    }

    /** @return array{buyer: array{none: bool}|false, mayEdit: bool, ownersAlone: bool, failure: string|null} */
    private function buyerTab(CustomerBilling $billing, BuyerSave $saves, User $user): array
    {
        $stored = self::block(static function () use ($billing, $saves, $user): array {
            $may = $saves->may($user);

            return ['buyer' => $billing->buyer($user), 'may' => $may, 'ownersAlone' => ! $may && $saves->ownersAlone($user)];
        });
        if ($stored === false) {
            return ['buyer' => false, 'mayEdit' => false, 'ownersAlone' => false, 'failure' => null];
        }
        // the stored details fill the form once; a member who cannot change them always reads those stored
        if (! $this->filled || ! $stored['may']) {
            foreach (SaveBillingAccount::FIELDS as $field) {
                $this->form[$field] = $stored['buyer'][$field] ?? ($field === 'buyer_kind' ? 'person' : '');
            }
            $this->filled = true;
        }

        return ['buyer' => ['none' => $stored['buyer'] === null], 'mayEdit' => $stored['may'], 'ownersAlone' => $stored['ownersAlone'], 'failure' => match ($this->saved) {
            null, BuyerSave::SAVED => null,
            BillingAccountRefused::GATEWAY_UNAVAILABLE, BillingAccountRefused::INVALID => new BillingAccountRefused($this->saved)->textForCustomer(),
            default => new BillingAccountRefused(BillingAccountRefused::GATEWAY_CONFLICT)->textForCustomer(),
        }];
    }

    /**
     * What is saved: a person's invoice needs no tax code or address and the form does not ask for them, so
     * those of a company typed or stored before are left out, and those stored for a person are kept.
     *
     * @return array<string, mixed>
     */
    private function input(): array
    {
        $input = array_intersect_key($this->form, array_flip(SaveBillingAccount::FIELDS));
        if (($input['buyer_kind'] ?? null) !== 'company') {
            $stored = app(CustomerBilling::class)->buyer($this->allowed());
            $kept = $stored !== null && $stored['buyer_kind'] === 'person' ? $stored : null;
            $input['tax_code'] = $kept['tax_code'] ?? null;
            $input['address'] = $kept['address'] ?? null;
        }

        return $input;
    }

    /**
     * What the stored details tell of a save that has no answer, or a failed one: saved when they are those typed,
     * not saved when nobody changed them since the press; null when they became something else meanwhile.
     */
    private function traced(User $user): ?string
    {
        $stored = app(CustomerBilling::class)->buyer($user);

        return match (true) {
            $stored === null => BuyerSave::FAILED,
            $this->typedAs($stored) => BuyerSave::SAVED,
            $stored['updated_at']->getTimestamp() < $this->savingSince => BuyerSave::FAILED,
            default => null,
        };
    }

    /** @param  array{buyer_kind: string, buyer_name: string, tax_code: string|null, address: string|null, invoice_email: string}  $stored */
    private function typedAs(array $stored): bool
    {
        try {
            $typed = SaveBillingAccount::buyer(str_repeat('0', 26), $this->input());
        } catch (ValidationException) {
            return false;
        }

        return [$typed->buyerKind->value, $typed->buyerName, $typed->taxCode, $typed->address, $typed->invoiceEmail]
            === [$stored['buyer_kind'], $stored['buyer_name'], $stored['tax_code'], $stored['address'], $stored['invoice_email']];
    }

    /** How many rows the open list shows. */
    private function rows(): int
    {
        return $this->pages * CustomerBilling::PAGE;
    }

    /**
     * The rows shown of the open list, and whether «Xem thêm» has more to show.
     *
     * @template T of array<string, mixed>
     *
     * @param  array{rows: list<T>, next: string|null}  $read
     * @return array{rows: list<T>, more: bool}
     */
    private function shown(array $read): array
    {
        return ['rows' => $read['rows'], 'more' => $read['next'] !== null && $this->pages < self::MAX_PAGES];
    }

    /**
     * A block's data, or false when it cannot be read; in a savepoint, so the request's transaction stays usable.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|false
     */
    private static function block(Closure $read): mixed
    {
        try {
            return DB::transaction($read);
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The member, who may read what the website pays. */
    private function allowed(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && Gate::allows('view', CustomerBilling::class), 403);

        return $user;
    }

    /** The member, who may change the invoice details. */
    private function editor(): User
    {
        $user = $this->allowed();
        abort_unless(app(BuyerSave::class)->may($user), 403);

        return $user;
    }

    private static function tabOf(string $tab): string
    {
        return in_array($tab, self::TABS, true) ? $tab : 'orders';
    }
}
