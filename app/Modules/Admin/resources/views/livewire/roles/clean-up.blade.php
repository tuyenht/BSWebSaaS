{{-- Board «Nhóm quyền», «Việc dọn dẹp còn làm được»: each role of the site's own with «Bớt quyền» and «Xóa nhóm», or why not. --}}
@php use Illuminate\Support\Js; @endphp
<section aria-labelledby="roles-clean-h">
    <div class="flex flex-col gap-1.5 px-4 pt-1 pb-3">
        <h3 id="roles-clean-h" tabindex="-1" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.members.clean_title') }}</h3>
        <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]">{{ __('admin.roles.clean_text') }}</p>
        @if ($cleanUp['rows'] === [])
            <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]" data-state="empty">{{ __('admin.roles.clean_empty') }}</p>
        @endif
    </div>
    @if ($cleanUp['rows'] !== [])
        <ul class="m-0 list-none border-t border-border p-0" aria-label="{{ __('admin.roles.clean_list') }}">
            @foreach ($cleanUp['rows'] as $row)
                <li wire:key="cl-r-{{ md5($row['key']) }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-2.5 last:border-b-0">
                    <div class="min-w-0 flex-[1_1_12.5rem] [overflow-wrap:anywhere]"><b class="block font-semibold text-text-strong">{{ $row['key'] }}</b><span class="text-small text-text-muted">{{ $row['sub'] }}</span></div>
                    @if ($row['can'])
                        <div class="flex flex-wrap gap-2">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" class="any-pointer-coarse:min-h-hit" :aria-label="__('admin.roles.trim_aria', ['role' => $row['key']])"
                                wire:click="openTrim({{ Js::from($row['key']) }})"><x-bs-admin::icon name="ri-subtract" class="size-4" /> {{ __('admin.roles.trim') }}</x-bs-admin::button>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" class="any-pointer-coarse:min-h-hit" :aria-label="__('admin.roles.clean_delete_aria', ['role' => $row['key']])"
                                wire:click="askDelete({{ Js::from($row['key']) }})"><x-bs-admin::icon name="ri-delete-bin" class="size-4" /> {{ __('admin.roles.delete_off_ok') }}</x-bs-admin::button>
                        </div>
                    @else
                        <span class="text-small text-text-muted">{{ __('admin.roles.clean_why_level') }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
