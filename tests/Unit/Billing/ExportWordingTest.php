<?php

declare(strict_types=1);

use App\Modules\Billing\Support\IncludedFeatureStates;

it('words the free export of the standalone copy as still coming for as long as the export does not run', function (): void {
    $data = json_decode((string) file_get_contents(__DIR__.'/../../../database/seeders/data/billing-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
    $lines = collect($data['services'])->flatMap(fn (array $service): array => [
        ...$service['text']['vi']['benefits'] ?? [],
        ...$service['text']['en']['benefits'] ?? [],
    ])->filter(fn (string $line): bool => str_contains($line, 'Excel'));

    expect($lines)->toHaveCount(2);

    foreach ($lines as $line) {
        expect((bool) preg_match('/\(sắp có\)|\(coming soon\)/u', $line))->toBe(IncludedFeatureStates::runs('feature.export') === false);
    }
});
