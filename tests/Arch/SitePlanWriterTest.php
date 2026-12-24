<?php

use Illuminate\Support\Facades\File;

/*
 * A website carries a copy of its customer's plan (sites.plan_id next to tenants.plan_id), and the two
 * must never disagree but for a website that stands apart: paying for a plan of its own, or on the free one
 * until it is paid for (SitePlanHolder::sitesApart()). They do not as long as only these write either
 * column: ChangeCustomerPlan (the customer's plan and, in the same transaction, every website's but those
 * standing apart), SetSitePlan (one website's paid plan, or back to its customer's or the free one, under
 * the customer's lock), ProvisionSite (a new website gets its
 * customer's plan, read under the customer's lock, or the free plan when it is one still to be paid for,
 * which SetSitePlan then takes to the plan it pays for; a new customer starts on the plan on sale it is
 * made with, before it has a website) and `tenancy:backfill-site-plans` (fills the empty
 * ones from the customer's). `sites` and `tenants` are platform-wide tables with no row security, so
 * nothing in the database stops another writer: this scan does, next to the models refusing plan_id
 * by mass assignment (RefusesMassAssignedPlan). It reads app/, the seeders, routes/ and the
 * migrations after the column's own, statement by statement from PHP tokens (a statement ends at `;`
 * or at a block's brace, never at the braces of `"{$x}"` or `$o->{'x'}`), and counts as a write of
 * `plan_id`:
 *   - an array key `'plan_id' =>` or compact('plan_id') in a statement that names a website or a
 *     customer (the models, the tables, the usual variables), or that calls a writing method
 *     (update, fill, forceFill, create, insert, upsert…) on anything else, whatever its name;
 *   - an assignment to `->plan_id`, to `->{'plan_id'}` or to `['plan_id']` (a model's array access),
 *     setAttribute or offsetSet('plan_id', …), or the plan relation's associate/dissociate, on any object;
 *   - raw SQL that updates or inserts into sites or tenants and names plan_id.
 * A statement that names another table whose rows carry a plan_id of their own (plan grants, sales
 * items, AI economics) is left out of the first two. A coarse tripwire: it sees the literal spellings
 * only (an array built in an earlier statement and passed by name is the model guard's), and proves
 * below that it catches each of them.
 */

/** @var array<string, int> file => how many plan writes it may make */
const SITE_PLAN_WRITERS = [
    // a customer made at sign-up starts on the free trial plan (its history row records it)
    'app/Modules/Provisioning/Actions/CreateSignupCustomer.php' => 1,
    'app/Modules/Provisioning/Actions/ProvisionSite.php' => 2,
    'app/Modules/Tenancy/Actions/ChangeCustomerPlan.php' => 3,
    'app/Modules/Tenancy/Actions/SetSitePlan.php' => 1,
    'app/Modules/Tenancy/Console/BackfillSitePlans.php' => 2,
];

/** Names a website or a customer: the models, the tables, the usual variables and relations. */
const SITE_PLAN_OWNER = '~\b(?:Site|Tenant)\b|\$(?:site|sites|tenant|tenants|customer|customers|locked)\b|[\'"](?:public\.)?(?:sites|tenants)[\'"]|->(?:site|sites|tenant|tenants|customer)\b~';

/** A call that writes the array (or compact()) it is given: Eloquent and the query builder. */
const SITE_PLAN_WRITE_CALL = '~(?:->|::)\s*(?:update|updateQuietly|fill|forceFill|create|createQuietly|forceCreate|forceCreateQuietly|make|firstOrCreate|firstOrNew|updateOrCreate|createOrFirst|insert|insertGetId|insertOrIgnore|upsert|updateOrInsert)\s*\(~i';

/** Names another table whose rows carry a plan_id of their own: plan grants, sales items, AI economics and usage. */
const SITE_PLAN_OTHER = '~\b(?:PlanFeature|AiPlanEconomics|AiUsageEvent|AiTaskRoute|AiUsageDaily)\b|[\'"](?:plan_features|billing_items|ai_plan_economics|ai_usage_events|ai_task_routes|ai_usage_daily)[\'"]~';

/** Raw SQL that writes plan_id into sites or tenants. */
const SITE_PLAN_SQL = '~\b(?:update|insert\s+into|merge\s+into)\s+(?:only\s+)?(?:"?public"?\.)?"?(?:sites|tenants)\b[\s\S]*\bplan_id\b~i';

/**
 * The plan writes in a PHP source, as "rule @ line".
 *
 * @return list<string>
 */
function sitePlanWrites(string $code): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG]),
    ));

    // statements: split at ; and at a block's { } (so a closure's body is read statement by statement),
    // but not at an expression's braces: "{$x}" and "${x}" in a string, $o->{'x'}, ${'x'}, A::{'x'}
    $statements = [];
    $current = [];
    $braces = []; // for each open brace: whether it opened a block
    $prev = null;
    foreach ($tokens as $token) {
        $inExpression = $braces !== [] && end($braces) === false;
        $afterAccess = $prev !== null && ($prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) || $prev->text === '$');
        if ($token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) || ($token->text === '{' && ($inExpression || $afterAccess))) {
            $braces[] = false;
            $current[] = $token;
        } elseif ($token->text === '}' && $inExpression) {
            array_pop($braces);
            $current[] = $token;
        } elseif (in_array($token->text, [';', '{', '}'], true)) {
            if ($token->text === '{') {
                $braces[] = true;
            } elseif ($token->text === '}') {
                array_pop($braces);
            }
            $statements[] = $current;
            $current = [];
        } else {
            $current[] = $token;
        }
        $prev = $token;
    }
    $statements[] = $current;

    $hits = [];
    foreach ($statements as $statement) {
        $text = implode(' ', array_map(fn (PhpToken $t): string => $t->text, $statement));
        $owned = preg_match(SITE_PLAN_OWNER, $text) === 1;
        // a write on any object counts, unless the statement is about another plan-keyed table
        $anyObject = $owned || preg_match(SITE_PLAN_OTHER, $text) !== 1;
        $writes = $owned || ($anyObject && preg_match(SITE_PLAN_WRITE_CALL, $text) === 1);

        foreach ($statement as $i => $token) {
            $next = $statement[$i + 1] ?? null;
            $prev = $statement[$i - 1] ?? null;
            $isString = $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC]);

            if ($isString && preg_match(SITE_PLAN_SQL, $token->text) === 1) {
                $hits[] = "raw SQL @ {$token->line}";

                continue;
            }
            if (! $anyObject) {
                continue;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && trim($token->text, '\'"') === 'plan_id' && $next !== null && $next->is(T_DOUBLE_ARROW)) {
                if ($writes) {
                    $hits[] = "array key @ {$token->line}";
                }
            } elseif ($token->is(T_STRING) && strtolower($token->text) === 'compact' && ($next->text ?? '') === '(') {
                for ($j = $i + 2; isset($statement[$j]) && $statement[$j]->text !== ')'; $j++) {
                    if ($writes && $statement[$j]->is(T_CONSTANT_ENCAPSED_STRING) && trim($statement[$j]->text, '\'"') === 'plan_id') {
                        $hits[] = "compact @ {$token->line}";
                    }
                }
            } elseif ($token->is(T_STRING) && $token->text === 'plan_id' && $prev !== null && $prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && $next !== null && ($next->text === '=' || $next->is(T_COALESCE_EQUAL))) {
                $hits[] = "assignment @ {$token->line}";
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && trim($token->text, '\'"') === 'plan_id' && ($prev->text ?? '') === '{'
                && ($statement[$i - 2] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && ($next->text ?? '') === '}' && (($statement[$i + 2]->text ?? '') === '=' || ($statement[$i + 2] ?? null)?->is(T_COALESCE_EQUAL))) {
                $hits[] = "dynamic property @ {$token->line}";
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && trim($token->text, '\'"') === 'plan_id' && ($prev->text ?? '') === '['
                && ($next->text ?? '') === ']' && (($statement[$i + 2]->text ?? '') === '=' || ($statement[$i + 2] ?? null)?->is(T_COALESCE_EQUAL))) {
                $hits[] = "array access @ {$token->line}";
            } elseif ($token->is(T_STRING) && in_array(strtolower($token->text), ['setattribute', 'offsetset'], true) && ($statement[$i + 1]->text ?? '') === '('
                && ($statement[$i + 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING) && trim($statement[$i + 2]->text, '\'"') === 'plan_id') {
                $hits[] = "{$token->text} @ {$token->line}";
            } elseif ($token->is(T_STRING) && $token->text === 'plan' && $prev !== null && $prev->is(T_OBJECT_OPERATOR)
                && ($statement[$i + 1]->text ?? '') === '(' && ($statement[$i + 2]->text ?? '') === ')'
                && in_array(strtolower($statement[$i + 4]->text ?? ''), ['associate', 'dissociate'], true)) {
                $hits[] = "relation @ {$token->line}";
            }
        }
    }

    return $hits;
}

it('writes a website\'s or a customer\'s plan only in the three places that keep them in step', function (): void {
    $files = [];
    foreach ([app_path(), database_path('seeders'), base_path('routes')] as $root) {
        foreach (File::allFiles($root) as $file) {
            $files[] = $file->getPathname();
        }
    }
    $own = '2115_01_01_000100_index_and_validate_sites_plan_id.php';
    expect(File::exists(database_path('migrations/'.$own)))->toBeTrue();
    foreach (File::files(database_path('migrations')) as $file) {
        if (strcmp($file->getFilename(), $own) > 0) {
            $files[] = $file->getPathname();
        }
    }

    $found = [];
    $scanned = 0;
    foreach ($files as $path) {
        if (! str_ends_with($path, '.php')) {
            continue;
        }
        $scanned++;
        $hits = sitePlanWrites(File::get($path));
        if ($hits !== []) {
            $found[str_replace(base_path().'/', '', $path)] = count($hits);
        }
    }
    ksort($found);

    expect($scanned)->toBeGreaterThan(500)
        ->and($found)->toBe(SITE_PLAN_WRITERS);
});

it('catches each way of writing the plan', function (string $source): void {
    expect(sitePlanWrites("<?php\n".$source))->not->toBe([]);
})->with([
    'a bulk update of websites' => ["Site::query()->where('tenant_id', \$id)->update(['plan_id' => \$plan]);"],
    'a bulk update past the model' => ["DB::table('sites')->where('tenant_id', \$id)->update(['plan_id' => \$plan]);"],
    'a customer updated in bulk' => ["Tenant::query()->whereKey(\$id)->update(['plan_id' => \$plan]);"],
    'a website created with a plan' => ["Site::query()->create(['tenant_id' => \$t, 'plan_id' => \$plan]);"],
    'an instance update' => ["\$site->update(['plan_id' => \$plan]);"],
    'forceFill on a customer' => ["\$customer->forceFill(['plan_id' => \$plan])->save();"],
    'an assignment' => ["\$site->plan_id = \$plan;\n\$site->save();"],
    'setAttribute' => ["\$tenant->setAttribute('plan_id', \$plan);"],
    'the relation' => ['$site->plan()->associate($plan);'],
    'raw SQL on websites' => ["DB::update('update sites set plan_id = ? where tenant_id = ?', [\$p, \$t]);"],
    'raw SQL on customers' => ["DB::statement('UPDATE public.tenants SET plan_id = NULL');"],
    'raw SQL in a heredoc' => ["DB::statement(<<<'SQL'\n    insert into sites (tenant_id, plan_id) values (1, 2)\n    SQL);"],
    'an instance update under any name' => ["\$website->update(['plan_id' => \$plan]);"],
    'a quiet update under any name' => ["\$row->updateQuietly(['name' => \$n, 'plan_id' => \$plan]);"],
    'fill under any name' => ["\$row->fill(['plan_id' => \$plan])->save();"],
    'forceFill under any name' => ["\$row->forceFill(['plan_id' => \$plan])->save();"],
    'firstOrCreate under any name' => ["\$query->firstOrCreate(['name' => \$n], ['plan_id' => \$plan]);"],
    'compact' => ["\$row->update(compact('name', 'plan_id'));"],
    'an assignment under any name' => ['$row->plan_id = $plan;'],
    'setAttribute under any name' => ["\$row->setAttribute('plan_id', \$plan);"],
    'the relation under any name' => ['$row->plan()->dissociate();'],
    'inside a closure' => ["DB::transaction(function () use (\$id): void {\n    Site::withTrashed()->where('tenant_id', \$id)->toBase()->update(['plan_id' => null]);\n});"],
    'after a string with {$…} in it' => ["DB::table('sites')->insert(['name' => \"Web {\$n}\", 'plan_id' => \$p]);"],
    'after a string with ${…} in it' => ["\$row->update(['name' => \"Web \${n}\", 'plan_id' => \$p]);"],
    'after a dynamic property' => ["\$row->update(['name' => \$o->{\$k}, 'plan_id' => \$p]);"],
    'in a closure, after a string with {$…}' => ["DB::transaction(function () use (\$n, \$p): void {\n    DB::table('sites')->insert(['name' => \"Web {\$n->name}\", 'plan_id' => \$p]);\n});"],
    'array access' => ["\$site['plan_id'] = \$p;\n\$site->save();"],
    'array access under any name' => ["\$row['plan_id'] ??= \$p;"],
    'offsetSet' => ["\$row->offsetSet('plan_id', \$p);"],
    'a dynamic property' => ["\$site->{'plan_id'} = \$p;\n\$site->save();"],
    'a dynamic property in double quotes, by ??=' => ['$row->{"plan_id"} ??= $p;'],
    'a dynamic property through ?->' => ["\$row?->{'plan_id'} = \$p;"],
]);

it('lets reads and other tables\' plan columns through', function (string $source): void {
    expect(sitePlanWrites("<?php\n".$source))->toBe([]);
})->with([
    'a filter on websites' => ["Site::withTrashed()->where('plan_id', \$id)->exists();"],
    'a filter on customers' => ["Tenant::query()->whereIn('plan_id', \$ids)->count();"],
    'a read' => ['$plan = $site->plan_id;'],
    'a comparison' => ['if ($tenant->plan_id === $plan->id) { return; }'],
    'a select list' => ["Tenant::query()->select(['id', 'plan_id'])->get();"],
    'a sales item' => ["DB::table('billing_items')->insert(['code' => \$c, 'kind' => 'plan', 'plan_id' => \$id]);"],
    'a plan grant' => ["PlanFeature::query()->create(['plan_id' => \$id, 'feature_key' => \$k, 'value' => \$v]);"],
    'a raw read' => ["DB::select('select s.plan_id from sites s join tenants t on t.id = s.tenant_id');"],
    'a filter given as an array' => ["\$query->where(['plan_id' => \$id])->get();"],
    'a helper building a sales item' => ["\$id = \$this->item(\$code, ['kind' => 'plan', 'plan_id' => \$planId]);"],
    'a read by array access' => ["\$plan = \$site['plan_id'];"],
    'a comparison by array access' => ["if (\$row['plan_id'] === \$id) { return; }"],
    'a read by dynamic property' => ["\$plan = \$site->{'plan_id'};"],
    'a comparison by dynamic property' => ["if (\$row->{'plan_id'} === \$id) { return; }"],
    'an AI usage row' => ["AiUsageDaily::query()->upsert([['site_id' => \$s, 'plan_id' => \$p, 'words' => \$w]], ['site_id'], ['words']);"],
    'an AI task route' => ["DB::table('ai_task_routes')->insert(['task' => \$t, 'plan_id' => \$p]);"],
    'history rows' => ["TenantHistory::query()->create(['tenant_id' => \$customer->id, 'from_plan_id' => \$was, 'to_plan_id' => \$to]);"],
]);
