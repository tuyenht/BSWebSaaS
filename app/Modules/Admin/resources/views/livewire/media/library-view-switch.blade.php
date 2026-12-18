{{-- Grid / list of the media library, one copy per layout of its tools. $at: when this copy shows. --}}
<div class="{{ $at }} shrink-0 gap-3 rounded-full bg-primary/7 p-0.5" role="radiogroup" aria-label="{{ __('media.lib.view_label') }}">
    <button type="button" role="radio" aria-checked="{{ $view === 'grid' ? 'true' : 'false' }}" aria-label="{{ __('media.lib.view_grid') }}" title="{{ __('media.lib.view_grid') }}" wire:click="setView('grid')"
            class="flex size-control items-center justify-center rounded-full text-text-muted transition-colors hover:bg-primary/12 aria-checked:bg-primary/16 aria-checked:text-primary-text aria-checked:shadow-[inset_0_0_0_1px_currentColor] any-pointer-coarse:size-hit"><x-bs-admin::icon name="ri-grid" class="size-4" /></button>
    <button type="button" role="radio" aria-checked="{{ $view === 'list' ? 'true' : 'false' }}" aria-label="{{ __('media.lib.view_list') }}" title="{{ __('media.lib.view_list') }}" wire:click="setView('list')"
            class="flex size-control items-center justify-center rounded-full text-text-muted transition-colors hover:bg-primary/12 aria-checked:bg-primary/16 aria-checked:text-primary-text aria-checked:shadow-[inset_0_0_0_1px_currentColor] any-pointer-coarse:size-hit"><x-bs-admin::icon name="ri-list-check" class="size-4" /></button>
</div>
