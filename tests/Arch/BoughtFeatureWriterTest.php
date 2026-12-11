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
