@php
    use App\Modules\Admin\Livewire\Platform\Settings\General;

    // «Thông tin» of the platform (design: settings section `p-general`): two groups, one open at a time as in
    // «Thông tin chung», each field with its explanation behind the (i) button. The root domain is
    // the server's: shown read-only, with no wire:model.
    $errorCount = count($errors->keys());
    $firstErrorGroup = (string) (array_key_first($groupErrors) ?? 'identity');
    $readOnly = 'bg-surface-muted text-text-muted';
    $types = ['support_email' => 'email', 'support_phone' => 'tel', 'support_zalo' => 'tel'];
    $hints = [
        'name' => __('admin.sysinfo.hint.name'),
        'root_domain' => __('admin.sysinfo.hint.root_domain', ['domain' => $rootDomain]),
        'support_phone' => __('admin.sysinfo.hint.support_phone'),
        'support_zalo' => __('admin.sysinfo.hint.support_zalo'),
    ];
    $rows = [
        'identity' => [...General::GROUPS['identity'], 'root_domain'],
        'support' => General::GROUPS['support'],
    ];
@endphp
<x-bs-admin::settings-shell active="system-info" :unsaved="$changes" :invalid="$errorCount" live-errors first-error="system-info-first-error" :first-error-detail="['group' => $firstErrorGroup]">
    <div class="@container/gs flex flex-col gap-4" data-set-form
         x-data="{ open: 'identity', info: null }"
         x-on:system-info-first-error.window="open = $event.detail.group; $nextTick(() => $el.querySelector('[aria-invalid=true]:not([disabled])')?.focus())"
         x-on:keydown.escape="if (info) { const b = $el.querySelector('[aria-controls=\'' + info + '\']'); info = null; b?.focus() }">
        @if ($errorCount > 0)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.gs.banner', ['count' => $errorCount]) }}</x-bs-admin::alert>
        @endif

        <div class="flex flex-col gap-3">
            <div data-guide="platform-name">
                @include('admin::livewire.platform.settings.general-group', ['group' => 'identity', 'first' => true])
            </div>
            <div data-guide="platform-support">
                @include('admin::livewire.platform.settings.general-group', ['group' => 'support', 'first' => false])
            </div>
        </div>
    </div>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</x-bs-admin::settings-shell>
