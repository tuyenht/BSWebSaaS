<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingAccounts;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\FakeBillingGateway;

/*
 * A customer's invoice details (SaveBillingAccount): checked field by field in plain words, built through
 * BillingCustomer::forEntry() so only one spelling is stored, the gateway asked outside any transaction,
 * then added — or, when the customer already has an account at this gateway (saved before, or by a save
 * that won the race), loaded and changed in place. Platform staff with platform.billing.manage save any
 * customer's; the customer's account owner saves its own, from one of its websites.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    $this->gateway = FakeBillingGateway::install();
});

function baccStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function baccInput(array $with = []): array
{
    return [
        'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội',
        'invoice_email' => 'ketoan@anvinh.test', ...$with,
    ];
}

/** @return array<string, mixed> the stored account of customer 1 */
function baccStored(): array
{
    return (array) DB::table('billing_accounts')->where('tenant_id', 1)
        ->first(['gateway', 'gateway_client_ref', 'buyer_kind', 'buyer_name', 'tax_code', 'address', DB::raw('invoice_email::text as invoice_email')]);
}

/**
 * The field errors a save of $input raises.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, list<string>>
 */
function baccErrors(User $staff, array $input): array
{
    try {
        app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', $input);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('adds the account with the tidied buyer, then changes only what differs', function (): void {
    $staff = baccStaff();

    $first = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput([
        'buyer_name' => "  Công ty TNHH\tAn Vinh \u{00A0}", 'invoice_email' => ' ketoan@anvinh.test ',
    ]));

    expect($first)->toBe(['created' => true, 'changed' => ['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email']])
        ->and(baccStored())->toBe([
            'gateway' => 'self', 'gateway_client_ref' => 'fake-TENANT0000000000000000001', 'buyer_kind' => 'company',
            'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội',
            'invoice_email' => 'ketoan@anvinh.test',
        ])
        ->and($this->gateway->customers['TENANT0000000000000000001']->buyerName)->toBe('Công ty TNHH An Vinh');

    $again = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput(['invoice_email' => 'hoadon@anvinh.test']));
    $same = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput(['invoice_email' => 'hoadon@anvinh.test']));

    expect($again)->toBe(['created' => false, 'changed' => ['invoice_email']])
        ->and($same)->toBe(['created' => false, 'changed' => []])
        ->and(baccStored()['invoice_email'])->toBe('hoadon@anvinh.test')
        ->and(DB::table('billing_accounts')->count())->toBe(1);

    // one line per change, naming the fields, never the buyer's data
    $trail = AuditLog::query()->orderBy('id')->get(['action', 'actor_label', 'meta']);
    expect($trail->pluck('action')->all())->toBe(['billing.account.created', 'billing.account.updated'])
        ->and($trail[1]->meta)->toEqual(['customer' => 'TENANT0000000000000000001', 'gateway' => 'self', 'fields' => ['invoice_email']])
        ->and($trail[0]->actor_label)->toBe($staff->email)
        ->and(json_encode($trail->pluck('meta')->all()))->not->toContain('An Vinh')->not->toContain('0101234567');
});

it('turns a company into a person and clears what a person need not give', function (): void {
    $staff = baccStaff();
    app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput());

    $result = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', [
        'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'tax_code' => '', 'address' => '   ', 'invoice_email' => 'an@anvinh.test',
    ]);

    expect($result['changed'])->toBe(['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email'])
        ->and(baccStored())->toMatchArray(['buyer_kind' => 'person', 'tax_code' => null, 'address' => null]);
});

it('refuses each field in plain words', function (array $with, string $field, string $key): void {
    expect(baccErrors(baccStaff(), baccInput($with)))->toBe([$field => [__($key, ['max' => match ($field) {
        'buyer_name' => 255, 'address' => 400, default => 254,
    }])]])
        ->and(DB::table('billing_accounts')->count())->toBe(0)
        ->and($this->gateway->customers)->toBe([]);
})->with([
    'no kind' => [['buyer_kind' => 'shop'], 'buyer_kind', 'billing.account.kind_required'],
    'no name' => [['buyer_name' => ''], 'buyer_name', 'billing.account.name_required'],
    'a name of spaces' => [['buyer_name' => " \u{00A0}\u{3000} "], 'buyer_name', 'billing.account.name_required'],
    'a name of zero-width characters' => [['buyer_name' => "\u{200B}\u{200C}\u{200D}\u{FEFF}"], 'buyer_name', 'billing.account.name_required'],
    'a name of a combining mark' => [['buyer_name' => "\u{0301}\u{2060}"], 'buyer_name', 'billing.account.name_required'],
    'a name too long' => [['buyer_name' => str_repeat('ạ', 256)], 'buyer_name', 'billing.account.name_too_long'],
    'a company without a tax code' => [['tax_code' => null], 'tax_code', 'billing.account.tax_code_required'],
    'a tax code of 9 digits' => [['tax_code' => '010123456'], 'tax_code', 'billing.account.tax_code_shape'],
    'a tax code with a space' => [['tax_code' => '0101 234567'], 'tax_code', 'billing.account.tax_code_shape'],
    'a tax code of full-width digits' => [['tax_code' => '０１０１２３４５６７'], 'tax_code', 'billing.account.tax_code_shape'],
    'a company without an address' => [['address' => "\u{200B}"], 'address', 'billing.account.address_required'],
    'an address too long' => [['address' => str_repeat('a', 401)], 'address', 'billing.account.address_too_long'],
    'no e-mail' => [['invoice_email' => ' '], 'invoice_email', 'billing.account.email_required'],
    'an e-mail without a domain' => [['invoice_email' => 'ketoan@anvinh'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail without @' => [['invoice_email' => 'ketoan.anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail with a space' => [['invoice_email' => 'ke toan@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail with an accent' => [['invoice_email' => 'kếtoán@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail with a zero-width space' => [['invoice_email' => "ketoan\u{200B}@anvinh.test"], 'invoice_email', 'billing.account.email_shape'],
    'two e-mails' => [['invoice_email' => 'a@anvinh.test,b@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail with two dots in a row' => [['invoice_email' => 'ke..toan@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail starting with a dot' => [['invoice_email' => '.ketoan@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail whose name is over 64 characters' => [['invoice_email' => str_repeat('a', 65).'@anvinh.test'], 'invoice_email', 'billing.account.email_shape'],
    'an e-mail too long' => [['invoice_email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63).'.test'], 'invoice_email', 'billing.account.email_too_long'],
]);

it('lets a person go without a tax code or an address, and refuses an address nobody can see', function (): void {
    $staff = baccStaff();
    $person = ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test'];

    expect(baccErrors($staff, [...$person, 'address' => "\u{200B}\u{FEFF}"]))->toBe(['address' => [__('billing.account.address_invisible')]])
        ->and(app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', $person)['created'])->toBeTrue()
        ->and(baccStored())->toMatchArray(['buyer_kind' => 'person', 'tax_code' => null, 'address' => null]);
});

it('loads an account another save committed after the gateway answered, and changes it in place', function (): void {
    $staff = baccStaff();
    // another save commits the customer's account while ours asks the gateway: our insert then meets
    // (tenant_id, gateway) taken. The race with that row still uncommitted is
    // tests/Concurrency/BillingAccountSaveRaceTest.php.
    app()->instance(BillingGateway::class, new class implements BillingGateway
    {
        public function key(): string
        {
            return 'self';
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            DB::connection('pgsql_admin')->table('billing_accounts')->insert([
                'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'won-the-race', 'buyer_kind' => 'person',
                'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
            ]);

            return 'lost-the-race';
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            throw new LogicException('not used');
        }

        public function cancelCheckout(string $checkoutUlid): void
        {
            throw new LogicException('not used');
        }
    });

    $result = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput(['invoice_email' => 'an@anvinh.test']));

    expect($result)->toBe(['created' => false, 'changed' => ['buyer_kind', 'buyer_name', 'tax_code', 'address']])
        ->and(DB::table('billing_accounts')->count())->toBe(1)
        // who it belongs to and the gateway's reference never change
        ->and(baccStored())->toMatchArray(['gateway_client_ref' => 'won-the-race', 'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh']);
});

it('refuses, in plain words, a client reference the gateway answered that another customer already holds', function (): void {
    $staff = baccStaff();
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('billing_accounts')->insert([
        'tenant_id' => 2, 'gateway' => 'self', 'gateway_client_ref' => 'taken-ref', 'buyer_kind' => 'person',
        'buyer_name' => 'Trần Thị Bình', 'invoice_email' => 'binh@example.test',
    ]);
    // a gateway that answers customer 1 with customer 2's reference
    app()->instance(BillingGateway::class, new class implements BillingGateway
    {
        public function key(): string
        {
            return 'self';
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            return 'taken-ref';
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            throw new LogicException('not used');
        }

        public function cancelCheckout(string $checkoutUlid): void
        {
            throw new LogicException('not used');
        }
    });

    $refusal = null;
    try {
        app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput());
    } catch (BillingAccountRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason)->toBe(BillingAccountRefused::GATEWAY_CONFLICT)
        ->and($refusal?->text())->toBe(__('billing.account.refusal.gateway_conflict'))
        ->and($refusal?->textForCustomer())->toBe(__('billing.account.refusal.gateway_conflict_customer'))
        ->and(__('billing.account.refusal.gateway_conflict_customer'))->not->toBe('billing.account.refusal.gateway_conflict_customer')
        ->and(DB::table('billing_accounts')->where('tenant_id', 1)->exists())->toBeFalse()
        ->and(AuditLog::query()->count())->toBe(0);
});

it('does not find, change or show the account of a customer in the trash', function (): void {
    $staff = baccStaff();
    app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput());
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);

    try {
        expect(fn () => app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput(['buyer_name' => 'Công ty Khác'])))
            ->toThrow(fn (BillingAccountRefused $e) => expect($e->reason)->toBe(BillingAccountRefused::CUSTOMER_NOT_FOUND))
            ->and(baccStored())->toMatchArray(['buyer_name' => 'Công ty TNHH An Vinh'])
            ->and(app(BillingAccounts::class)->find($staff, 'TENANT0000000000000000001'))->toBeNull();
    } finally {
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => null]);
    }
});

it('writes nothing when the gateway does not answer, and says to try again later', function (): void {
    $this->gateway->failNext(new GatewayUnavailable('timeout'));

    $refusal = null;
    try {
        app(SaveBillingAccount::class)->handle(baccStaff(), 'TENANT0000000000000000001', baccInput());
    } catch (BillingAccountRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason)->toBe(BillingAccountRefused::GATEWAY_UNAVAILABLE)
        ->and($refusal?->text())->toBe(__('billing.account.refusal.gateway_unavailable'))
        ->and(DB::table('billing_accounts')->count())->toBe(0)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('refuses an unknown customer, and a call inside a transaction before asking the gateway', function (): void {
    $staff = baccStaff();

    expect(fn () => app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000009', baccInput()))
        ->toThrow(fn (BillingAccountRefused $e) => expect($e->reason)->toBe(BillingAccountRefused::CUSTOMER_NOT_FOUND))
        ->and(fn () => DB::transaction(fn () => app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', baccInput())))
        ->toThrow(LogicException::class)
        ->and($this->gateway->customers)->toBe([])
        ->and(DB::table('billing_accounts')->count())->toBe(0);
});

it('is for staff with platform.billing.manage only; support and billing staff may read the account', function (): void {
    $billing = baccStaff();
    $support = baccStaff('support');
    $outsider = User::factory()->withAuthenticatorApp()->create();
    $member = blockLibraryUser(1, 'owner'); // the website's owner is not platform staff

    foreach ([$support, $outsider, $member] as $who) {
        expect(fn () => app(SaveBillingAccount::class)->handle($who, 'TENANT0000000000000000001', baccInput()))->toThrow(AuthorizationException::class);
    }
    expect(DB::table('billing_accounts')->count())->toBe(0)
        ->and($this->gateway->customers)->toBe([]);

    app(SaveBillingAccount::class)->handle($billing, 'TENANT0000000000000000001', baccInput());

    foreach ([$billing, $support] as $who) {
        expect(app(BillingAccounts::class)->find($who, 'TENANT0000000000000000001'))
            ->toMatchArray(['buyer_kind' => 'company', 'tax_code' => '0101234567', 'invoice_email' => 'ketoan@anvinh.test']);
    }
    foreach ([$outsider, $member] as $who) {
        expect(fn () => app(BillingAccounts::class)->find($who, 'TENANT0000000000000000001'))->toThrow(AuthorizationException::class);
    }
    expect(app(BillingAccounts::class)->find($billing, 'TENANT0000000000000000009'))->toBeNull();
});

const BACC_SITE = 'SITEA000000000000000000001';

/** The platform switch that lets customers pay, on until the test ends. */
function baccSwitchOn(): void
{
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->delete();
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
}

/** A member of website 1 on $template, who is the account owner of customer 1. */
function baccAccountOwner(string $template = 'owner'): User
{
    $user = blockLibraryUser(1, $template);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->getKey()]);

    return $user;
}

describe('saved by the customer', function (): void {
    beforeEach(function (): void {
        baccSwitchOn();
    });

    afterEach(function (): void {
        DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->delete();
    });

    it('adds, then changes, the account of the website\'s customer and names the owner', function (): void {
        $owner = baccAccountOwner();
        $save = app(SaveBillingAccount::class);

        $first = $save->forCustomer($owner, BACC_SITE, baccInput(['tenant_id' => 2, 'gateway' => 'whmcs']));
        // from the customer's other website, where the owner holds the right too: the same account
        app(Tenancy::class)->enter(2, fn () => grantRole($owner, 'owner', ['billing.manage']));
        app(TeamContext::class)->forget();
        $second = $save->forCustomer($owner->fresh(), 'SITEB000000000000000000001', baccInput(['invoice_email' => 'hoadon@anvinh.test']));

        expect($first['created'])->toBeTrue()
            ->and($second)->toBe(['created' => false, 'changed' => ['invoice_email']])
            ->and(DB::table('billing_accounts')->pluck('tenant_id')->all())->toBe([1])
            ->and(baccStored())->toMatchArray(['gateway' => 'self', 'tax_code' => '0101234567', 'invoice_email' => 'hoadon@anvinh.test']);

        $trail = AuditLog::query()->where('action', 'like', 'billing.account.%')->orderBy('id')->get(['actor_id', 'action', 'meta']);
        expect($trail->pluck('action')->all())->toBe(['billing.account.created', 'billing.account.updated'])
            ->and($trail->pluck('actor_id')->unique()->values()->all())->toBe([$owner->getKey()])
            ->and(json_encode($trail->pluck('meta')->all()))->not->toContain('An Vinh')->not->toContain('0101234567')->not->toContain('@');
    });

    it('refuses everyone but the account owner holding the billing right', function (): void {
        $owner = baccAccountOwner();
        $second = blockLibraryUser(1, 'owner');
        $refused = [
            'another member on the owner role' => $second,
            'a member given billing.manage' => blockLibraryUser(1, 'accountant', ['billing.manage']),
            'the website\'s admin' => blockLibraryUser(1, 'admin'),
            'no member' => User::factory()->create(),
            'staff' => baccStaff(),
        ];
        foreach ($refused as $who) {
            expect(fn () => app(SaveBillingAccount::class)->forCustomer($who, BACC_SITE, baccInput()))->toThrow(AuthorizationException::class);
        }
        expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, 'SITEZ000000000000000000001', baccInput()))->toThrow(AuthorizationException::class);

        // the account owner whose role on the website does not hold the right
        $editor = baccAccountOwner('editor');
        expect(fn () => app(SaveBillingAccount::class)->forCustomer($editor, BACC_SITE, baccInput()))->toThrow(AuthorizationException::class)
            ->and(DB::table('billing_accounts')->count())->toBe(0)
            ->and($this->gateway->customers)->toBe([]);
    });

    it('refuses the owner of another customer, whatever right is held on the website', function (): void {
        baccAccountOwner();
        $other = blockLibraryUser(1, 'accountant', ['billing.manage']);
        DB::connection('pgsql_admin')->table('tenants')->insert([
            'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'owner_user_id' => $other->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(fn () => app(SaveBillingAccount::class)->forCustomer($other, BACC_SITE, baccInput()))->toThrow(AuthorizationException::class)
            ->and(DB::table('billing_accounts')->count())->toBe(0);
    });

    it('writes nothing for an account owner replaced, or whose customer went to the trash, while the gateway was asked', function (array $change): void {
        $owner = baccAccountOwner();
        app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput());
        $change = array_map(static fn (Closure $value): mixed => $value(), $change);
        app()->instance(BillingGateway::class, new class($change) implements BillingGateway
        {
            /** @param array<string, mixed> $change */
            public function __construct(private readonly array $change) {}

            public function key(): string
            {
                return 'self';
            }

            public function ensureCustomer(BillingCustomer $customer): string
            {
                DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update($this->change);

                return 'fake-'.$customer->tenantUlid;
            }

            public function openCheckout(CheckoutRequest $request): CheckoutSession
            {
                throw new LogicException('not used');
            }

            public function cancelCheckout(string $checkoutUlid): void
            {
                throw new LogicException('not used');
            }
        });

        try {
            expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput(['buyer_name' => 'Công ty Khác'])))->toThrow(AuthorizationException::class)
                ->and(baccStored())->toMatchArray(['buyer_name' => 'Công ty TNHH An Vinh'])
                ->and(AuditLog::query()->where('action', 'billing.account.updated')->count())->toBe(0);
        } finally {
            DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => null]);
        }
    })->with([
        'another owner' => [['owner_user_id' => fn () => User::factory()->create()->getKey()]],
        'in the trash' => [['deleted_at' => fn () => now()]],
    ]);

    it('holds the customer\'s row while the owner writes, so nobody else becomes the owner in between', function (): void {
        $owner = baccAccountOwner();
        $read = [];
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            if (str_contains($query->sql, 'from tenants where id = ? and owner_user_id = ?')) {
                $read[] = [$query->sql, DB::transactionLevel()];
            }
        });

        $around = DB::transactionLevel();
        app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput());

        // inside the write's own transaction: outside one the lock would hold nothing
        expect($read)->toHaveCount(1)
            ->and($read[0][0])->toEndWith(' for share')
            ->and($read[0][1])->toBeGreaterThan($around);
    });

    it('lets staff who are the account owner themselves save, asking neither the website\'s right nor the switch', function (): void {
        $staff = baccStaff();
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $staff->getKey()]);
        DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);

        expect(app(SaveBillingAccount::class)->forCustomer($staff, BACC_SITE, baccInput())['created'])->toBeTrue()
            ->and(AuditLog::query()->where('action', 'billing.account.created')->value('actor_id'))->toBe($staff->getKey());
    });

    it('waits for the platform switch', function (): void {
        $owner = baccAccountOwner();
        DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);

        expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput()))->toThrow(CheckoutRefused::class, CheckoutRefused::CHECKOUT_OFF)
            ->and(DB::table('billing_accounts')->count())->toBe(0);
    });

    it('refuses a support session', function (): void {
        $owner = baccAccountOwner();
        $session = app('session')->driver();
        request()->setLaravelSession($session);
        auth()->login($owner);
        app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
        app()->rebinding('request', function ($app, Request $request) use ($session): void {
            if (! $request->hasSession()) {
                $request->setLaravelSession($session);
            }
        });

        expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput()))->toThrow(AuthorizationException::class, __('admin.support.locked'))
            ->and(DB::table('billing_accounts')->count())->toBe(0);
    });

    it('refuses to run inside a transaction, leaving the caller\'s website as it was', function (): void {
        $owner = baccAccountOwner();

        app(Tenancy::class)->enter(1, function () use ($owner): void {
            expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput()))->toThrow(LogicException::class)
                ->and(app(CurrentSite::class)->hasId())->toBeTrue();
        });
        expect(DB::table('billing_accounts')->count())->toBe(0);
    });

    it('refuses a bad field as staff are refused', function (): void {
        $owner = baccAccountOwner();

        expect(fn () => app(SaveBillingAccount::class)->forCustomer($owner, BACC_SITE, baccInput(['tax_code' => '123'])))
            ->toThrow(ValidationException::class, __('billing.account.tax_code_shape'))
            ->and($this->gateway->customers)->toBe([]);
    });
});
