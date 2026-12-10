<?php

use Illuminate\Support\Facades\File;

/*
 * What customers pay for is kept by the Billing module alone (billing-pricing-spec §12.7 c, §8 item 11;
 * issue #1312). `subscriptions` carries a site_id with NO row-level security, an exception the owner
 * signed 08/12/2026 16:11 on the audit_logs pattern: the database does not stop one website's code from
 * reading another's rows. This scan is part of what makes up for it, and lands with the exception: no
 * file outside app/Modules/Billing names one of these tables — not in raw SQL, not in a query builder
 * call, not in a validation rule, not in a model. Other modules ask Billing (its reader filters site_id
 * itself); Tenancy gets what Billing decides through its own tables (plan_features).
 *
 * Read: every PHP file and Blade view under app/ outside the Billing module, routes/, database/seeders/,
 * config/, resources/views/ and themes/. Migrations and tests may name the tables. Only code counts, not
 * prose: comments are dropped («subscriptions» is an English word), and only strings are read (in a Blade
 * view: its quoted strings, {{-- --}} comments left out), for (a) a string that is the
 * table's name (`DB::table('subscriptions')`, `Rule::exists(...)`, `$table = ...`, optionally
 * `public.`-qualified or with an alias), (b) the name after FROM, JOIN, UPDATE, INTO, TABLE, REFERENCES
 * or TRUNCATE in SQL text (a comma list after FROM included), (c) an `exists:` / `unique:` rule.
 *
 * The list grows with the tables of this series: billing_checkouts, billing_checkout_lines and
 * einvoices join it when their migrations do (a check below fails until they are listed).
 */

/** @return list<string> the tables only the Billing module may name */
function moneyTables(): array
{
    return ['billing_accounts', 'subscriptions', 'subscription_items'];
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
 * The money tables $source names in code.
 *
 * @return list<string>
 */
function moneyTablesNamedIn(string $source, bool $blade = false): array
{
    $strings = moneyTableStrings($source, $blade);
    $hits = [];
    foreach (moneyTables() as $table) {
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

it('lists tables that a migration creates', function (): void {
    expect(array_values(array_diff(moneyTables(), moneyTablesMigrationsCreate())))->toBe([]);
});

it('lists every table of the money series that a migration creates', function (): void {
    $series = array_values(array_filter(
        moneyTablesMigrationsCreate(),
        static fn (string $table): bool => preg_match('~^(?:billing_accounts|billing_checkouts?|billing_checkout_\w+|subscriptions?|subscription_\w+|einvoices?|einvoice_\w+)$~', $table) === 1,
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

arch('Billing models are used by the Billing module only')
    ->expect('App\Modules\Billing\Models')
    ->toOnlyBeUsedIn('App\Modules\Billing');
