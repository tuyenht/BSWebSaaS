{{-- «Google Drive» pane (board 13). The pictures are chosen in Google's own window, which the island
     (wire:ignore + x-data, resources/js/media-picker-gdrive.js) takes over from the click on the source's tile;
     it shows one [data-gd-state] at a time: waiting, the list of files coming into the library, and start (with
     a note) when the window did not open or a pick did not end in files. Names that come from Google are written as text only. --}}
@php
    $maxMb = (int) (\App\Modules\Media\Actions\UploadMedia::MAX_KB / 1024);
    $maxFiles = \App\Modules\Admin\Http\Controllers\GoogleDrivePickController::MAX_FILES;
    $max = \App\Modules\Shared\Support\Bytes::megabytes(\App\Modules\Media\Actions\UploadMedia::MAX_KB * 1024, 0);
    // a picture field takes pictures only; the library page takes each type the server does
    $names = [];
    foreach (\App\Modules\Media\Actions\UploadMedia::MIME_EXT as $mime => $ext) {
        if ($pickerManageMode || str_starts_with($mime, 'image/')) {
            $names[] = $ext === 'webp' ? 'WebP' : strtoupper($ext);
        }
    }
    $lastName = (string) array_pop($names);
    $types = __('media.picker_type_list', ['list' => implode(__('media.picker_type_sep'), $names), 'last' => $lastName]);
    $gdMsgs = [
        'unsupported_type' => __($pickerManageMode ? 'media.up_err_unsupported_type' : 'media.up_err_unsupported_type_image'),
        'too_large' => __('media.up_err_too_large', ['max' => $max]),
        'resize_failed' => __('media.up_err_resize_failed', ['max' => $max]),
        'unexpected' => __('media.up_err_unexpected'),
    ];
    foreach (['no_download', 'not_found', 'fetch_failed', 'pick_expired', 'busy', 'stopped'] as $reason) {
        $gdMsgs[$reason] = __('media.drive_err_'.$reason);
    }
    $gdLabels = [
        'blocked' => __('media.drive_note_blocked'), 'cancelled' => __('media.drive_note_cancelled'), 'expired' => __('media.drive_note_expired'),
        'tooMany' => __('media.drive_note_too_many', ['max' => $maxFiles, 'count' => ':count']),
        'organisation' => __('media.drive_note_organisation'), 'silent' => __('media.drive_note_silent'), 'stopped' => __('media.drive_err_stopped'),
        'notStarted' => __('media.drive_err_not_started'),
        'waitHint' => __('media.drive_wait_hint'), 'reopened' => __('media.drive_reopened_hint'),
        'start' => __('media.drive_title'), 'retry' => __('media.up_retry'), 'retryFile' => __('media.drive_retry_file', ['name' => ':name']),
        'headRun' => __('media.drive_head_run', ['n' => ':n', 'ok' => ':ok']), 'headDone' => __('media.drive_head_done', ['n' => ':n', 'ok' => ':ok']),
        'waiting' => __('media.drive_waiting'), 'running' => __('media.drive_running'), 'done' => __('media.picker_device_done'), 'failed' => __('media.drive_failed'),
        'meta' => __('media.up_meta_nodim', ['size' => ':size']), 'shrinking' => __('media.up_shrinking'),
        'metaShrunk' => __('media.up_meta_shrunk_nodim', ['from' => ':from', 'size' => ':size']), 'metaNoSize' => __('media.drive_meta_no_size'), 'nth' => __('media.drive_nth', ['n' => ':n']),
    ];
@endphp
<div class="flex shrink-0 items-center gap-3 border-b border-border px-[18px] py-[11px]">
    <button type="button" wire:click="backToPickerSources"
            class="inline-flex items-center gap-1.5 rounded-lg border border-border-strong bg-surface px-[11px] py-1.5 text-small text-text">
        <x-bs-admin::icon name="ri-arrow-left" class="size-3.5" />{{ __('media.picker_back_sources') }}
    </button>
    <span class="flex size-[30px] items-center justify-center rounded-lg" style="background: color-mix(in srgb, #1a73e8 10%, transparent); color: #1a73e8;">
        <x-bs-admin::icon name="ri-drive" class="size-4" />
    </span>
    <span class="text-body font-semibold text-text-strong">Google Drive</span>
</div>

<div class="flex w-full min-w-0 flex-1 flex-col items-center gap-4 px-5 py-7" wire:ignore wire:key="mp-gdrive"
     x-data="pickerGdrive"
     data-picker-gdrive data-unloaded="{{ __('media.drive_err_stopped') }}"
     data-pictures-only="{{ $pickerManageMode ? '' : '1' }}"
     data-start-url="{{ route('admin.media.sources.drive') }}"
     data-status-url="{{ route('admin.media.sources.status') }}"
     data-files-url="{{ route('admin.media.sources.files') }}"
     data-import-url="{{ route('admin.media.sources.import') }}"
     data-picture-url="{{ route('admin.media.sources.picture') }}"
     data-forget-url="{{ route('admin.media.sources.forget') }}"
     data-disk="{{ config('media.disk') }}"
     data-presign-url="{{ route('admin.media.presign') }}"
     data-register-url="{{ route('admin.media.register') }}"
     data-upload-url="{{ route('admin.media.upload') }}"
     data-max-bytes="{{ \App\Modules\Media\Actions\UploadMedia::MAX_KB * 1024 }}"
     data-msgs="{{ json_encode($gdMsgs, JSON_UNESCAPED_UNICODE) }}"
     data-labels="{{ json_encode($gdLabels, JSON_UNESCAPED_UNICODE) }}">

    <div data-gd-state="start" class="mp-gstate max-w-[440px] gap-3.5">
        <div aria-hidden="true" class="mp-gtile"><x-bs-admin::icon name="ri-drive" class="size-[1em]" /></div>
        <h3 class="m-0 text-[calc(1.0625rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('media.drive_title') }}</h3>
        <div data-gd-note class="mp-gnote" hidden><span data-gd-note-icon aria-hidden="true"></span><span data-gd-note-text></span></div>
        <p class="m-0 text-[calc(0.875rem+var(--user-text-boost))] text-text">{{ __('media.drive_intro') }}</p>
        @include('admin::partials.media-picker-shrink-switch')
        <button type="button" data-gd-start class="mp-gbtn p">
            <span data-gd-start-icon="open" aria-hidden="true"><x-bs-admin::icon name="ri-external-link" class="size-[1em]" /></span>
            <span data-gd-start-icon="retry" aria-hidden="true" hidden><x-bs-admin::icon name="ri-refresh" class="size-[1em]" /></span>
            <span data-gd-start-label>{{ __('media.drive_title') }}</span>
        </button>
        {{-- the limits, with the switch on and off; the island shows the one that holds --}}
        <p data-rz-hint="on" class="m-0 text-[calc(0.8125rem+var(--user-text-boost))] text-text-muted">{{ __($pickerManageMode ? 'media.drive_limits_shrink' : 'media.drive_limits_shrink_image', ['count' => $maxFiles, 'types' => $types, 'max' => $maxMb]) }}</p>
        <p data-rz-hint="off" class="m-0 text-[calc(0.8125rem+var(--user-text-boost))] text-text-muted" hidden>{{ __('media.drive_limits', ['count' => $maxFiles, 'types' => $types, 'max' => $maxMb]) }}</p>
        <p class="m-0 inline-flex items-start gap-[5px] text-left text-[calc(0.75rem+var(--user-text-boost))] text-text-muted">
            <x-bs-admin::icon name="ri-lock-2" class="mt-0.5 size-[1em] shrink-0" /><span>{{ __('media.drive_lock') }}</span>
        </p>
    </div>

    <div data-gd-state="wait" class="mp-gstate my-auto max-w-[440px] gap-3" role="status" aria-live="polite" hidden>
        <span aria-hidden="true" class="mp-gwait"><x-bs-admin::icon name="ri-loader-4" class="mp-gspin size-[1em]" /></span>
        <p data-gd-wait-text tabindex="-1" class="m-0 text-[calc(0.9375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('media.drive_wait') }}</p>
        <p data-gd-wait-hint class="m-0 text-[calc(0.8125rem+var(--user-text-boost))] text-text-muted">{{ __('media.drive_wait_hint') }}</p>
        <div class="flex w-full flex-wrap justify-center gap-2">
            <button type="button" data-gd-reopen class="mp-gbtn o"><x-bs-admin::icon name="ri-external-link" class="size-[1em] shrink-0" />{{ __('media.drive_reopen') }}</button>
            <button type="button" data-gd-cancel class="mp-gbtn g">{{ __('media.picker_cancel') }}</button>
        </div>
    </div>

    <div data-gd-state="list" class="flex w-full max-w-[640px] flex-col gap-2" hidden>
        <div class="flex flex-wrap items-center gap-2">
            <span data-gd-head role="status" aria-live="polite" tabindex="-1" class="min-w-0 flex-[1_1_12rem] text-[calc(0.875rem+var(--user-text-boost))] font-semibold text-text-strong"></span>
            <button type="button" data-gd-more class="mp-upx" hidden><x-bs-admin::icon name="ri-add" class="size-[1em] shrink-0" />{{ __('media.drive_more') }}</button>
        </div>
        <div data-gd-rows class="flex flex-col gap-2"></div>
    </div>

    @foreach (['warn' => 'ri-error-warning', 'time' => 'ri-time', 'info' => 'ri-information', 'building' => 'ri-building', 'offline' => 'ri-wifi-off', 'image' => 'ri-image', 'pdf' => 'ri-file-pdf-2', 'running' => 'ri-loader-4', 'done' => 'ri-checkbox-circle-fill', 'failed' => 'ri-close-circle', 'retry' => 'ri-refresh'] as $key => $icon)
        <template data-icon="{{ $key }}"><x-bs-admin::icon :name="$icon" class="size-[1em] shrink-0" /></template>
    @endforeach
</div>
