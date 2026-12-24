<?php

use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Billing\Support\TransferQr;
use App\Modules\Shared\Billing\TransferInstructions;

/*
 * The QR image of a transfer (TransferQr): shapes a page can print as they are, with no text, script or link in them.
 */

it('draws a transfer as shapes only', function (): void {
    $text = VietQrPayload::forTransfer(new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 110_000, 'BS HAND2345'));
    $svg = TransferQr::svg($text);

    $document = new DOMDocument;
    expect($document->loadXML($svg))->toBeTrue()
        ->and($document->documentElement?->nodeName)->toBe('svg')
        ->and(trim((string) $document->documentElement?->textContent))->toBe('')
        ->and($svg)->not->toContain('HAND2345')->not->toContain('0123456789');

    $names = [];
    $attributes = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        $names[] = $element->nodeName;
        foreach ($element->attributes ?? [] as $attribute) {
            $attributes[] = $attribute->nodeName;
        }
    }
    expect(array_values(array_diff(array_unique($names), ['svg', 'rect', 'g', 'path'])))->toBe([])
        ->and(array_filter($attributes, fn (string $name): bool => str_starts_with($name, 'on') || str_contains($name, 'href')))->toBe([]);
});

it('draws another image for another transfer', function (): void {
    $of = fn (int $vnd): string => TransferQr::svg(VietQrPayload::forTransfer(new TransferInstructions('970436', '0123456789', 'Bảo Sơn', $vnd, 'HAND2345')));

    expect($of(110_000))->toBe($of(110_000))->not->toBe($of(110_001));
});
