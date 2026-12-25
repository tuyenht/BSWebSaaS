{{-- Under an empty field of «Thông báo cookie» (board c-dong-y-cookie, section 7): the website still shows
     the default words of an earlier day. «Xem câu đang hiện» opens them in place. --}}
<x-bs-admin::alert id="cn-{{ $part }}-old" role="status" color="warning" icon="ri-information" class="mt-2" wire:key="cn-old-{{ $tab }}-{{ $part }}">
    {{ __('admin.int.cn.old_default') }}
    <details wire:ignore.self>
        <summary class="hit-area inline-flex min-h-control cursor-pointer items-center font-semibold underline">{{ __('admin.int.cn.old_default_show') }}</summary>
        <span class="block break-words" lang="{{ $tab }}">{{ $words }}</span>
    </details>
</x-bs-admin::alert>
