{{-- Board «Thành viên», «Việc dọn dẹp còn làm được»: each member with «Gỡ» or why not, then each waiting invitation with «Hủy lời mời». --}}
@php
    use App\Modules\Admin\Support\Members\MemberDirectory;
    use Illuminate\Support\Js;

    $pages = $cleanUp['older'] !== null || $cleanUp['newer'] !== null || count($cleanUp['members']) > MemberDirectory::PER_PAGE[0];
    $invPages = $cleanUp['invOlder'] !== null || $cleanUp['invNewer'] !== null || count($cleanUp['invitations']) > MemberDirectory::PER_PAGE[0];
    // one list, as the board draws it; members on several pages have their pager between them and the invitations
    $lists = $pages ? [['members' => $cleanUp['members'], 'invitations' => []], ['members' => [], 'invitations' => $cleanUp['invitations']]]
        : [['members' => $cleanUp['members'], 'invitations' => $cleanUp['invitations']]];
@endphp
<section aria-labelledby="members-clean-h">
    <div class="flex flex-col gap-1.5 px-4 pt-1 pb-3">
        <h3 id="members-clean-h" tabindex="-1" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.members.clean_title') }}</h3>
        <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]">{{ __('admin.members.clean_text') }}</p>
        @if ($cleanUp['empty'])
            <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]" data-state="empty">{{ __('admin.members.clean_empty') }}</p>
        @endif
    </div>
    @if (! $cleanUp['empty'])
        @foreach ($lists as $list)
            @if ($list['members'] !== [] || $list['invitations'] !== [])
                <ul class="m-0 list-none border-t border-border p-0" aria-label="{{ __('admin.members.clean_list') }}">
                    @foreach ($list['members'] as $row)
                        <li wire:key="cl-m-{{ $row['ulid'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-2.5 last:border-b-0">
                            <div class="min-w-0 flex-[1_1_12.5rem] [overflow-wrap:anywhere]"><b class="block font-semibold text-text-strong">{{ $row['name'] }}</b><span class="text-small text-text-muted">{{ $row['sub'] }}</span></div>
                            @if ($row['why'] === null)
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" class="any-pointer-coarse:min-h-hit" :aria-label="__('admin.members.clean_remove_aria', ['name' => $row['name']])"
                                    wire:click="askRemove({{ Js::from($row['ulid']) }})"><x-bs-admin::icon name="ri-user-unfollow" class="size-4" /> {{ __('admin.members.clean_remove') }}</x-bs-admin::button>
                            @else
                                <span class="text-small text-text-muted">{{ $row['why'] }}</span>
                            @endif
                        </li>
                    @endforeach
                    @foreach ($list['invitations'] as $row)
                        <li wire:key="cl-i-{{ $row['ulid'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-2.5 last:border-b-0">
                            <div class="min-w-0 flex-[1_1_12.5rem] [overflow-wrap:anywhere]"><b class="block font-semibold text-text-strong">{{ $row['name'] }}</b><span class="text-small text-text-muted">{{ $row['sub'] }}</span></div>
                            @if ($row['why'] === null)
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" class="any-pointer-coarse:min-h-hit" :aria-label="__('admin.members.clean_revoke_aria', ['email' => $row['name']])"
                                    wire:click="askRevoke({{ Js::from($row['ulid']) }})"><x-bs-admin::icon name="ri-mail-close" class="size-4" /> {{ __('admin.members.rv_ok') }}</x-bs-admin::button>
                            @else
                                <span class="text-small text-text-muted">{{ $row['why'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($pages && $loop->first)
                <x-bs-admin::list.pager :older="$cleanUp['older']" :newer="$cleanUp['newer']" :sizes="MemberDirectory::PER_PAGE" model="per"
                    :label="__('admin.members.pager_label')" :per-label="__('admin.members.per_page')" :prev="__('admin.members.prev')" :next="__('admin.members.next')" />
            @endif
            @if ($invPages && $loop->last)
                <x-bs-admin::list.pager :older="$cleanUp['invOlder']" :newer="$cleanUp['invNewer']" older-call="olderInvitations" newer-call="newerInvitations" :sizes="MemberDirectory::PER_PAGE" model="per"
                    :label="__('admin.members.inv_pager_label')" :per-label="__('admin.members.per_page')" :prev="__('admin.members.prev')" :next="__('admin.members.next')" />
            @endif
        @endforeach
    @endif
</section>
