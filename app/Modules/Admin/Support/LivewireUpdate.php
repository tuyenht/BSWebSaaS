<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Http\Request;

/**
 * What a Livewire update is for, read by the middleware of /livewire/update before Livewire itself runs, and
 * whether one is being served, asked by a page's own middleware that Livewire runs again.
 */
final class LivewireUpdate
{
    /**
     * Whether the request being served is a Livewire update. A page's own middleware that Livewire runs
     * again for an update is handed a copy of the request made to look like the opening of that page, so
     * it asks here rather than its own $request.
     */
    public static function beingServed(): bool
    {
        return request()->routeIs('livewire.update');
    }

    /**
     * Whether $request is a Livewire update in which every component is one of $classes. An update that
     * names none, another one beside them, or cannot be read, is not.
     *
     * The name is read before Livewire checks the snapshot's checksum, which then refuses a snapshot
     * whose name was changed. A snapshot is decoded only when it holds one of the names as Livewire
     * writes it, so the large ones of other screens cost a text search.
     *
     * @param  list<class-string>  $classes
     */
    public static function only(Request $request, array $classes): bool
    {
        $components = $request->routeIs('livewire.update') ? $request->input('components') : null;
        if (! is_array($components) || $components === []) {
            return false;
        }

        $names = array_filter(array_map(static fn (string $class): mixed => app('livewire.finder')->normalizeName($class), $classes), is_string(...));
        foreach ($components as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null) ? $component['snapshot'] : '';
            if (array_filter($names, static fn (string $name): bool => str_contains($snapshot, '"'.$name.'"')) === []) {
                return false;
            }
            $decoded = json_decode($snapshot, true);
            $name = is_array($decoded) && is_array($decoded['memo'] ?? null) ? ($decoded['memo']['name'] ?? null) : null;
            if (! in_array($name, $names, true)) {
                return false;
            }
        }

        return true;
    }
}
