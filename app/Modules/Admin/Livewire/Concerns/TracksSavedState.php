<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use Livewire\Attributes\Locked;

/**
 * The saved state of a settings section, for the shared save bar: the section names the fields
 * the bar compares (trackedState), remembers them once loaded and once saved (rememberSaved), and
 * passes unsavedCount() to the settings shell. Only a fingerprint of each field is kept, so this
 * record never carries a typed secret to the browser, and the browser cannot change it (the field
 * itself is the component's to clear once saved or hidden).
 * A list (the rows of a table) counts each row on its own; an empty field or list leaves no key.
 *
 * A page stays open through a release, so its next request may reach a section that keeps a field the page
 * was not loaded with. Such a field is read from storage before anything the browser sent is applied: it
 * shows what is stored, a save leaves it alone, and a change made to it from then on is saved. For that the
 * section names its fields (storedFields) and how they are read (loadStored).
 * A new part added inside an existing key (a list or an array value) is not seen as missing: a release that
 * adds one gives it a key of its own.
 */
trait TracksSavedState
{
    /** @var array<string, string> field (list rows as "field.N") → fingerprint of its saved value */
    #[Locked]
    public array $savedState = [];

    /**
     * The fields the save bar compares with the saved values, as the section would store them.
     *
     * @return array<string, mixed>
     */
    abstract protected function trackedState(): array;

    /**
     * The fields that always have a saved value once the section is loaded, each with the properties that hold
     * it and what was saved of it ("form.color" for one entry of an array). A field that may have none is left
     * out: the rows of a list, and what is tracked only while it holds something.
     *
     * @return array<string, list<string>>
     */
    protected function storedFields(): array
    {
        return [];
    }

    /** Loads the whole section as it is stored, and remembers it: run on a copy, never on the page itself. */
    protected function loadStored(): void {}

    /**
     * Livewire runs this on every update, after boot() has asked who may open the section and before the
     * browser's changes and calls; the browser cannot call it. A page that knows every field reads nothing.
     */
    public function hydrateTracksSavedState(): void
    {
        $missing = array_filter(
            $this->storedFields(),
            fn (string $field): bool => ! isset($this->savedState[$field]) && ! isset($this->savedState[$field.'.0']),
            ARRAY_FILTER_USE_KEY,
        );
        if ($missing === []) {
            return;
        }

        $stored = clone $this;
        $stored->loadStored();
        foreach ($missing as $field => $paths) {
            $prints = array_filter(
                $stored->savedState,
                static fn (string $key): bool => $key === $field || preg_match('/\A'.preg_quote($field, '/').'\.\d+\z/', $key) === 1,
                ARRAY_FILTER_USE_KEY,
            );
            if ($prints === []) {
                continue; // nothing to compare a later change with: what the page holds stays
            }
            foreach ($paths as $path) {
                $this->takeFrom($stored, $path);
            }
            $this->savedState = array_merge($this->savedState, $prints);
        }
    }

    /** One property, or one entry of an array, as $stored has it (an entry it does not have goes). */
    private function takeFrom(self $stored, string $path): void
    {
        if (! str_contains($path, '.')) {
            $this->{$path} = $stored->{$path};

            return;
        }
        $value = data_get($stored, $path);
        $value === null ? data_forget($this, $path) : data_set($this, $path, $value);
    }

    protected function rememberSaved(): void
    {
        $this->savedState = self::fingerprints($this->trackedState());
    }

    /**
     * How many fields (or list rows) differ from the saved values; `$state` when the caller has
     * just built trackedState() for its own use.
     *
     * @param  array<string, mixed>|null  $state
     */
    protected function unsavedCount(?array $state = null): int
    {
        return count($this->differing($state ?? $this->trackedState()));
    }

    /**
     * The fields that differ from the saved values (a list that differs in any row, once).
     *
     * @return list<string>
     */
    protected function unsavedFields(): array
    {
        $fields = [];
        foreach ($this->differing($this->trackedState()) as $key) {
            $field = (string) preg_replace('/\.\d+\z/', '', $key);
            $fields[$field] = true;
        }

        return array_keys($fields);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    private function differing(array $state): array
    {
        $now = self::fingerprints($state);
        $keys = [];
        foreach (array_keys($now + $this->savedState) as $key) {
            if (($now[$key] ?? null) !== ($this->savedState[$key] ?? null)) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, string>
     */
    private static function fingerprints(array $state): array
    {
        $out = [];
        foreach ($state as $key => $value) {
            // An empty list leaves no row behind, so emptying a list of three counts three changes
            // (its rows were "field.N"), not those three plus the field itself.
            if ($value === []) {
                continue;
            }
            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $i => $row) {
                    $out[$key.'.'.$i] = hash('xxh128', (string) json_encode($row));
                }

                continue;
            }
            $out[$key] = hash('xxh128', (string) json_encode($value));
        }

        return $out;
    }
}
