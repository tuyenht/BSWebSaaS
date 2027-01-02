{{-- Upload tab — source-select screen (board 13 «Chọn ảnh»). Two big buttons «Ảnh trong máy» /
     «Chụp ảnh» sit above the drop zone at every width; the grid below holds only the six cloud
     sources. A cloud tile stays visibly inert (muted + tooltip) until its OAuth keys are wired —
     never a silent no-op. Google Drive's opens Google's window in the click itself, before the
     same click asks the server (.capture, app.js). Narrow box (<600px, a container query in admin-upload.css): the drop
     block hides and the line «Hoặc lấy từ nguồn khác bên dưới» shows under the two buttons. --}}
@php($sources = [
    ['key' => 'dropbox',  'icon' => 'ri-dropbox',       'label' => 'Dropbox',       'color' => '#0061FF'],
    ['key' => 'gdrive',   'icon' => 'ri-drive',         'label' => 'Google Drive',  'color' => '#1a73e8'],
    ['key' => 'gphotos',  'icon' => 'ri-google',        'label' => 'Google Photos', 'color' => '#EA4335'],
    ['key' => 'onedrive', 'icon' => 'ri-microsoft',     'label' => 'OneDrive',      'color' => '#0364B7'],
    ['key' => 'unsplash', 'icon' => 'ri-camera-lens',   'label' => 'Unsplash',      'color' => '#111827'],
    ['key' => 'box',      'icon' => 'ri-inbox-archive', 'label' => 'Box',           'color' => '#0061D5'],
])
@php($canUpload = auth()->user()?->can('media.upload'))
{{-- Google Drive opens only while the platform's app for it is ready and the member may add pictures of their own: never in a support session. --}}
@php($driveOpen = $canUpload && ! app(\App\Modules\Identity\Support\SupportSession::class)->active() && app(\App\Modules\Admin\Support\Media\PictureSources::class)->driveReady())
<div class="mp-srcwrap flex flex-1 flex-col">
<div class="mp-srcpad flex flex-1 p-[18px]">
    {{-- The whole dashed box doubles as a quick-upload dropzone for media.upload users: dropped
         files are staged client-side and handed to the «Ảnh trong máy» pane's uploader. --}}
    <div class="mp-srcbox flex flex-1 flex-col justify-center rounded-md border-2 border-dashed border-[#dfe3ea] bg-surface-muted px-[22px] py-6 transition-colors"
         @if ($canUpload) x-data="pickerQuickUpload" x-on:dragover.prevent x-on:drop.prevent="onDrop($event)" @endif>
        <div class="mp-mob">
            <button type="button" data-mp-big="device" class="mp-big mp-big-device" @disabled(! $canUpload)
                    @if ($canUpload) wire:click="openPickerSource('device')" @endif>
                <x-bs-admin::icon name="ri-image" class="mp-big-ic" />{{ __('media.picker_source_device') }}
            </button>
            <button type="button" data-mp-big="camera" class="mp-big mp-big-camera" @disabled(! $canUpload)
                    @if ($canUpload) wire:click="openPickerSource('camera')" @endif>
                <x-bs-admin::icon name="ri-camera" class="mp-big-ic" />{{ __('media.picker_source_camera') }}
            </button>
            <div class="mp-mobnote">{{ __('media.picker_or_other_sources') }}</div>
        </div>
        <div class="mp-dnd mb-4 flex flex-col items-center gap-[5px] text-center">
            <div class="flex size-[46px] items-center justify-center rounded-full bg-admin-primary/8">
                <x-bs-admin::icon name="ri-upload-cloud-2" class="size-[22px] text-accent" />
            </div>
            <div class="text-lead font-semibold text-text-strong">{{ __('media.picker_drop_title') }}</div>
            <div class="text-small text-text-muted">{{ __('media.picker_drop_sub') }}</div>
        </div>
        <div class="mp-srcstrip mx-auto grid w-full max-w-[640px] grid-cols-3 gap-3" role="list" aria-label="{{ __('media.picker_sources_label') }}">
            @foreach ($sources as $source)
                <div role="listitem" wire:key="mp-src-{{ $source['key'] }}" class="flex min-w-0">
                @php($open = $source['key'] === 'gdrive' && $driveOpen)
                <button type="button" @if ($open) x-data="pickerDriveTile" x-on:click.capture="open()" wire:click="openPickerSource('gdrive')" @else disabled title="{{ __('media.picker_source_soon') }}" @endif
                        class="relative flex min-w-0 flex-1 flex-col items-center gap-2 rounded-[13px] border border-border bg-surface px-2 py-[13px] {{ $open ? 'cursor-pointer hover:bg-surface-hover' : 'cursor-not-allowed opacity-60' }}">
                    <span class="flex size-11 items-center justify-center rounded-xl"
                          style="background: {{ $source['color'] }}1a; color: {{ $source['color'] }};">
                        <x-bs-admin::icon :name="$source['icon']" class="size-[22px]" />
                    </span>
                    <span class="mp-srclbl max-w-full truncate text-center text-caption font-medium leading-snug text-text">{{ $source['label'] }}</span>
                </button>
                </div>
            @endforeach
        </div>

        {{-- "— hoặc dán liên kết ảnh —" (handoff §1b): format-check here, the REAL gate is the
             server-side SSRF-guarded fetch in previewPickerUrl → ExternalImageFetcher. Only for
             media.upload — a URL fetch stages a real R2 object, so it's an upload-class action. --}}
        @can('media.upload')
            <div class="mx-auto mt-3.5 flex w-full max-w-[640px] items-center gap-3">
                <span class="h-px flex-1 bg-border-strong"></span>
                <span class="text-caption text-text-muted">{{ __('media.picker_url_divider') }}</span>
                <span class="h-px flex-1 bg-border-strong"></span>
            </div>
            <div class="mx-auto mt-2.5 flex w-full max-w-[640px] gap-2">
                <div class="relative min-w-0 flex-1">
                    <x-bs-admin::icon name="ri-link" class="absolute left-3 top-1/2 size-[15px] -translate-y-1/2 text-body-muted" />
                    <input type="url" wire:model="pickerUrlInput" wire:keydown.enter="previewPickerUrl"
                           placeholder="{{ __('media.picker_url_placeholder') }}"
                           class="field block w-full rounded-lg border border-border-strong bg-surface pl-[35px] pr-3 text-text placeholder:text-placeholder focus:border-primary-text">
                </div>
                <button type="button" wire:click="previewPickerUrl"
                        class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg border border-primary/20 bg-primary/4 px-[15px] py-[9px] text-small font-semibold text-primary-text">
                    <x-bs-admin::icon name="ri-eye" class="size-3.5" />{{ __('media.picker_url_preview') }}
                </button>
            </div>
            @error('pickerUrlInput')
                <div class="mx-auto mt-2 flex w-full max-w-[640px] items-center gap-1.5 text-caption text-danger-text">
                    <x-bs-admin::icon name="ri-error-warning" class="size-3.5 shrink-0" />{{ $message }}
                </div>
            @enderror
        @endcan
    </div>
</div>
</div>
