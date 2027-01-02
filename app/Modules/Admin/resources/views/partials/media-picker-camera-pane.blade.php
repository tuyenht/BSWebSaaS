{{-- «Chụp ảnh» pane (board 13). The island (wire:ignore + x-data, resources/js/media-picker-camera.js)
     shows one [data-cam-state] at a time: the live viewfinder with «Đổi camera» · the 64px shutter ·
     «Bộ đếm giờ» and «Ảnh đã chụp»; the photo just taken with «Chụp lại» / «Dùng ảnh này»; the camera
     kept from this page by the browser; the camera held by another app («busy», same card); a device with no camera. A used photo goes up exactly like a
     file from «Ảnh trong máy»: it is handed to the device pane's uploader (same pipeline,
     same server-side checks). --}}
<div class="flex shrink-0 items-center gap-3 border-b border-border px-[18px] py-[11px]">
    <button type="button" wire:click="backToPickerSources"
            class="inline-flex items-center gap-1.5 rounded-lg border border-border-strong bg-surface px-[11px] py-1.5 text-small text-text">
        <x-bs-admin::icon name="ri-arrow-left" class="size-3.5" />{{ __('media.picker_back_sources') }}
    </button>
    <span class="flex size-[30px] items-center justify-center rounded-lg" style="background: color-mix(in srgb, var(--color-success-base) 10%, transparent); color: var(--color-success-base);">
        <x-bs-admin::icon name="ri-camera" class="size-4" />
    </span>
    <span class="text-body font-semibold text-text-strong">{{ __('media.picker_source_camera') }}</span>
</div>

{{-- Its own wire:key, as each pane's island has: two kept islands without one are taken for the same box, and the
     uploader a photo is handed to would never replace this pane. --}}
<div class="p-6" wire:ignore wire:key="mp-camera" x-data="pickerCamera" data-picker-camera data-unloaded="{{ __('media.drive_err_stopped') }}">
    <div data-cam-state="live" class="mp-cam-state">
        <div class="mp-cam-vf">
            <div class="mp-cam-grid"></div>
            <video data-cam-video class="mp-cam-video" playsinline muted hidden></video>
            <div data-cam-wait class="mp-cam-wait" role="status" aria-live="polite">
                <x-bs-admin::icon name="ri-camera-lens" />
                <span>{{ __('media.picker_cam_wait') }}</span>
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
                <button type="button" data-cam-add class="mp-cam-add"
                        title="{{ __('media.picker_cam_add') }}" aria-label="{{ __('media.picker_cam_add') }}">
                    <x-bs-admin::icon name="ri-add" />
                </button>
            </div>
        </div>
    </div>

    <div data-cam-state="shot" class="mp-cam-state" hidden>
        <div class="mp-cam-vf">
            <img data-cam-photo class="mp-cam-photo" alt="">
            <span class="mp-cam-tag">{{ __('media.picker_cam_shot') }}</span>
        </div>
        <p class="mp-cam-note">{{ __('media.picker_cam_shot_note', ['size' => \App\Modules\Media\Actions\UploadMedia::MAX_KB / 1024]) }}</p>
        <div data-cam-send-err class="mp-cam-err" role="alert" hidden>
            <x-bs-admin::icon name="ri-error-warning" />
            <span><b>{{ __('media.picker_cam_send_failed') }}</b> {{ __('media.picker_cam_send_failed_hint') }}</span>
        </div>
        <div class="mp-cam-acts">
            <x-bs-admin::button variant="outline" data-cam-retake class="mp-cam-act">
                <x-bs-admin::icon name="ri-refresh" />{{ __('media.picker_cam_retake') }}
            </x-bs-admin::button>
            <x-bs-admin::button data-cam-use class="mp-cam-act">
                <x-bs-admin::icon name="ri-upload-2" />{{ __('media.picker_cam_use') }}
            </x-bs-admin::button>
        </div>
    </div>

    <div data-cam-state="denied" class="mp-cam-state" hidden>
        <div class="mp-cam-card" role="alert">
            <x-bs-admin::icon name="ri-camera-off" class="mp-cam-off" />
            <b>{{ __('media.picker_cam_denied_title') }}</b>
            <span>{{ __('media.picker_cam_denied') }}</span>
            <div class="mp-cam-acts">
                <x-bs-admin::button variant="outline" data-cam-retry class="mp-cam-act">
                    <x-bs-admin::icon name="ri-refresh" />{{ __('media.picker_cam_retry') }}
                </x-bs-admin::button>
                <x-bs-admin::button wire:click="openPickerSource('device')" class="mp-cam-act">
                    <x-bs-admin::icon name="ri-image" />{{ __('media.picker_source_device') }}
                </x-bs-admin::button>
            </div>
        </div>
    </div>

    <div data-cam-state="busy" class="mp-cam-state" hidden>
        <div class="mp-cam-card" role="alert">
            <x-bs-admin::icon name="ri-camera-off" class="mp-cam-off" />
            <b>{{ __('media.picker_cam_busy_title') }}</b>
            <span>{{ __('media.picker_cam_busy') }}</span>
            <div class="mp-cam-acts">
                <x-bs-admin::button variant="outline" data-cam-retry class="mp-cam-act">
                    <x-bs-admin::icon name="ri-refresh" />{{ __('media.picker_cam_retry') }}
                </x-bs-admin::button>
                <x-bs-admin::button wire:click="openPickerSource('device')" class="mp-cam-act">
                    <x-bs-admin::icon name="ri-image" />{{ __('media.picker_source_device') }}
                </x-bs-admin::button>
            </div>
        </div>
    </div>

    <div data-cam-state="none" class="mp-cam-state" hidden>
        <div class="mp-cam-card" role="status">
            <x-bs-admin::icon name="ri-camera-off" class="mp-cam-off" />
            <b>{{ __('media.picker_cam_none_title') }}</b>
            <span>{{ __('media.picker_cam_none') }}</span>
            <div class="mp-cam-acts">
                <x-bs-admin::button data-cam-device wire:click="openPickerSource('device')" class="mp-cam-act">
                    <x-bs-admin::icon name="ri-image" />{{ __('media.picker_source_device') }}
                </x-bs-admin::button>
            </div>
        </div>
    </div>
</div>
