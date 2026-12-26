<?php

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;

/*
 * <x-bs-admin::switch> is the admin's one on/off switch: the bare track, or the whole row as the
 * control. The screen keeps the name, the state words and the reason for a lock.
 */

function switchComponentButton(string $blade, array $data = []): Element
{
    $dom = HTMLDocument::createFromString('<!DOCTYPE html><body>'.Blade::render($blade, $data), LIBXML_NOERROR);
    $buttons = $dom->querySelectorAll('button');
    expect($buttons->length)->toBe(1);

    return $buttons->item(0);
}

it('draws an on and an off switch as a button with the switch role', function (bool $on, string $aria): void {
    $button = switchComponentButton('<x-bs-admin::switch :checked="$on" aria-label="Bật" />', ['on' => $on]);

    expect($button->getAttribute('type'))->toBe('button')
        ->and($button->getAttribute('role'))->toBe('switch')
        ->and($button->getAttribute('aria-checked'))->toBe($aria)
        ->and($button->getAttribute('class'))->toBe('switch hit-area')
        ->and($button->hasAttribute('disabled'))->toBeFalse()
        ->and($button->hasAttribute('aria-disabled'))->toBeFalse()
        ->and(trim($button->textContent))->toBe('');
})->with([
    'on' => [true, 'true'],
    'off' => [false, 'false'],
]);

it('is off when nothing says otherwise', function (): void {
    expect(switchComponentButton('<x-bs-admin::switch />')->getAttribute('aria-checked'))->toBe('false');
});

it('locks a disabled switch and sends no click', function (): void {
    $blade = '<x-bs-admin::switch :checked="true" :disabled="$locked" wire:click.prevent="toggle" wire:target="toggle" />';
    $locked = switchComponentButton($blade, ['locked' => true]);
    $open = switchComponentButton($blade, ['locked' => false]);

    expect($locked->hasAttribute('disabled'))->toBeTrue()
        ->and($locked->getAttribute('aria-disabled'))->toBe('true')
        ->and($locked->getAttribute('aria-checked'))->toBe('true')
        ->and($locked->hasAttribute('wire:click.prevent'))->toBeFalse()
        ->and($locked->getAttribute('wire:target'))->toBe('toggle')
        ->and($open->hasAttribute('disabled'))->toBeFalse()
        ->and($open->getAttribute('wire:click.prevent'))->toBe('toggle');
});

it('prints the state, then what the screen gave, then the lock, one space apart', function (): void {
    $blade = '<x-bs-admin::switch :checked="false" :disabled="$locked" aria-labelledby="name" />';

    expect(Blade::render($blade, ['locked' => false]))->toContain(' role="switch" aria-checked="false" aria-labelledby="name"></button>')
        ->and(Blade::render($blade, ['locked' => true]))->toContain(' role="switch" aria-checked="false" aria-labelledby="name" disabled aria-disabled="true"></button>');
});

it('lets a screen mark a switch it keeps clickable to explain a lock', function (): void {
    $button = switchComponentButton('<x-bs-admin::switch aria-disabled="true" wire:click="explain" />');

    expect($button->getAttribute('aria-disabled'))->toBe('true')
        ->and($button->getAttribute('wire:click'))->toBe('explain')
        ->and($button->hasAttribute('disabled'))->toBeFalse();
});

it('keeps a locked switch in the keyboard order, dimmed, and sends no click', function (): void {
    $blade = '<x-bs-admin::switch :checked="false" :locked="$locked" wire:click="toggle" aria-describedby="why" />';
    $locked = switchComponentButton($blade, ['locked' => true]);
    $open = switchComponentButton($blade, ['locked' => false]);

    expect($locked->getAttribute('aria-disabled'))->toBe('true')
        ->and($locked->hasAttribute('disabled'))->toBeFalse()
        ->and($locked->hasAttribute('wire:click'))->toBeFalse()
        ->and($locked->getAttribute('aria-describedby'))->toBe('why')
        ->and($locked->getAttribute('class'))->toBe('switch hit-area aria-disabled:cursor-not-allowed aria-disabled:opacity-60')
        ->and($open->hasAttribute('aria-disabled'))->toBeFalse()
        ->and($open->getAttribute('wire:click'))->toBe('toggle')
        ->and($open->getAttribute('class'))->toBe('switch hit-area');
});

it('writes the lock once when the screen marks a locked switch itself', function (): void {
    $html = Blade::render('<x-bs-admin::switch :disabled="true" aria-disabled="true" />');

    expect(substr_count($html, 'aria-disabled'))->toBe(1);
});

it('makes the whole row the control, with the slot as its words', function (): void {
    $button = switchComponentButton('<x-bs-admin::switch row :checked="true"><span class="w">Mở {{ $what }}</span></x-bs-admin::switch>', ['what' => 'tab mới']);

    expect($button->getAttribute('class'))->toBe('switch-row')
        ->and($button->getAttribute('role'))->toBe('switch')
        ->and($button->querySelector('span.w')?->textContent)->toBe('Mở tab mới');
});

it('passes the other attributes through, escaped once', function (): void {
    $button = switchComponentButton(
        '<x-bs-admin::switch id="sw" class="extra" data-guide="row-switch" wire:key="k-1" :aria-label="$name" title="{{ $name }}"'
        .' aria-labelledby="sw-l" wire:click="toggle({{ \Illuminate\Support\Js::from($key) }})" />',
        ['name' => 'Tom & "Jerry"', 'key' => "a'b"],
    );

    expect($button->getAttribute('id'))->toBe('sw')
        ->and($button->getAttribute('class'))->toBe('switch hit-area extra')
        ->and($button->getAttribute('data-guide'))->toBe('row-switch')
        ->and($button->getAttribute('wire:key'))->toBe('k-1')
        ->and($button->getAttribute('aria-label'))->toBe('Tom & "Jerry"')
        ->and($button->getAttribute('title'))->toBe('Tom & "Jerry"')
        ->and($button->getAttribute('aria-labelledby'))->toBe('sw-l')
        ->and($button->getAttribute('wire:click'))->toBe("toggle('a\\u0027b')");
});

it('prints no static state over a state that lives in Alpine', function (string $attribute, string $name): void {
    $button = switchComponentButton('<x-bs-admin::switch row '.$attribute.'="on" x-on:click="on = ! on">Tự thêm</x-bs-admin::switch>');

    expect($button->getAttribute($name))->toBe('on')
        ->and($button->hasAttribute('aria-checked'))->toBeFalse()
        ->and($button->getAttribute('x-on:click'))->toBe('on = ! on');
})->with([
    'shorthand' => ['::aria-checked', ':aria-checked'],
    'long form' => ['x-bind:aria-checked', 'x-bind:aria-checked'],
]);

it('keeps the saved state beside an Alpine binding when the screen gives both', function (): void {
    $button = switchComponentButton('<x-bs-admin::switch :checked="true" x-bind:aria-checked="on" />');

    expect($button->getAttribute('aria-checked'))->toBe('true')
        ->and($button->getAttribute('x-bind:aria-checked'))->toBe('on');
});

it('leaves no hand-written switch outside the screens still to move', function (): void {
    // take a file off this list when its switches move to <x-bs-admin::switch>
    $toMove = [
        'livewire/account.blade.php',
        'livewire/catalog/editor.blade.php',
        'livewire/email-templates.blade.php',
        'livewire/floating-contact-settings.blade.php',
        'livewire/forms/builder.blade.php',
        'livewire/forms/editor.blade.php',
    ];
    $views = app_path('Modules/Admin/resources/views');
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($views, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = str_replace('\\', '/', substr($file->getPathname(), strlen($views) + 1));
        if ($name !== 'components/switch.blade.php' && str_contains((string) file_get_contents($file->getPathname()), 'role="switch"')) {
            $found[] = $name;
        }
    }
    sort($found);

    expect($found)->toBe($toMove);
});
