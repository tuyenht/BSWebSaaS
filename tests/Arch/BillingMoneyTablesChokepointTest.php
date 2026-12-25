<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/*
 * What customers pay for is kept by the Billing module alone (billing-pricing-spec §12.7 c, §8 item 11;
 * issue #1312). `subscriptions` and `billing_checkouts` carry a site_id with NO row-level security, an
 * exception the owner signed 08/12/2026 16:11 on the audit_logs pattern: the database does not stop one
 * website's code from reading another's rows. This scan is part of what makes up for it, and lands with
 * the exception: no file outside app/Modules/Billing names one of these tables — not in raw SQL, not in
 * a query builder call, not in a validation rule, not in a model. Other modules ask Billing (its reader
 * filters site_id itself); Tenancy gets what Billing decides through its own tables (plan_features).
 *
 * Read: every PHP file and Blade view under app/ outside the Billing module, routes/, database/seeders/,
 * config/, resources/views/ and themes/. Migrations and tests may name the tables. Only code counts, not
 * prose: comments are dropped («subscriptions» is an English word), and only strings are read (in a Blade
 * view: its quoted strings, {{-- --}} comments left out), for (a) a string that is the
 * table's name (`DB::table('subscriptions')`, `Rule::exists(...)`, `$table = ...`, optionally
 * `public.`-qualified or with an alias), (b) the name after FROM, JOIN, UPDATE, INTO, TABLE, REFERENCES
 * or TRUNCATE in SQL text (a comma list after FROM included), (c) an `exists:` / `unique:` rule.
 * Two more ways in are closed: an Eloquent model outside Billing whose table is one of these (by its
 * $table or by its class name alone: a model `Subscription` reads `subscriptions`), and a Billing
 * constant or enum case holding a table's name used outside Billing (`BillingTables::SUBSCRIPTIONS`).
 *
 * What this scan cannot see (each would be a deliberate way round it, for a reviewer to stop): a name
 * built at run time (`'subscr'.'iptions'`, a variable, sprintf, a config value), files other than PHP
 * and Blade (JavaScript, .sql files), database/factories and database/migrations, a model that sets its
 * table at run time (setTable) and SQL that is not inside a string token.
 *
 * The list holds the tables of this series, the platform's promotions included (a check below fails when a migration creates another
 * table of the series that is not listed), and trial_claims: not money, but the same RLS-less site_id
 * (issue #1312), so the same rule: only Billing (Billing\Support\TrialClaims) names it. ai_topup_requests (customers' requests for more AI words or
 * images) is there for the same reason, and its model may not be named outside Billing either.
 */

/** @return list<string> the tables only the Billing module may name */
function moneyTables(): array
{
    return [
        'billing_accounts', 'subscriptions', 'subscription_items', 'billing_checkouts', 'billing_checkout_lines', 'einvoices',
        'billing_attention_items', 'subscription_item_sets', 'trial_claims',
        'billing_promotions', 'billing_promotion_codes', 'billing_promotion_benefits', 'billing_promotion_accounts',
        'billing_promotion_redemptions', 'billing_promotion_reversals',
        'ai_topup_requests',
    ];
}

/** @return list<string> every table the migrations create */
function moneyTablesMigrationsCreate(): array
{
    $tables = [];
    foreach (File::files(base_path('database/migrations')) as $file) {
        preg_match_all("~CREATE\\s+TABLE\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?(?:public\\.)?([a-z0-9_]+)|Schema::create\\(\\s*'([a-z0-9_]+)'~i", $file->getContents(), $m);
        $tables = [...$tables, ...array_filter($m[1]), ...array_filter($m[2])];
    }

    return array_values(array_unique(array_map('strtolower', $tables)));
}

/**
 * The strings of a source file, comments left out: PHP is tokenized (quoted strings, heredoc and nowdoc
 * text); a Blade view loses its {{-- --}} comments and gives its quoted strings.
 *
 * @return list<string>
 */
function moneyTableStrings(string $source, bool $blade): array
{
    if ($blade) {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', $source, $m);

        return array_map(static fn (string $s): string => substr($s, 1, -1), $m[0]);
    }

    $strings = [];
    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            continue;
        }
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $strings[] = substr($token[1], 1, -1);
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $strings[] = $token[1];
        }
    }

    return $strings;
}

/**
 * The money tables (or $tables) $source names in code.
 *
 * @param  list<string>|null  $tables
 * @return list<string>
 */
function moneyTablesNamedIn(string $source, bool $blade = false, ?array $tables = null): array
{
    $strings = moneyTableStrings($source, $blade);
    $hits = [];
    foreach ($tables ?? moneyTables() as $table) {
        $t = preg_quote($table, '~');
        $name = '(?:"?public"?\.)?"?'.$t.'"?(?![A-Za-z0-9_])';
        $patterns = [
            '~^\s*(?:public\.)?'.$t.'(?:\s+as\s+\w+)?\s*$~i',
            '~\b(?:from|join|update|into|table|references|truncate)\s+(?:only\s+)?(?:if\s+(?:not\s+)?exists\s+)?(?:[\w."]+(?:\s+(?:as\s+)?\w+)?\s*,\s*)*'.$name.'~i',
            '~\b(?:exists|unique):(?:\w+\.)?(?:public\.)?'.$t.'(?![A-Za-z0-9_])~i',
        ];
        foreach ($strings as $string) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $string) === 1) {
                    $hits[] = $table;

                    continue 3;
                }
            }
        }
    }

    return $hits;
}

/** @return array<string, bool> path => is a Blade view, for every file the rule reads */
function moneyTableScanFiles(): array
{
    $billing = app_path('Modules/Billing').DIRECTORY_SEPARATOR;
    $files = [];
    foreach ([app_path(), base_path('routes'), database_path('seeders'), config_path(), resource_path('views'), base_path('themes')] as $dir) {
        foreach (File::allFiles($dir) as $file) {
            if ($file->getExtension() === 'php' && ! str_starts_with($file->getPathname(), $billing)) {
                $files[$file->getPathname()] = str_ends_with($file->getFilename(), '.blade.php');
            }
        }
    }

    return $files;
}

/**
 * "Class: table" for every concrete Eloquent model under app/ outside Billing (or outside $allowed)
 * whose table is a money table (or one of $tables). A file is loaded only when it declares the class
 * its path names (so a file of functions is never included twice).
 *
 * @param  list<string>|null  $tables
 * @param  list<string>|null  $allowed  path prefixes whose models are not reported
 * @return list<string>
 */
function moneyTableModels(?array $tables = null, ?array $allowed = null): array
{
    $allowed ??= [app_path('Modules/Billing').DIRECTORY_SEPARATOR];
    $hits = [];
    foreach (File::allFiles(app_path()) as $file) {
        $path = $file->getPathname();
        if ($file->getExtension() !== 'php' || str_ends_with($path, '.blade.php')) {
            continue;
        }
        foreach ($allowed as $prefix) {
            if (str_starts_with($path, $prefix)) {
                continue 2;
            }
        }
        $name = $file->getFilenameWithoutExtension();
        if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+'.preg_quote($name, '/').'\b/m', $file->getContents()) !== 1) {
            continue;
        }
        $class = 'App\\'.str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            continue;
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            continue;
        }
        $table = $reflection->newInstanceWithoutConstructor()->getTable();
        if (in_array(preg_replace('/^public\./', '', $table), $tables ?? moneyTables(), true)) {
            $hits[] = $class.': '.$table;
        }
    }

    return $hits;
}

/**
 * The Billing constants and enum cases that hold a money table's name, as `Class::NAME` (the short
 * class name: how code outside the module writes it after a `use`).
 *
 * @return list<string>
 */
function moneyTableConstants(): array
{
    $found = [];
    foreach (File::allFiles(app_path('Modules/Billing')) as $file) {
        if ($file->getExtension() !== 'php' || str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $class = 'App\\'.str_replace('/', '\\', substr(str_replace(app_path().'/', '', $file->getPathname()), 0, -4));
        if (! class_exists($class) && ! enum_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            continue;
        }
        foreach ((new ReflectionClass($class))->getConstants() as $const => $value) {
            $value = $value instanceof BackedEnum ? $value->value : $value;
            if (is_string($value) && in_array(preg_replace('/^public\./', '', $value), moneyTables(), true)) {
                $found[] = class_basename($class).'::'.$const;
            }
        }
    }

    return $found;
}

/**
 * The constants of $constants that PHP code $source uses, comments left out.
 *
 * @param  list<string>  $constants
 * @return list<string>
 */
function moneyTableConstantsUsedIn(string $source, array $constants): array
{
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            $code .= $token;
        } elseif (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
            $code .= $token[1];
        }
    }

    return array_values(array_filter($constants, static function (string $constant) use ($code): bool {
        [$class, $name] = explode('::', $constant);

        return preg_match('/(?<![A-Za-z0-9_])'.preg_quote($class, '/').'\s*::\s*'.preg_quote($name, '/').'(?![A-Za-z0-9_])/', $code) === 1;
    }));
}

it('lists tables that a migration creates', function (): void {
    expect(array_values(array_diff(moneyTables(), moneyTablesMigrationsCreate())))->toBe([]);
});

it('lists every table of the money series that a migration creates', function (): void {
    $series = array_values(array_filter(
        moneyTablesMigrationsCreate(),
        static fn (string $table): bool => preg_match('~^(?:billing_accounts|billing_checkouts?|billing_checkout_\w+|billing_attention_\w+|billing_promotions?|billing_promotion_\w+|subscriptions?|subscription_\w+|einvoices?|einvoice_\w+)$~', $table) === 1,
    ));

    expect(array_values(array_diff($series, moneyTables())))->toBe([]);
});

it('catches a money table named in code', function (string $source, bool $blade = false): void {
    expect(moneyTablesNamedIn($blade ? $source : "<?php\n".$source, $blade))->not->toBe([]);
})->with([
    'query builder' => ["DB::table('subscriptions')->where('site_id', \$id)->get();"],
    'query builder with an alias' => ["DB::table('subscription_items as si')->count();"],
    'raw SQL' => ['DB::select("select ulid from subscriptions where site_id = ?", [$id]);'],
    'join' => ["DB::select('select 1 from sites s join billing_accounts a on a.tenant_id = s.tenant_id');"],
    'comma list' => ["DB::select('select 1 from billing_items bi, subscriptions s where s.item_id = bi.id');"],
    'heredoc' => ["DB::update(<<<'SQL'\n    update subscriptions set status = 'expired' where id = ?\n    SQL, [\$id]);"],
    'interpolated' => ['DB::select("select qty from subscription_items where subscription_id = {$id}");'],
    'qualified' => ["DB::scalar('select exists (select 1 from public.billing_accounts)');"],
    'quoted and qualified' => ['DB::insert(\'insert into "public"."subscriptions" (ulid) values (?)\', [$u]);'],
    'upper case' => ['$sql = "SELECT * FROM SUBSCRIPTIONS";'],
    'validation rule' => ["\$rules = ['plan' => ['required', 'exists:subscriptions,ulid']];"],
    'validation rule with a connection' => ["\$rules = ['email' => 'unique:pgsql.billing_accounts,invoice_email'];"],
    'Rule::exists' => ["Rule::exists('subscriptions', 'ulid');"],
    'model table' => ["final class Sub extends Model { protected \$table = 'subscriptions'; }"],
    'Blade' => ["@php \$n = DB::table('billing_accounts')->count(); @endphp", true],
]);

it('lets prose, comments and names that only look alike through', function (string $source, bool $blade = false): void {
    expect(moneyTablesNamedIn($blade ? $source : "<?php\n".$source, $blade))->toBe([]);
})->with([
    'line comment' => ["// read from subscriptions once PR 5 adds the reader\n\$x = 1;"],
    'doc comment' => ["/** Buyers come from billing_accounts. */\nfunction f(): void {}"],
    'translated text' => ["__('Your subscriptions');"],
    'a longer name' => ["DB::table('billing_accounts_view')->get();"],
    'a prefixed name' => ["DB::select('select 1 from my_subscriptions');"],
    'a column' => ["\$q->where('subscription_items_count', '>', 0);"],
    'Blade comment' => ["{{-- from subscriptions --}}<p>{{ __('Your subscriptions') }}</p>", true],
]);

it('never names a money table outside the Billing module', function (): void {
    $files = moneyTableScanFiles();
    $hits = [];
    foreach ($files as $path => $blade) {
        foreach (moneyTablesNamedIn(File::get($path), $blade) as $table) {
            $hits[] = str_replace(base_path().'/', '', $path).': '.$table;
        }
    }

    expect(count(array_filter($files, static fn (bool $blade): bool => ! $blade)))->toBeGreaterThan(500)
        ->and(count(array_filter($files)))->toBeGreaterThan(300)
        ->and($hits)->toBe([]);
});

it('has no model outside the Billing module on a money table', function (): void {
    expect(moneyTableModels())->toBe([]);
});

it('catches a Billing constant that names a money table, used in code', function (): void {
    $constants = ['BillingTables::SUBSCRIPTIONS'];

    expect(moneyTableConstantsUsedIn("<?php\nDB::table(BillingTables::SUBSCRIPTIONS)->get();", $constants))->toBe($constants)
        ->and(moneyTableConstantsUsedIn("<?php\n\$t = \\App\\Modules\\Billing\\Support\\BillingTables :: SUBSCRIPTIONS;", $constants))->toBe($constants)
        ->and(moneyTableConstantsUsedIn("<?php\n// BillingTables::SUBSCRIPTIONS\n\$x = 'BillingTables::SUBSCRIPTIONS';", $constants))->toBe([])
        ->and(moneyTableConstantsUsedIn("<?php\n\$x = BillingTables::SUBSCRIPTIONS_COUNT;", $constants))->toBe([]);
});

it('never uses a Billing constant that names a money table outside the Billing module', function (): void {
    $constants = moneyTableConstants();
    $hits = [];
    if ($constants !== []) {
        foreach (moneyTableScanFiles() as $path => $blade) {
            foreach (moneyTableConstantsUsedIn(File::get($path), $constants) as $constant) {
                $hits[] = str_replace(base_path().'/', '', $path).': '.$constant;
            }
        }
    }

    expect($hits)->toBe([]);
});

/*
 * The AI credit lots (ai_credit_lots) are a customer's, platform-wide (D6) with no row-level security:
 * the database does not stop one website's code from reading another customer's lots. Only the AI
 * ledger's code (Admin\Support\Ai) and the customer billing reader (Billing\Support\CustomerBilling)
 * may name the table, each filtering by the customer itself; same scan as above, Billing included.
 */

/** @return list<string> the files and folders that may name ai_credit_lots */
function aiLotReaders(): array
{
    return [app_path('Modules/Admin/Support/Ai').DIRECTORY_SEPARATOR, app_path('Modules/Billing/Support/CustomerBilling.php')];
}

/** @return array<string, bool> path => is a Blade view, for every file the AI lots rule reads */
function aiLotScanFiles(): array
{
    $files = [];
    foreach ([app_path(), base_path('routes'), database_path('seeders'), config_path(), resource_path('views'), base_path('themes')] as $dir) {
        foreach (File::allFiles($dir) as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (aiLotReaders() as $reader) {
                if (str_starts_with($path, $reader)) {
                    continue 2;
                }
            }
            $files[$path] = str_ends_with($file->getFilename(), '.blade.php');
        }
    }

    return $files;
}

it('catches the AI credit lots named in code, and lets a longer name through', function (): void {
    expect(moneyTablesNamedIn("<?php\nDB::table('ai_credit_lots')->where('tenant_id', \$t)->get();", false, ['ai_credit_lots']))->toBe(['ai_credit_lots'])
        ->and(moneyTablesNamedIn("<?php\nDB::select('select units_left from public.ai_credit_lots where tenant_id = ?', [\$t]);", false, ['ai_credit_lots']))->toBe(['ai_credit_lots'])
        ->and(moneyTablesNamedIn("<?php\n// spends ai_credit_lots\nDB::table('ai_credit_lots_archive')->get();", false, ['ai_credit_lots']))->toBe([]);
});

it('names the AI credit lots only in the AI ledger and the customer billing reader', function (): void {
    expect(moneyTablesMigrationsCreate())->toContain('ai_credit_lots');

    $files = aiLotScanFiles();
    $hits = [];
    foreach ($files as $path => $blade) {
        foreach (moneyTablesNamedIn(File::get($path), $blade, ['ai_credit_lots']) as $table) {
            $hits[] = str_replace(base_path().'/', '', $path).': '.$table;
        }
    }

    expect(count($files))->toBeGreaterThan(800)
        ->and(array_key_exists(app_path('Modules/Billing/Actions/ApplyPaidCheckout.php'), $files))->toBeTrue()
        ->and(array_key_exists(app_path('Modules/Admin/Support/Ai/AiUsageLedger.php'), $files))->toBeFalse()
        ->and($hits)->toBe([]);
});

it('has no model on the AI credit lots outside the AI ledger and the customer billing reader', function (): void {
    expect(moneyTableModels(['ai_credit_lots'], aiLotReaders()))->toBe([]);
});

arch('Billing models are used by the Billing module only')
    ->expect('App\Modules\Billing\Models')
    ->toOnlyBeUsedIn('App\Modules\Billing');

it('keeps the model of the requests for more AI words or images inside the Billing module', function (): void {
    $named = [];
    foreach (moneyTableScanFiles() as $path => $blade) {
        if (preg_match('/\bAiTopupRequest\b(?!s)/', (string) file_get_contents($path)) === 1) {
            $named[] = $path;
        }
    }

    expect($named)->toBe([]);
});
