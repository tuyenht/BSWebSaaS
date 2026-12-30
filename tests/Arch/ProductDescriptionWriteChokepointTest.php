<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Tests\Fixtures\ModelWriteBypasses;

/*
 * A product description is cleaned on write by the cast on product_translations.description and
 * product_translation_drafts.description (CleanDescription), and printed on the product page as it is
 * stored. The cast runs only when the write goes through the model, so the writes that skip it and name
 * the column are banned here (ModelWriteBypasses, a coarse tripwire). ProductDescriptionCleaningTest proves
 * the roads through the model store clean HTML.
 */

/**
 * The banned description writes in a PHP source, as "rule @ line".
 *
 * @return list<string>
 */
function productDescriptionBypasses(string $source): array
{
    return (new ModelWriteBypasses(
        tables: '(?:product_translations|product_translation_drafts)',
        columns: 'description',
        models: 'ProductTranslation|ProductTranslationDraft',
        relations: 'translations|translationDrafts',
        collection: 'translations',
        columnAware: true,
    ))->find($source);
}

it('writes a product description only through the model and its cleaning cast', function (): void {
    $violations = [];
    $scanned = 0;
    foreach ([app_path(), database_path('seeders'), database_path('migrations')] as $root) {
        foreach (File::allFiles($root) as $file) {
            if (! str_ends_with($file->getPathname(), '.php')) {
                continue;
            }
            $scanned++;
            $source = File::get($file->getPathname());
            // the description of a category (taxonomy_translations): plain text, another table
            if ($file->getFilename() === 'SeedMeasurementSite.php') {
                $source = str_replace('$all->translations()->where(\'locale\', $locale)->update([\'description\'', '$all->words([\'description\'', $source);
            }
            foreach (productDescriptionBypasses($source) as $hit) {
                $violations[] = str_replace(base_path().'/', '', $file->getPathname()).": {$hit}";
            }
        }
    }

    expect($scanned)->toBeGreaterThan(500)->and($violations)->toBe([]);
});

it('catches each banned way of writing a description', function (string $source): void {
    expect(productDescriptionBypasses("<?php\n".$source))->not->toBe([]);
})->with([
    'DB::table update' => "DB::table('product_translations')->where('id', \$id)->update(['description' => \$html]);",
    'DB::table insert' => "DB::table('product_translation_drafts')->insert(['product_id' => 1, 'description' => \$html]);",
    'raw SQL' => "DB::update('UPDATE product_translations SET description = ? WHERE id = ?', [\$html, \$id]);",
    'model bulk update' => "ProductTranslation::query()->where('product_id', \$id)->update(['description' => \$html]);",
    'relation bulk update' => "\$product->translations()->update(['description' => \$html]);",
    'DB::table insert of a spread row' => "DB::table('product_translations')->insert([...\$row]);",
    'DB::table insert of a row put together' => "DB::table('product_translations')->insert([\$row + ['locale' => 'vi']]);",
    'DB::table insert of a literal and a row' => "DB::table('product_translations')->insert(['locale' => 'vi'] + \$row);",
    'DB::table insert of mapped rows' => "DB::table('product_translations')->insert(array_map(\$row, \$rows));",
    'DB::table update of a spread' => "DB::table('product_translations')->where('id', 1)->update([...\$words]);",
    'DB::table updateOrInsert of kept values' => "DB::table('product_translations')->updateOrInsert(['id' => 1], \$words);",
    'DB::table insert of a cast row' => "DB::table('product_translations')->insert((array) \$row);",
    'DB::table update of a computed column' => "DB::table('product_translations')->where('id', 1)->update(['name' => 'a', \$column => \$html]);",
    'model bulk update of a spread' => 'ProductTranslation::query()->whereKey(1)->update([...$words]);',
    'model bulk update of a literal and a row' => "ProductTranslation::query()->whereKey(1)->update(['name' => 'a'] + \$words);",
    'raw attributes' => "\$translation->setRawAttributes(['description' => \$html] + \$translation->getAttributes());",
]);

it('lets the model roads and the other columns through', function (string $source): void {
    expect(productDescriptionBypasses("<?php\n".$source))->toBe([]);
})->with([
    'relation create' => "\$product->translations()->create(['locale' => 'vi', 'description' => \$html]);",
    'instance update' => "\$translation->update(['description' => \$html]);",
    'updateOrCreate' => "ProductTranslationDraft::query()->updateOrCreate(['product_id' => 1], ['description' => \$html]);",
    'two arrays written out' => "ProductTranslation::query()->whereKey(1)->update(['name' => 'a'] + (\$moved ? ['slug' => 'b'] : []));",
    'the change mark' => "ProductTranslation::query()->whereIn('product_id', \$ids)->update(['content_changed_at' => \$at]);",
]);
