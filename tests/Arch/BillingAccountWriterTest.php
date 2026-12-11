<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/*
 * The buyer data on a customer's invoices (billing_accounts: buyer_kind, buyer_name, tax_code, address,
 * invoice_email) is written by one class only, SaveBillingAccount, which tidies and checks it through
 * BillingCustomer::forEntry() before it writes (the rule the billing_accounts migrations state). Any other
 * writer could store a name of invisible characters, a malformed tax code or two spellings of one name, and
 * the e-invoice would carry it to the tax office.
 *
 * Read: every PHP file under app/, routes/, database/seeders/ and config/ (tests and migrations may write
 * the table). A file writes billing_accounts when one of its strings is SQL that inserts into, updates,
 * merges into or copies into the table, or when it names the table (DB::table('billing_accounts')) and also
 * calls a query-builder write (insert, insertOrIgnore, insertGetId, insertUsing, upsert, update,
 * updateOrInsert, increment, decrement). No Eloquent model may sit on the table (a model's save() would be
 * a writer this scan cannot see).
 *
 * What it cannot see (a deliberate way round it, for a reviewer to stop): a table name built at run time,
 * or a builder handed to another file that writes through it.
 */

/** The one file allowed to write billing_accounts, relative to the base path. */
function billingAccountWriter(): string
{
    return 'app/Modules/Billing/Actions/SaveBillingAccount.php';
}

/** Whether PHP $source writes billing_accounts. */
function billingAccountWriteIn(string $source): bool
{
    $table = '(?:"?public"?\.)?"?billing_accounts"?(?![A-Za-z0-9_])';
    $named = false;
    $strings = [];
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            $code .= $token;
        } elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $strings[] = substr($token[1], 1, -1);
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $strings[] = $token[1];
        } elseif (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
            $code .= $token[1];
        }
    }
    foreach ($strings as $string) {
        if (preg_match('~\b(?:insert\s+into|update(?:\s+only)?|merge\s+into|copy)\s+'.$table.'~i', $string) === 1) {
            return true;
        }
        if (preg_match('~^\s*(?:public\.)?billing_accounts(?:\s+as\s+\w+)?\s*$~i', $string) === 1) {
            $named = true;
        }
    }
    if (! $named) {
        return false;
    }

    return preg_match('~->\s*(?:insert|insertOrIgnore|insertGetId|insertUsing|upsert|update|updateOrInsert|increment|decrement)\s*\(~i', $code) === 1;
}

it('catches a write to billing_accounts', function (string $source): void {
    expect(billingAccountWriteIn("<?php\n".$source))->toBeTrue();
})->with([
    'raw insert' => ["DB::insert('insert into billing_accounts (tenant_id) values (?)', [\$t]);"],
    'raw update' => ['DB::update("UPDATE billing_accounts SET buyer_name = ? WHERE id = ?", [$n, $id]);'],
    'qualified update' => ["DB::statement('update only public.billing_accounts set tax_code = null');"],
    'heredoc insert' => ["DB::select(<<<'SQL'\n    INSERT INTO billing_accounts (tenant_id) VALUES (?) RETURNING id\n    SQL, [\$t]);"],
    'builder insert' => ["DB::table('billing_accounts')->insert(['buyer_name' => \$n]);"],
    'builder update with an alias' => ["DB::table('billing_accounts as a')->where('a.id', \$id)->update(['address' => \$a]);"],
    'builder upsert' => ["DB::table('billing_accounts')->upsert(\$rows, ['tenant_id', 'gateway']);"],
    'builder updateOrInsert' => ["DB::table('billing_accounts')->updateOrInsert(['tenant_id' => 1], ['buyer_name' => \$n]);"],
]);

it('lets reads and other tables through', function (string $source): void {
    expect(billingAccountWriteIn("<?php\n".$source))->toBeFalse();
})->with([
    'builder read' => ["DB::table('billing_accounts')->where('tenant_id', 1)->first();"],
    'raw read' => ["DB::select('select buyer_name from billing_accounts where tenant_id = ?', [\$t]);"],
    'a write to another table' => ["DB::table('tenants')->update(['name' => \$n]);"],
    'a longer name' => ["DB::insert('insert into billing_accounts_log (id) values (1)');"],
    'a comment' => ["// update billing_accounts set buyer_name = ?\n\$x = 1;"],
    'a write in a comment only' => ["DB::table('billing_accounts')->first(); // ->update([])"],
]);

it('writes billing_accounts from SaveBillingAccount only', function (): void {
    $writers = [];
    $scanned = 0;
    foreach ([app_path(), base_path('routes'), database_path('seeders'), config_path()] as $dir) {
        foreach (File::allFiles($dir) as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $scanned++;
            if (billingAccountWriteIn($file->getContents())) {
                $writers[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($scanned)->toBeGreaterThan(500)
        ->and($writers)->toBe([billingAccountWriter()]);
});

it('builds the buyer through BillingCustomer::forEntry before writing', function (): void {
    $source = File::get(base_path(billingAccountWriter()));

    expect($source)->toContain('BillingCustomer::forEntry(')
        ->and($source)->toContain('$this->gateway->ensureCustomer($customer)');
});

it('has no Eloquent model on billing_accounts', function (): void {
    $hits = [];
    foreach (File::allFiles(app_path()) as $file) {
        $path = $file->getPathname();
        if ($file->getExtension() !== 'php' || str_ends_with($path, '.blade.php')) {
            continue;
        }
        $name = $file->getFilenameWithoutExtension();
        if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+'.preg_quote($name, '/').'\b/m', $file->getContents()) !== 1) {
            continue;
        }
        $class = 'App\\'.str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));
        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        if (preg_replace('/^public\./', '', (new ReflectionClass($class))->newInstanceWithoutConstructor()->getTable()) === 'billing_accounts') {
            $hits[] = $class;
        }
    }

    expect($hits)->toBe([]);
});
