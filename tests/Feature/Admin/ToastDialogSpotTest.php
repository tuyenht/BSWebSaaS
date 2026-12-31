<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

/*
 * A toast never covers a dialog's buttons (on a phone a question is a sheet from the bottom whose «Ở lại»
 * sat right under the toast). Every message box tells resources/js/admin-toast-spot.js it is on the screen,
 * which lifts the toast above the dialog (--toast-over), sets it beside the dialog or puts it under, except
 * over a drawer, a working panel: there it stands above the footer's buttons, or stays in sight. The
 * placement itself is measured in the browser (tests/js/admin-toast-spot.test.mjs).
 */

it('lets every toast box tell the placement it is on the screen, in each of its forms', function (string $blade): void {
    $html = Blade::render($blade);

    expect($html)->toContain('data-toast-spot')
        ->and($html)->toContain('var(--toast-over,0px))]')
        ->and($html)->toContain('window.bsToastSpot?.watch(this.spot)')
        ->and($html)->toContain('window.bsToastSpot?.unwatch(this.spot)');
})->with([
    'success (timed)' => ['<x-bs-admin::toast message="Đã lưu" dismiss="closeToast" />'],
    'error (stays until closed)' => ['<x-bs-admin::toast message="Không lưu được" tone="error" dismiss="closeToast" />'],
    'raised over a bulk bar' => ['<x-bs-admin::toast message="Đã chuyển" dismiss="closeToast" raised />'],
    'kept in the browser' => ['<x-bs-admin::toast state="msg" dismiss="closeMsg" />'],
]);

it('keeps a timed toast\'s timer stopped while it lies under a dialog, whatever the pointer or the focus does', function (string $blade): void {
    $html = Blade::render($blade);

    // the placement starts it again (and only it) once the toast is back in sight
    expect($html)->toContain("release() { if (this.\$el.closest('[data-spot=under]')) { this.\$el._spotHeld = true; return }");
})->with([
    'success (timed)' => ['<x-bs-admin::toast message="Đã lưu" dismiss="closeToast" />'],
    'kept in the browser' => ['<x-bs-admin::toast state="msg" dismiss="closeMsg" />'],
]);

it('marks the drawer as a working panel and its footer as the buttons a toast stands clear of', function (): void {
    $html = Blade::render('<x-bs-admin::drawer title="Sửa" close="closePanel"><p>Nội dung</p><x-slot:footer><button type="button">Lưu</button></x-slot:footer></x-bs-admin::drawer>');

    expect($html)->toContain('data-bs-modal data-toast-keep')
        ->and(substr_count($html, 'data-toast-foot'))->toBe(1)
        ->and($html)->toMatch('/<div data-toast-foot [^>]*>\\s*<button type="button">Lưu<\\/button>/');
});

it('leaves the footer mark out of a drawer without a footer', function (): void {
    $html = Blade::render('<x-bs-admin::drawer title="Xem" close="closePanel"><p>Nội dung</p></x-bs-admin::drawer>');

    expect($html)->not->toContain('data-toast-foot');
});

it('loads the placement with the admin script on every screen', function (): void {
    $app = (string) file_get_contents(resource_path('js/app.js'));

    expect($app)->toContain("import './admin-toast-spot.js';");
});

it('gives an error a red edge and icon only where the screen asks for it', function (): void {
    expect(Blade::render('<x-bs-admin::toast message="Lỗi" tone="error" marked dismiss="closeToast" />'))
        ->toContain('border-l-4 border-toast-danger')->toContain('text-toast-danger')
        ->and(Blade::render('<x-bs-admin::toast message="Lỗi" tone="error" dismiss="closeToast" />'))->not->toContain('toast-danger')
        ->and(Blade::render('<x-bs-admin::toast message="Đã lưu" marked dismiss="closeToast" />'))->not->toContain('toast-danger');
});

it('marks every bar of buttons stuck to the bottom of an admin page as one a toast stands clear of', function (): void {
    $bars = 0;
    foreach (File::allFiles(app_path('Modules/Admin/resources/views')) as $file) {
        $blade = $file->getContents();
        preg_match_all('/class(?:="|\' => \'|\(\[\s*\')([^"\n]*)/', $blade, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[1] as [$classes, $at]) {
            $stuck = preg_match('/(?<![\w:-])sticky\b/', $classes) && preg_match('/(?<![\w:-])bottom-\d/', $classes);
            if (! $stuck && ! preg_match('/lt:sticky .*lt:bottom-\d|(?<![\w-])ped-bbar/', $classes)) {
                continue;
            }
            $bars++;
            $before = substr($blade, 0, $at);
            expect(str_contains(substr($before, (int) strrpos($before, '<div')), 'data-toast-clear'))->toBeTrue($file->getRelativePathname());
        }
    }

    expect($bars)->toBeGreaterThanOrEqual(11);
});
