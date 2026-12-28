{{-- the published words of a field the member and a colleague both changed; the field points here --}}
<div id="cn-{{ $part }}-cmp" wire:key="cn-{{ $part }}-cmp" class="mt-1.5 break-words rounded-md border-l-[3px] border-warning-text bg-warning-soft px-2.5 py-2 text-caption leading-normal text-text">
    @if ($entry['words'] === '')
        {{ __('admin.int.cn.cmp_blank', ['n' => $entry['version']]) }}
    @else
        <b class="block font-semibold text-warning-text">{{ $entry['author'] !== ''
            ? __('admin.int.cn.cmp_head', ['n' => $entry['version'], 'name' => $entry['author']])
            : __('admin.int.cn.cmp_head_anon', ['n' => $entry['version']]) }}</b>{{ $entry['words'] }}
    @endif
</div>
