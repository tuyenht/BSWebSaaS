<?php

use App\Modules\Media\Support\SavedFileName;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\Legal\LegalDocumentFileKind;

it('writes a file name that no quote, separator, line break or hidden character can leave', function (string $name, string $value): void {
    expect(SavedFileName::header('attachment', $name, 'pdf'))->toBe($value);
})->with([
    'plain' => ['a.pdf', 'attachment; filename=a.pdf'],
    'a line break and a quote' => ["a\r\nX: \"1\".pdf", "attachment; filename=aX--1-.pdf; filename*=utf-8''aX%3A%20-1-.pdf"],
    'separators' => ['../a\\b.pdf', 'attachment; filename=..-a-b.pdf'],
    'Vietnamese letters' => ['Quyết định.pdf', "attachment; filename=Quyet-dinh.pdf; filename*=utf-8''Quy%E1%BA%BFt%20%C4%91%E1%BB%8Bnh.pdf"],
    'nothing left' => ["\u{202E}\t", 'attachment; filename=tep.pdf'],
]);

it('ends every saved name in an extension of the file\'s own type', function (string $name, string $type, string $value): void {
    expect(SavedFileName::header('attachment', $name, $type))->toBe($value);
})->with([
    'another type' => ['trang.html', 'pdf', 'attachment; filename=trang.html.pdf'],
    'two endings, the last another type' => ['a.pdf.exe', 'pdf', 'attachment; filename=a.pdf.exe.pdf'],
    'another type before a dot and a space' => ['a.exe. ', 'pdf', 'attachment; filename=a.exe.pdf'],
    'none' => ['quyetdinh', 'pdf', 'attachment; filename=quyetdinh.pdf'],
    'none, with Vietnamese letters' => ['Nội quy 2026', 'pdf', "attachment; filename=Noi-quy-2026.pdf; filename*=utf-8''N%E1%BB%99i%20quy%202026.pdf"],
    'an ending alone' => ['.pdf', 'pdf', 'attachment; filename=tep.pdf'],
    'no plain letter' => ['規程.pdf', 'pdf', "attachment; filename=tep.pdf; filename*=utf-8''%E8%A6%8F%E7%A8%8B.pdf"],
    'its own in capitals' => ['A.PDF', 'pdf', 'attachment; filename=A.PDF'],
    'another spelling of its own' => ['anh.jpeg', 'jpg', 'attachment; filename=anh.jpeg'],
    'a type nobody names' => ['tep.pdf', 'bin', 'attachment; filename=tep.pdf.bin'],
    'a very long name' => [str_repeat('a', 400).'.pdf', 'pdf', 'attachment; filename='.str_repeat('a', 150).'.pdf'],
]);

it('tells a file by its first bytes alone', function (string $head, ?string $kind): void {
    expect(LegalDocumentFileKind::sniff($head))->toBe($kind);
})->with([
    ['%PDF-1.7', 'application/pdf'], ["\xFF\xD8\xFF\xDB", 'image/jpeg'], ["\x89PNG\r\n\x1A\n", 'image/png'], ['RIFF....WEBPVP8 ', 'image/webp'],
    ['RIFF....WAVEfmt ', null], [' %PDF-1.7', null], ['<svg xmlns=', null], ['', null],
]);

it('counts every change of a document\'s files as a change of its public page', function (string $sql): void {
    expect(EdgeCachePurges::writesPublicTable($sql))->toBeTrue();
})->with([
    'attached' => 'insert into "mediables" ("media_id") values (?)',
    'moved in the list' => 'update "mediables" set "sort_order" = ?',
    'taken off' => 'delete from "mediables" where "id" = ?',
    'sent to the Trash, taken back or replaced' => 'update "media" set "deleted_at" = ?',
    'deleted for good' => 'delete from "media" where "id" = ?',
]);
