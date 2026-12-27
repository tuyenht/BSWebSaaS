<?php

use App\Modules\Billing\Support\Seller;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * The company that sells, as payment requests print it: set by `billing:seller` (tidied, audited). None is set until
 * then, and one that cannot be read counts as none.
 */

const SELLER_ASKS = 'Is every value above right? Save this seller';

const SELLER_GIVEN = ['--name' => 'Công ty Thử Nghiệm', '--tax-code' => '0101234567', '--address' => 'Số 1 Phố Thử, Hà Nội'];

function sellerClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', Seller::KEY)->delete();
}

/** @return list<object> the Audit lines of the seller, oldest first */
function sellerAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'billing.seller.set')->orderBy('id')->get()->all();
}

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    sellerClear();
});

afterEach(function (): void {
    sellerClear();
});

it('keeps each value of the seller in one spelling', function (): void {
    expect(Seller::tidy(" Công ty\t\u{200B}Thử  Nghiệm ", ' 0101 234 567-001 ', "Số 1\nPhố Thử,\u{00A0}Hà Nội ")->toArray())
        ->toBe(['name' => 'Công ty Thử Nghiệm', 'tax_code' => '0101234567-001', 'address' => 'Số 1 Phố Thử, Hà Nội'])
        ->and(Seller::tidy('A', '012345678901', 'B')->taxCode)->toBe('012345678901');
});

it('refuses a value it cannot keep', function (string $name, string $taxCode, string $address, string $why): void {
    expect(fn () => Seller::tidy($name, $taxCode, $address))->toThrow(InvalidArgumentException::class, $why);
})->with([
    'no name' => [" \u{200B}", '0101234567', 'Hà Nội', 'company name'],
    'a name too long' => [str_repeat('ă', 256), '0101234567', 'Hà Nội', 'company name'],
    'a tax code too short' => ['A', '010123456', 'Hà Nội', 'tax code is 10 digits'],
    'a tax code with letters' => ['A', '01012345AB', 'Hà Nội', 'tax code is 10 digits'],
    'no address' => ['A', '0101234567', ' - ', 'address'],
    'an address too long' => ['A', '0101234567', str_repeat('ă', 401), 'address'],
    'no UTF-8' => ["\xff", '0101234567', 'Hà Nội', 'UTF-8'],
]);

it('takes a stored seller that cannot be read for none, and says so in the log without its values', function (string $stored): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => Seller::KEY, 'value' => $stored, 'created_at' => now(), 'updated_at' => now()]);
    Log::shouldReceive('warning')->once()->withArgs(fn (string $said, array $with): bool => str_contains($said, 'seller cannot be read') && ! str_contains(json_encode($with), 'Thử'));

    expect(Seller::current())->toBeNull();
})->with(['{"name": "Thử", "tax_code": "1", "address": "Thử"}', '{"name": "Thử"}', '"Thử"', '[]']);

it('sets the seller from the command, with its Audit line, and writes nothing for the same one again', function (): void {
    $this->artisan('billing:seller')->expectsOutputToContain('No seller is set')->assertSuccessful();

    $this->artisan('billing:seller', [...SELLER_GIVEN, '--tax-code' => '0101 234 567'])
        ->expectsOutputToContain('Seller to save')->expectsConfirmation(SELLER_ASKS, 'yes')->expectsOutputToContain('Seller saved')->assertSuccessful();
    $this->artisan('billing:seller', SELLER_GIVEN)->expectsOutputToContain('Seller unchanged')->assertSuccessful();
    $this->artisan('billing:seller', [...SELLER_GIVEN, '--address' => 'Số 2 Phố Thử, Hà Nội', '--yes' => true])->expectsOutputToContain('Seller saved')->assertSuccessful();

    $lines = sellerAudit();
    $meta = static fn (object $line): array => json_decode((string) $line->meta, true);
    $first = ['name' => 'Công ty Thử Nghiệm', 'tax_code' => '0101234567', 'address' => 'Số 1 Phố Thử, Hà Nội'];
    expect(Seller::current()?->toArray())->toBe([...$first, 'address' => 'Số 2 Phố Thử, Hà Nội'])
        ->and($lines)->toHaveCount(2)
        ->and($lines[0]->site_id)->toBeNull()
        ->and(array_column($lines, 'actor_label'))->toBe(['console', 'console'])
        ->and($meta($lines[0]))->toEqual(['before' => null, 'after' => $first])
        ->and($meta($lines[1]))->toEqual(['before' => $first, 'after' => [...$first, 'address' => 'Số 2 Phố Thử, Hà Nội']]);

    $this->artisan('billing:seller')->expectsOutputToContain('Tax code: 0101234567')->assertSuccessful();
});

it('tells a stored seller that cannot be read from none, and setting it again replaces it', function (string $stored): void {
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => Seller::KEY, 'value' => $stored, 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('billing:seller')->expectsOutputToContain('stored but cannot be read')->expectsOutputToContain('replaces the stored one')
        ->doesntExpectOutputToContain('No seller is set')->doesntExpectOutputToContain('Thử')->assertSuccessful();
    $this->artisan('billing:seller', [...SELLER_GIVEN, '--yes' => true])->expectsOutputToContain('Seller saved')->assertSuccessful();
    $this->artisan('billing:seller')->expectsOutputToContain('Tax code: 0101234567')->assertSuccessful();
    expect(sellerAudit())->toHaveCount(1);
})->with(['{"name": "Thử", "tax_code": "1", "address": "Thử"}', '"Thử"', 'null']);

it('writes nothing when a value is missing or wrong, or the answer is no', function (): void {
    $this->artisan('billing:seller', ['--name' => 'A', '--address' => 'B'])->expectsOutputToContain('Give --name, --tax-code and --address together')->assertFailed();
    $this->artisan('billing:seller', [...SELLER_GIVEN, '--tax-code' => '123'])->expectsOutputToContain('Nothing was changed')->assertFailed();
    $this->artisan('billing:seller', SELLER_GIVEN)->expectsConfirmation(SELLER_ASKS, 'no')->expectsOutputToContain('Nothing was changed')->assertFailed();
    // a script that forgets --yes saves nothing either
    expect(Artisan::call('billing:seller', [...SELLER_GIVEN, '--no-interaction' => true]))->toBe(1)
        ->and(Seller::current())->toBeNull()
        ->and(sellerAudit())->toBe([]);
});

it('queues writers of the seller on one lock taken before the setting is read, even while none is set', function (): void {
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    $other->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [Seller::LOCK]);

    try {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '300ms'");
            expect(fn () => Seller::tidy('A', '0101234567', 'B')->save())->toThrow(QueryException::class, 'lock timeout');
        });
    } finally {
        $other->rollBack();
    }

    expect(Seller::current())->toBeNull()->and(Seller::tidy('A', '0101234567', 'B')->save())->toBeTrue();
});
