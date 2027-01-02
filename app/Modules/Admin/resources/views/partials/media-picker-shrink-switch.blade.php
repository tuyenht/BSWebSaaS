{{-- «Tự thu nhỏ ảnh lớn» on the panes «Ảnh trong máy» and «Google Drive» (board 13): on in each newly opened
     picker and one choice for both panes; kept in the browser only (resources/js/media-shrink-switch.js).
     Needs $pickerManageMode and $max, the library's limit in words. --}}
<div class="mp-rz">
    <x-bs-admin::switch row :checked="true" :disabled="true" data-rz aria-describedby="mp-rz-note" class="min-h-hit rounded-sm text-body font-semibold text-text-strong">{{ __('media.up_shrink_switch') }}</x-bs-admin::switch>
    <p class="mp-rzd" id="mp-rz-note">{{ __($pickerManageMode ? 'media.up_shrink_note' : 'media.up_shrink_note_image', ['width' => \App\Modules\Media\Services\GoogleDriveFiles::WIDE, 'max' => $max]) }}</p>
</div>
