@props(['help'])
{{-- How to reach the platform's support desk (Errors\SupportChannels::all()): one row per channel that is
     set, call · Zalo · email, each with its value. On the dashboard's «Cần giúp?» card and at the end of
     every screen's «Hướng dẫn». The icon's size is its wrapper's text size, as the guide's drawer sizes its icons. --}}
@foreach ([['tel', 'phone', 'ri-phone', 'dash.help_call', false], ['zaloHref', 'zalo', 'ri-chat-3', 'dash.help_zalo', true], ['mailto', 'email', 'ri-mail', 'dash.help_mail', false]] as [$href, $value, $icon, $label, $blank])
    @if ($help[$href] !== '')
        <a href="{{ $help[$href] }}" @if ($blank) target="_blank" rel="noopener" @endif
           class="flex min-h-hit min-w-0 items-center gap-2.5 rounded-md border border-border px-3 py-2 text-text transition-colors hover:bg-surface-hover hover:text-text-strong">
            <span class="inline-flex shrink-0 text-[calc(1.0625rem+var(--user-text-boost))] text-primary-text"><x-bs-admin::icon :name="$icon" class="size-[1em]" /></span>
            <span class="min-w-0 flex-auto">{{ __($label) }}</span>
            <strong class="text-right font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $help[$value] }}</strong>
        </a>
    @endif
@endforeach
