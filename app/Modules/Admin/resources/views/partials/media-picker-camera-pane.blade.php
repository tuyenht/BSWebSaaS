{{-- «Chụp ảnh» pane (board 13): a live viewfinder, «Đổi camera» · the 64px shutter · «Bộ đếm giờ»,
     and «Ảnh đã chụp». The island (wire:ignore + x-data, resources/js/media-picker-camera.js) opens
     the camera with getUserMedia; a shot becomes a JPEG file that goes up exactly like a file from
     «Ảnh trong máy»: it is staged and handed to the device pane's uploader (same pipeline, same
     server-side checks). Where the browser cannot open a camera (refused, none, not a secure page),
     the message takes the viewfinder's line and the shutter opens the device's own camera through
     a file input instead. --}}
<div class="flex shrink-0 items-center gap-3 border-b border-border px-[18px] py-[11px]">
    <button type="button" wire:click="backToPickerSources"
            class="inline-flex items-center gap-1.5 rounded-lg border border-border-strong bg-surface px-[11px] py-1.5 text-[12.5px] text-body-text">
        <x-bs-admin::icon name="ri-arrow-left" class="size-3.5" />{{ __('media.picker_back_sources') }}
    </button>
    <span class="flex size-[30px] items-center justify-center rounded-lg" style="background: color-mix(in srgb, var(--color-admin-success) 10%, transparent); color: var(--color-admin-success);">
        <x-bs-admin::icon name="ri-camera" class="size-4" />
    </span>
    <span class="text-sm font-semibold text-heading">{{ __('media.picker_source_camera') }}</span>
</div>

<div class="flex flex-col items-center gap-[18px] p-6" wire:ignore
     x-data="pickerCamera"
     data-picker-camera
     data-msg-error="{{ __('media.picker_cam_error') }}">
    <div class="mp-cam-vf">
        <div class="mp-cam-grid"></div>
        <video data-cam-video class="mp-cam-video" playsinline muted hidden></video>
        <div data-cam-wait class="mp-cam-wait" role="status" aria-live="polite">
            <x-bs-admin::icon name="ri-camera-lens" />
            <span data-cam-msg>{{ __('media.picker_cam_wait') }}</span>
        </div>
        <span data-cam-live class="mp-cam-live" hidden><span></span>{{ __('media.picker_cam_live') }}</span>
    </div>
    <div class="mp-cam-bar">
        <button type="button" data-cam-switch class="mp-cam-btn" disabled
                title="{{ __('media.picker_cam_switch') }}" aria-label="{{ __('media.picker_cam_switch') }}">
            <x-bs-admin::icon name="ri-camera-switch" />
        </button>
        <button type="button" data-cam-shoot class="mp-cam-btn mp-cam-shoot"
                title="{{ __('media.picker_cam_shoot') }}" aria-label="{{ __('media.picker_cam_shoot') }}">
            <x-bs-admin::icon name="ri-camera-fill" />
        </button>
        {{-- not wired yet: visibly inert with the «coming» tooltip, like an unwired source tile --}}
        <button type="button" class="mp-cam-btn" disabled
                title="{{ __('media.picker_source_soon') }}" aria-label="{{ __('media.picker_cam_timer') }}">
            <x-bs-admin::icon name="ri-timer" />
        </button>
    </div>
    <div data-cam-shots class="mp-cam-shots" hidden>
        <div class="mp-cam-shots-h">{{ __('media.picker_cam_shots') }}</div>
        <div data-cam-row class="mp-cam-row">
            <button type="button" data-cam-add class="mp-cam-add" aria-label="{{ __('media.picker_cam_shoot') }}">
                <x-bs-admin::icon name="ri-add" />
            </button>
        </div>
    </div>
    <input type="file" data-cam-input accept="image/*" capture="environment" class="hidden" tabindex="-1" aria-hidden="true">
</div>
