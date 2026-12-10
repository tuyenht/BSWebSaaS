<?php

use Illuminate\Support\Facades\File;

/*
 * A plan value only the sales catalog writes (FeatureRegistry::internal(): the AI per-website switch)
 * is written through SetPlanFeatures::handle() with `internal` set, and only Billing may set it: every
 * other caller (a hand-set plan's save, a copy, the console) leaves stored internal values alone and is
 * refused one that differs. Nothing at runtime knows who the caller is, so this scan does: it reads
 * app/, the seeders and routes/ from PHP tokens and counts a call of handle() on SetPlanFeatures (through
 * app()/resolve()/new, a variable or property typed SetPlanFeatures, or a variable given one) whose
 * `internal` argument, by name or third in place, is anything but `false`, or that spreads its arguments
 * (`...$args` may hold it); a name the action is imported under (`use … as X`) counts as the action. A
 * coarse tripwire: it sees
 * the literal spellings only, and proves below that it catches each of them.
 */

/** Where `internal` may be set: the sales catalog's own files, and how many calls each makes. */
const PLAN_INTERNAL_WRITERS = [
    'app/Modules/Billing/Actions/SavePlanComposition.php' => 1,
    'app/Modules/Billing/Support/PlanComposition.php' => 1,
];

/**
 * The calls in a PHP source that set `internal`, as "line".
 *
 * @return list<string>
 */
function planInternalWrites(string $code): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG]),
    ));
    $named = fn (PhpToken $t): bool => $t->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
        && preg_match('~(?:^|\\\\)SetPlanFeatures$~', $t->text) === 1;
    // a name the action is imported under: `use …\SetPlanFeatures as Writer;`
    $aliases = [];
    foreach ($tokens as $i => $token) {
        if ($named($token) && ($tokens[$i + 1] ?? null)?->is(T_AS) && ($tokens[$i + 2] ?? null)?->is(T_STRING)) {
            $aliases[] = strtolower($tokens[$i + 2]->text);
        }
    }
    $isAction = fn (PhpToken $t): bool => $named($t) || ($t->is(T_STRING) && in_array(strtolower($t->text), $aliases, true));

    // names that hold the action: a typed parameter or property ($x), or a variable given it in a statement
    $held = [];
    foreach ($tokens as $i => $token) {
        if ($isAction($token) && ($tokens[$i + 1] ?? null)?->is(T_VARIABLE)) {
            $held[] = $tokens[$i + 1]->text;
        }
        if ($token->is(T_VARIABLE) && ($tokens[$i + 1]->text ?? '') === '=') {
            for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                if ($isAction($tokens[$j])) {
                    $held[] = $token->text;

                    break;
                }
            }
        }
    }

    $hits = [];
    foreach ($tokens as $i => $token) {
        if (! ($token->is(T_STRING) && strtolower($token->text) === 'handle' && ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
            && ($tokens[$i + 1]->text ?? '') === '(')) {
            continue;
        }

        // the receiver before `->handle(`
        $k = $i - 2;
        $before = $tokens[$k] ?? null;
        $receiver = false;
        if ($before !== null && $before->is(T_VARIABLE)) {
            $receiver = in_array($before->text, $held, true);
        } elseif ($before !== null && $before->is(T_STRING) && ($tokens[$k - 1] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$k - 2]->text ?? '') === '$this') {
            $receiver = in_array('$'.$before->text, $held, true);
        } elseif ($before !== null && $before->text === ')') {
            // app(SetPlanFeatures::class), resolve(…), (new SetPlanFeatures): the group and the call before it
            $depth = 0;
            for ($j = $k; $j >= 0; $j--) {
                $depth += match ($tokens[$j]->text) {
                    ')' => 1,
                    '(' => -1,
                    default => 0,
                };
                if ($isAction($tokens[$j])) {
                    $receiver = true;
                }
                if ($depth === 0) {
                    break;
                }
            }
        }
        if (! $receiver) {
            continue;
        }

        // the arguments, split at the top level
        $args = [[]];
        $depth = 0;
        for ($j = $i + 2; isset($tokens[$j]); $j++) {
            $text = $tokens[$j]->text;
            if (in_array($text, ['(', '[', '{'], true) || $tokens[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                $args[] = [];

                continue;
            }
            $args[array_key_last($args)][] = $tokens[$j];
        }

        foreach ($args as $n => $arg) {
            // spread arguments (`...$args`) may hold `internal` anywhere: counted as setting it
            if (($arg[0] ?? null)?->is(T_ELLIPSIS) === true) {
                $hits[] = (string) $token->line;

                break;
            }
            $named = count($arg) > 2 && $arg[0]->is(T_STRING) && $arg[1]->text === ':';
            $internal = $named ? strtolower($arg[0]->text) === 'internal' : $n === 2;
            $value = implode('', array_map(fn (PhpToken $t): string => $t->text, $named ? array_slice($arg, 2) : $arg));
            if ($internal && strtolower($value) !== 'false') {
                $hits[] = (string) $token->line;
            }
        }
    }

    return $hits;
}

it('lets only the sales catalog write a plan\'s internal values', function (): void {
    $found = [];
    $scanned = 0;
    foreach ([app_path(), database_path('seeders'), base_path('routes')] as $root) {
        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $hits = planInternalWrites(File::get($file->getPathname()));
            if ($hits !== []) {
                $found[str_replace(base_path().'/', '', $file->getPathname())] = count($hits);
            }
        }
    }
    ksort($found);

    expect($scanned)->toBeGreaterThan(500)
        ->and($found)->toBe(PLAN_INTERNAL_WRITERS);
});

it('catches each way of setting internal', function (string $source): void {
    expect(planInternalWrites("<?php\n".$source))->not->toBe([]);
})->with([
    'by name through app()' => ['app(SetPlanFeatures::class)->handle($plan, $table, internal: true);'],
    'third in place' => ['app(SetPlanFeatures::class)->handle($plan, $table, true);'],
    'a variable' => ['app(SetPlanFeatures::class)->handle($plan, $table, internal: $flag);'],
    'through resolve()' => ['resolve(SetPlanFeatures::class)->handle($id, $t, internal: true);'],
    'fully qualified' => ['app(\App\Modules\Tenancy\Actions\SetPlanFeatures::class)->handle($id, $t, true);'],
    'a new instance' => ['(new SetPlanFeatures)->handle($id, $t, internal: true);'],
    'a typed parameter' => ["function f(SetPlanFeatures \$set): void {\n    \$set->handle(\$id, ['a' => 1], internal: true);\n}"],
    'a promoted property' => ["final class X {\n    public function __construct(private SetPlanFeatures \$writer) {}\n    public function y(): void { \$this->writer->handle(1, [], true); }\n}"],
    'a variable given it' => ["\$w = app(SetPlanFeatures::class);\n\$w->handle(1, [], internal: true);"],
    'nullsafe' => ['$set?->handle(1, [], true); function g(?SetPlanFeatures $set): void {}'],
    'after an array argument' => ["app(SetPlanFeatures::class)->handle(\$id, ['a' => f(1, 2), 'b' => [3, 4]], true);"],
    'spread arguments' => ['app(SetPlanFeatures::class)->handle(...$args);'],
    'spread after the table' => ['app(SetPlanFeatures::class)->handle($id, $t, ...$more);'],
    'an aliased import' => ["use App\\Modules\\Tenancy\\Actions\\SetPlanFeatures as Writer;\napp(Writer::class)->handle(\$id, \$t, internal: true);"],
    'a parameter typed with the alias' => ["use App\\Modules\\Tenancy\\Actions\\SetPlanFeatures as Writer;\nfunction f(Writer \$w): void {\n    \$w->handle(1, [], true);\n}"],
]);

it('lets every other call through', function (string $source): void {
    expect(planInternalWrites("<?php\n".$source))->toBe([]);
})->with([
    'a whole table' => ['app(SetPlanFeatures::class)->handle($plan, $grants);'],
    'internal off by name' => ['app(SetPlanFeatures::class)->handle($plan, $grants, internal: false);'],
    'internal off in place' => ['app(SetPlanFeatures::class)->handle($plan, $grants, false);'],
    'another action with three arguments' => ['app(ChangeCustomerPlan::class)->handle($customer, $plan, $reason);'],
    'a variable of another action' => ["function f(ChangeCustomerPlan \$change): void {\n    \$change->handle(\$c, \$p, true);\n}"],
    'an alias of another action' => ["use App\\Modules\\Tenancy\\Actions\\ChangeCustomerPlan as SetPlanFeaturesNot;\napp(SetPlanFeaturesNot::class)->handle(\$c, \$p, true);"],
    'a table that names internal' => ["app(SetPlanFeatures::class)->handle(\$plan, ['internal' => true, 'x' => f(a: 1, b: 2, c: 3)]);"],
]);
