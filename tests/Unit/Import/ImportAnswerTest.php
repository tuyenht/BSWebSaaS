<?php

use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Enums\ImportedKind;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Enums\ImportProblem;

/*
 * What an import answers for a program, and what an item says of itself: the codes are a contract with the
 * programs that read them, so a renamed one fails here.
 */

it('keeps the codes other programs read', function (): void {
    expect(array_column(ImportProblem::cases(), 'value'))->toBe([
        'already_here', 'source_changed', 'draft_in_trash', 'draft_deleted', 'parent_missing', 'translation_missing', 'language_mismatch', 'language_off',
        'entry_live', 'leftover_codes', 'category_invalid', 'pictures_missing', 'fields_invalid', 'plan_full',
        'file_in_trash', 'type_refused', 'too_large', 'not_found', 'fetch_failed', 'storage_full', 'forbidden', 'website_closed', 'not_reached', 'connection_lost', 'fault',
    ]);
});

it('keeps the code of a trial\'s answer, and drops what the trial undid', function (): void {
    $refused = new ImportItemResult(1, 'https://old.example/a', ImportOutcome::Failed, 'Câu', 'item', null, ImportProblem::FieldsInvalid);
    $undone = $refused->undone();

    expect([$undone->code, $undone->problem, $undone->itemUlid])->toBe([ImportProblem::FieldsInvalid, 'Câu', null]);
});

it('takes only a SHA-256 in lower-case hex digits for the hash of the old text', function (string $hash): void {
    expect(fn () => new ImportedEntry(ImportedKind::Page, 'vi', 'https://old.example/a', 'A', sourceHash: $hash))->toThrow(InvalidArgumentException::class);
})->with(['', 'abc', strtoupper(hash('sha256', 'a')), hash('sha256', 'a')."\n"]);

it('is one more language only when it names the other one', function (?string $of, bool $adds): void {
    expect((new ImportedEntry(ImportedKind::Page, 'vi', 'https://old.example/a', 'A', translationOf: $of))->addsLanguage())->toBe($adds);
})->with([[null, false], [' ', false], ['https://old.example/b', true]]);
