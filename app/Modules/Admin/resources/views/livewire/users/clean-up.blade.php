{{-- Board «Thành viên», «Việc dọn dẹp còn làm được»: the members, each with «Gỡ» or why not, then the waiting invitations, each with
     «Hủy lời mời». Each part has its count and, past one page, its own pager; a part with nothing in it is not drawn. --}}
@php
    use Illuminate\Support\Js;

    $num = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $parts = $cleanUp['empty'] ? [] : [
        ['key' => 'm', 'rows' => $cleanUp['members'], 'title' => __('admin.members.tab_members'), 'from' => $cleanUp['from'], 'total' => $cleanUp['total'],
            'older' => $cleanUp['older'], 'newer' => $cleanUp['newer'], 'olderCall' => 'older', 'newerCall' => 'newer', 'pager' => __('admin.members.clean_pager'),
            'call' => 'askRemove', 'label' => __('admin.members.clean_remove'), 'icon' => 'ri-user-unfollow', 'aria' => fn (string $name): string => __('admin.members.clean_remove_aria', ['name' => $name])],
        ['key' => 'i', 'rows' => $cleanUp['invitations'], 'title' => __('admin.members.clean_invites'), 'from' => $cleanUp['invFrom'], 'total' => $cleanUp['invTotal'],
            'older' => $cleanUp['invOlder'], 'newer' => $cleanUp['invNewer'], 'olderCall' => 'olderInvitations', 'newerCall' => 'newerInvitations', 'pager' => __('admin.members.inv_pager_label'),
            'call' => 'askRevoke', 'label' => __('admin.members.rv_ok'), 'icon' => 'ri-mail-close', 'aria' => fn (string $email): string => __('admin.members.clean_revoke_aria', ['email' => $email])],
    ];
@endphp
<section aria-labelledby="members-clean-h">
    <div class="flex flex-col gap-1.5 px-4 pt-1 pb-3">
        <h3 id="members-clean-h" tabindex="-1" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.members.clean_title') }}</h3>
        <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]">{{ __('admin.members.clean_text') }}</p>
        @if ($cleanUp['empty'])
            <p class="m-0 max-w-[62ch] text-body text-text-muted [text-wrap:pretty]" data-state="empty">{{ __('admin.members.clean_empty') }}</p>
        @endif
    </div>
    @foreach ($parts as $part)
        @continue($part['rows'] === [])
        <div wire:key="cl-{{ $part['key'] }}">
            <h4 id="members-clean-{{ $part['key'] }}" class="mx-4 mt-3 mb-1.5 text-body font-semibold text-text-strong">{{ $part['title'] }} <span class="ms-1 font-medium text-text-muted">{{ $num($part['total']) }}</span></h4>
            <ul class="m-0 list-none border-t border-border p-0" aria-labelledby="members-clean-{{ $part['key'] }}">
                @foreach ($part['rows'] as $row)
                    <li wire:key="cl-{{ $part['key'] }}-{{ $row['ulid'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-2.5 last:border-b-0">
                        <div class="min-w-0 flex-[1_1_12.5rem] [overflow-wrap:anywhere]"><b class="block font-semibold text-text-strong">{{ $row['name'] }}</b><span class="text-small text-text-muted">{{ $row['sub'] }}</span></div>
                        @if ($row['why'] === null)
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" class="any-pointer-coarse:min-h-hit" :aria-label="$part['aria']($row['name'])"
                                wire:click="{{ $part['call'] }}({{ Js::from($row['ulid']) }})"><x-bs-admin::icon :name="$part['icon']" class="size-4" /> {{ $part['label'] }}</x-bs-admin::button>
                        @else
                            <span class="text-small text-text-muted">{{ $row['why'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($part['older'] !== null || $part['newer'] !== null)
                <x-bs-admin::list.pager :older="$part['older']" :newer="$part['newer']" :older-call="$part['olderCall']" :newer-call="$part['newerCall']" :sizes="[]"
                    :label="$part['pager']" :prev="__('admin.members.prev')" :next="__('admin.members.next')">
                    <span class="text-small text-text-muted">{{ __('admin.rd.range', ['from' => $num($part['from']), 'to' => $num($part['from'] + count($part['rows']) - 1), 'n' => $num($part['total'])]) }}</span>
                </x-bs-admin::list.pager>
            @endif
        </div>
    @endforeach
</section>
