<?php

use Illuminate\Support\Facades\File;

/*
 * A website's value of a key that holds only what the customer pays for (FeatureRegistry::bought, the
 * `*.extra` keys) is written by the paid plan alone: OverrideSiteFeature::handle() refuses it to everyone, and
 * only SyncSiteFeatures calls platformWrite(), the path that takes it. The release one-off that moves the
 * gifts written there before (billing:move-gift-languages) is the only caller of moveHandValue(). Nothing at
 * runtime knows who the caller is, so this scan does: it reads app/, the seeders and routes/ from PHP tokens
 * and counts each call of the two methods (`->name(`, `?->name(`, `::name(`, a first-class callable) and each
 * string naming one (a callable array). A coarse tripwire: it sees the literal spellings only, and proves
 * below that it catches each of them.
 */

/** Where each method may be called, and how many calls each file makes. */
const BOUGHT_FEATURE_WRITERS = [
    'moveHandValue' => ['app/Modules/Billing/Console/MoveGiftLanguages.php' => 1],
    'platformWrite' => ['app/Modules/Tenancy/Actions/SyncSiteFeatures.php' => 2],
];

/**
 * The lines of a PHP source that call $method or name it in a string.
 *
 * @return list<int>
 */
function boughtWriterCalls(string $code, string $method): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG]),
    ));

    $hits = [];
    foreach ($tokens as $i => $token) {
        if ($token->is(T_CONSTANT_ENCAPSED_STRING) && strtolower(trim($token->text, '\'"')) === strtolower($method)) {
            $hits[] = $token->line;

            continue;
        }
        if ($token->is(T_STRING) && strtolower($token->text) === strtolower($method)
            && ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
            && ($tokens[$i + 1]->text ?? '') === '(') {
            $hits[] = $token->line;
        }
    }

    return $hits;
}

it('lets only the paid plan write a bought key, and only the release one-off move a gift out of it', function (): void {
    $found = [];
    $scanned = 0;
    foreach ([app_path(), database_path('seeders'), base_path('routes')] as $root) {
        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $code = File::get($file->getPathname());
            foreach (array_keys(BOUGHT_FEATURE_WRITERS) as $method) {
                $hits = boughtWriterCalls($code, $method);
                if ($hits !== []) {
                    $found[$method][str_replace(base_path().'/', '', $file->getPathname())] = count($hits);
                }
            }
        }
    }
    ksort($found);

    expect($scanned)->toBeGreaterThan(500)
        ->and($found)->toBe(BOUGHT_FEATURE_WRITERS);
});

/*
 * What a website's paid plan gives it reaches its feature values through one path: SiteComposition is the
 * only code that names SyncSiteFeatures (the platform's write under SiteComposition::REASON), and the only
 * code that applies a plan inside the website's tenancy (applyInTenancy()) is a payment, ApplyPaidCheckout
 * (a first plan, and a plan change paid mid-period), the period roll, RollPeriod (a paid renewal's next
 * period, and a plan ended at its period end or unpaid), and a staff change applied now with a reason and an Audit
 * line, ChangeSitePlanNow (no money).
 */
const PAID_PLAN_WRITERS = [
    'SyncSiteFeatures' => ['app/Modules/Billing/Support/SiteComposition.php' => 2, 'app/Modules/Tenancy/Actions/SyncSiteFeatures.php' => 1],
    'applyInTenancy' => ['app/Modules/Billing/Actions/ApplyPaidCheckout.php' => 2, 'app/Modules/Billing/Actions/ChangeSitePlanNow.php' => 1,
        'app/Modules/Billing/Actions/RollPeriod.php' => 2],
];

/**
 * The lines of a PHP source that name the class $class in code (an import, a type, `::class`, `new`, a
 * declaration), comments left out.
 *
 * @return list<int>
 */
function paidPlanClassNames(string $code, string $class): array
{
    $hits = [];
    foreach (PhpToken::tokenize($code) as $token) {
        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            && strtolower(substr(strrchr('\\'.$token->text, '\\') ?: '', 1)) === strtolower($class)) {
            $hits[] = $token->line;
        }
    }

    return $hits;
}

it('lets a paid plan reach a website\'s feature values through SiteComposition alone, applied in the website\'s tenancy by a payment or the period roll', function (): void {
    $found = [];
    foreach ([app_path(), database_path('seeders'), base_path('routes')] as $root) {
        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = File::get($file->getPathname());
            $path = str_replace(base_path().'/', '', $file->getPathname());
            $classes = count(paidPlanClassNames($code, 'SyncSiteFeatures'));
            if ($classes > 0) {
                $found['SyncSiteFeatures'][$path] = $classes;
            }
            $calls = count(boughtWriterCalls($code, 'applyInTenancy'));
            if ($calls > 0) {
                $found['applyInTenancy'][$path] = $calls;
            }
        }
    }
    ksort($found);
    foreach ($found as &$files) {
        ksort($files);
    }

    expect($found)->toBe(PAID_PLAN_WRITERS)
        ->and(paidPlanClassNames("<?php\nuse A\\B\\SyncSiteFeatures;\n// SyncSiteFeatures\n\$x = app(\\A\\SyncSiteFeatures::class);", 'SyncSiteFeatures'))->toBe([2, 4]);
});

it('catches each way of calling a writer', function (string $source): void {
    expect(boughtWriterCalls("<?php\n".$source, 'platformWrite'))->not->toBe([]);
})->with([
    'through app()' => ["app(OverrideSiteFeature::class)->platformWrite('locales.extra', 3, 'x');"],
    'a property' => ['$this->override->platformWrite($key, $value, $reason);'],
    'nullsafe' => ['$override?->platformWrite($key, null, $reason);'],
    'a first-class callable' => ['$write = $override->platformWrite(...);'],
    'a callable array' => ["call_user_func([\$override, 'platformWrite'], 'locales.extra', 1, 'x');"],
    'another case' => ['$override->PlatformWrite($key, 1, $r);'],
]);

it('lets every other call through', function (string $source): void {
    expect(boughtWriterCalls("<?php\n".$source, 'platformWrite'))->toBe([]);
})->with([
    'the write path for everyone' => ["app(OverrideSiteFeature::class)->handle('locales.gift', 3, 1, 'Tặng');"],
    'the definition' => ['final class X { public function platformWrite(string $key): void {} }'],
    'a comment' => ['// OverrideSiteFeature::platformWrite() is the platform\'s own'],
]);
