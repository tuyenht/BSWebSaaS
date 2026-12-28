<?php

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Issuers\ManualBkavIssuer;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\BillingMoney;

/*
 * Phase 1's gateway and e-invoice issuer as the app binds them, and the account that receives the
 * transfers: set by `billing:transfer-account` (tidied, audited), read at every opening, and an opening
 * with none set refused with a plain reason. The gateway's session never carries a reference or a pay
 * link: the payment's reference is written only when staff confirm the money.
 */

/** The question the command asks before it saves an account. */
const SAVE_TRANSFER_ACCOUNT = 'Is every value above right? Save this account';

function clearTransferAccount(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
}

/** @return list<object> the Audit lines of the transfer account, oldest first */
function transferAccountAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'billing.transfer_account.set')->orderBy('id')->get()->all();
}

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    clearTransferAccount();
});

afterEach(function (): void {
    clearTransferAccount();
});

it('binds the transfer gateway and the manual Bkav issuer', function (): void {
    expect(app(BillingGateway::class))->toBeInstanceOf(SelfGateway::class)
        ->and(app(BillingGateway::class)->key())->toBe('self')
        ->and(app(EInvoiceIssuer::class))->toBeInstanceOf(ManualBkavIssuer::class);
});

it('refuses to open a checkout while no receiving account is set, in plain words', function (): void {
    $gateway = app(BillingGateway::class);

    try {
        $gateway->openCheckout(BillingMoney::checkoutRequest());
        $this->fail('The checkout was opened with no transfer account.');
    } catch (CheckoutRefused $e) {
        expect($e->reason)->toBe(CheckoutRefused::TRANSFER_ACCOUNT_MISSING);
        app()->setLocale('vi');
        expect($e->text())->toBe('Chưa mở được thanh toán: chưa cài tài khoản ngân hàng nhận tiền. Vui lòng báo bộ phận hỗ trợ rồi thử lại sau.');
        app()->setLocale('en');
        expect($e->text())->toStartWith('Payment cannot be opened yet');
    }
});

it('refuses too when the stored account cannot be read, and says so in the log', function (): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => TransferAccount::KEY,
        'value' => '{"bank_bin": "97043", "account_number": "0123456789", "account_name": "A"}', 'created_at' => now(), 'updated_at' => now()]);
    Log::spy();

    expect(fn () => app(BillingGateway::class)->openCheckout(BillingMoney::checkoutRequest()))
        ->toThrow(CheckoutRefused::class, CheckoutRefused::TRANSFER_ACCOUNT_MISSING);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'transfer account cannot be read'))->once();
});

it('asks for a transfer to the account set, with the order code as the content and no reference', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Thử Nghiệm')->save();
    $request = BillingMoney::checkoutRequest();

    $session = app(BillingGateway::class)->openCheckout($request);

    expect($session->gatewayRef)->toBeNull()
        ->and($session->payUrl)->toBeNull()
        ->and($session->expiresAt)->toEqual($request->expiresAt)
        ->and($session->transfer?->bankBin)->toBe('970436')
        ->and($session->transfer?->accountNumber)->toBe('0123456789')
        ->and($session->transfer?->accountName)->toBe('Công ty TNHH Thử Nghiệm')
        ->and($session->transfer?->amountVnd)->toBe($request->amountVnd)
        ->and($session->transfer?->content)->toBe('AB12CD34');
});

it('writes the prefix before the order code, the longest of both within VietQR\'s 25 characters', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'A', 'ABCDEFGH')->save();
    $request = BillingMoney::checkoutRequest(code: '0123456789ABCDEF');    // 16 characters, the longest order code

    $transfer = app(BillingGateway::class)->openCheckout($request)->transfer;

    expect($transfer?->content)->toBe('ABCDEFGH 0123456789ABCDEF')
        ->and(strlen((string) $transfer?->content))->toBe(VietQrPayload::PURPOSE_MAX)
        ->and($transfer === null ? '' : VietQrPayload::forTransfer($transfer))->toContain('0825ABCDEFGH 0123456789ABCDEF');
});

it('has no transfer to make for a checkout of 0 VND, even with no account set', function (): void {
    $session = app(BillingGateway::class)->openCheckout(BillingMoney::checkoutRequest(lines: BillingMoney::lines([[100_000, 1, 100_000, 'vat', 1000]])));

    expect($session->transfer)->toBeNull()
        ->and($session->gatewayRef)->toBeNull();
});

it('reads the account at each opening', function (): void {
    $gateway = app(BillingGateway::class);
    TransferAccount::tidy('970436', '0123456789', 'A')->save();
    $first = $gateway->openCheckout(BillingMoney::checkoutRequest());
    TransferAccount::tidy('970422', '9988776655', 'B')->save();

    expect($first->transfer?->bankBin)->toBe('970436')
        ->and($gateway->openCheckout(BillingMoney::checkoutRequest())->transfer?->bankBin)->toBe('970422');
});

it('keeps each value of the account in one spelling', function (): void {
    $account = TransferAccount::tidy(" 970436\u{00A0}", " 0123 4567\t89 ", "  Công ty\tTNHH\u{200B}  Bảo\nSơn\u{3000}", ' bs ');

    expect($account->toArray())->toBe([
        'bank_bin' => '970436', 'account_number' => '0123456789', 'account_name' => 'Công ty TNHH Bảo Sơn', 'content_prefix' => 'BS',
    ])
        ->and(TransferAccount::tidy('970436', 'vqr12ab', 'A', '')->toArray())->toMatchArray(['account_number' => 'VQR12AB', 'content_prefix' => null]);
});

it('refuses a value it cannot keep', function (array $values, string $why): void {
    expect(fn () => TransferAccount::tidy(...$values))->toThrow(InvalidArgumentException::class, $why);
})->with([
    'a BIN of 5 digits' => [['97043', '1', 'A'], 'BIN is 6 digits'],
    'a BIN with letters' => [['97043A', '1', 'A'], 'BIN is 6 digits'],
    'an account number of 20 digits' => [['970436', str_repeat('1', 20), 'A'], '1 to 19'],
    'an account number with a dash' => [['970436', '0123-456', 'A'], '1 to 19'],
    'a blank account number' => [['970436', " \u{00A0}", 'A'], '1 to 19'],
    'a blank name' => [['970436', '1', " \t "], '1 to 255'],
    'a name of zero-width characters only' => [['970436', '1', "\u{200B}\u{FEFF}"], '1 to 255'],
    'a name too long' => [['970436', '1', str_repeat('A', 256)], '1 to 255'],
    'a prefix of 9 characters' => [['970436', '1', 'A', 'ABCDEFGHI'], 'prefix is 1 to 8'],
    'a prefix with a dash' => [['970436', '1', 'A', 'B-S'], 'prefix is 1 to 8'],
]);

it('tells a stored account that cannot be read from none', function (string $stored): void {
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => TransferAccount::KEY], ['value' => $stored, 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('billing:transfer-account')->expectsOutputToContain('stored but cannot be read')->expectsOutputToContain('replaces the stored one')
        ->doesntExpectOutputToContain('No transfer account is set')->assertSuccessful();
})->with(['{"bank_bin": "12"}', '"970436"', '[]']);

it('sets the account from the command, with its Audit line, and writes nothing for the same account again', function (): void {
    $this->artisan('billing:transfer-account')->expectsOutputToContain('No transfer account is set')->assertSuccessful();

    $this->artisan('billing:transfer-account', ['--bin' => '970436', '--number' => '0123 456 789', '--name' => " Công ty\tThử Nghiệm ", '--prefix' => 'bs'])
        ->expectsOutputToContain('Transfer account to save')
        ->expectsConfirmation(SAVE_TRANSFER_ACCOUNT, 'yes')
        ->expectsOutputToContain('Transfer account saved')
        ->expectsOutputToContain('Content: BS ABCD1234')
        ->assertSuccessful();
    $this->artisan('billing:transfer-account', ['--bin' => '970436', '--number' => '0123456789', '--name' => 'Công ty Thử Nghiệm', '--prefix' => 'BS'])
        ->expectsOutputToContain('Transfer account unchanged')->assertSuccessful();
    $this->artisan('billing:transfer-account', ['--bin' => '970422', '--number' => '0123456789', '--name' => 'Công ty Thử Nghiệm', '--yes' => true])
        ->expectsOutputToContain('Transfer account saved')->assertSuccessful();

    $lines = transferAccountAudit();
    // keys sorted at both levels: jsonb keeps its own key order
    $meta = function (object $line): array {
        $meta = json_decode((string) $line->meta, true);
        ksort($meta);
        foreach ($meta as &$value) {
            if (is_array($value)) {
                ksort($value);
            }
        }

        return $meta;
    };
    $set = ['account_name' => 'Công ty Thử Nghiệm', 'account_number' => '0123456789', 'bank_bin' => '970436', 'content_prefix' => 'BS'];
    expect(TransferAccount::current()?->toArray())->toBe(['bank_bin' => '970422', 'account_number' => '0123456789', 'account_name' => 'Công ty Thử Nghiệm', 'content_prefix' => null])
        ->and($lines)->toHaveCount(2)
        ->and($lines[0]->site_id)->toBeNull()
        ->and(array_column($lines, 'actor_label'))->toBe(['console', 'console'])     // a console change names its actor
        ->and($meta($lines[0]))->toBe(['after' => $set, 'before' => null])
        ->and($meta($lines[1]))->toBe(['after' => [...$set, 'bank_bin' => '970422', 'content_prefix' => null], 'before' => $set]);

    $this->artisan('billing:transfer-account')->expectsOutputToContain('Number: 0123456789')->assertSuccessful();
});

it('refuses the command when a value is missing or wrong, writing nothing', function (array $options, string $why): void {
    $this->artisan('billing:transfer-account', $options)->expectsOutputToContain($why)->assertFailed();

    expect(TransferAccount::current())->toBeNull()
        ->and(transferAccountAudit())->toBe([]);
})->with([
    'no name' => [['--bin' => '970436', '--number' => '1'], 'Give --bin, --number and --name together'],
    'a prefix alone' => [['--prefix' => 'BS'], 'Give --bin, --number and --name together'],
    'a wrong BIN' => [['--bin' => '1234', '--number' => '1', '--name' => 'A'], 'BIN is 6 digits'],
]);

it('reads the account back before saving it, and writes nothing when the answer is no', function (): void {
    $typo = ['--bin' => '970463', '--number' => '0123456789', '--name' => 'Công ty Thử Nghiệm'];    // 970436 mistyped

    $this->artisan('billing:transfer-account', $typo)
        ->expectsOutputToContain('Transfer account to save')
        ->expectsOutputToContain('BIN: 970463')
        ->expectsOutputToContain('Number: 0123456789')
        ->expectsOutputToContain('Name: Công ty Thử Nghiệm')
        ->expectsConfirmation(SAVE_TRANSFER_ACCOUNT, 'no')
        ->expectsOutputToContain('Nothing was changed')
        ->assertFailed();
    // a script that forgets --yes saves nothing either (the real console: a test command answers every question)
    expect(Artisan::call('billing:transfer-account', [...$typo, '--no-interaction' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Nothing was changed');

    expect(TransferAccount::current())->toBeNull()
        ->and(transferAccountAudit())->toBe([]);
});

it('queues writers of the account on one lock taken before the setting is read, even while none is set', function (): void {
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    $other->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransferAccount::LOCK]);    // a first writer, still in its transaction

    try {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '300ms'");
            expect(fn () => TransferAccount::tidy('970436', '0123456789', 'A')->save())
                ->toThrow(QueryException::class, 'lock timeout');    // the second writer waits for the first
        });
    } finally {
        $other->rollBack();
    }

    expect(TransferAccount::current())->toBeNull()
        ->and(transferAccountAudit())->toBe([])
        ->and(TransferAccount::tidy('970436', '0123456789', 'A')->save())->toBeTrue();   // the lock is free again
});

it('refuses a checkout with a runtime error of its own type, never a logic error', function (): void {
    expect(new CheckoutRefused(CheckoutRefused::TRANSFER_ACCOUNT_MISSING))->toBeInstanceOf(RuntimeException::class)
        ->not->toBeInstanceOf(LogicException::class);
});
