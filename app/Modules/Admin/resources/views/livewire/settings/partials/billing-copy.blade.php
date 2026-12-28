{{-- One value to copy: its name, the value and «Sao chép» (design board c-thanh-toan-hoa-don, .km-cp), with the
     board's line once it is copied, or, when the browser will not, the value to copy by hand. «Sao chép» ends the row
     at every width: where the three do not fit side by side, the name goes above the value.
     The line that it is copied goes after 5 seconds; either line goes before each copy, so copying the same row again
     is read out again. The value to copy by hand stays: it takes the time it takes. --}}
<div class="@container w-full min-w-0">
<div x-data="{
         said: null, off: null,
         copy(text) {
             clearTimeout(this.off);
             this.said = null;
             const done = (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(() => 'ok', () => 'no');
             this.$nextTick(() => done.then((said) => {
                 clearTimeout(this.off);
                 this.said = said;
                 this.off = said === 'ok' ? setTimeout(() => this.said = null, 5000) : null;
             }));
         },
     }" @class(['flex w-full min-w-0 flex-wrap items-center justify-between gap-2 py-2', 'border-b border-border' => $line ?? true])>
    <span class="min-w-[7.5rem] text-small text-text-muted @max-[27rem]:w-full">{{ $label }}</span>
    <b @class(['min-w-0 flex-[1_1_8.75rem] @max-[27rem]:flex-[1_1_0%] text-lead font-semibold text-text-strong [overflow-wrap:anywhere]', 'font-mono' => $mono])>{{ $value }}</b>
    <x-bs-admin::button variant="outline" color="secondary" :aria-label="__('admin.copy').' '.\Illuminate\Support\Str::lcfirst($label)"
        x-on:click="copy({{ \Illuminate\Support\Js::from($copy) }})">
        <x-bs-admin::icon name="ri-file-copy" class="size-ic shrink-0" /> {{ __('admin.copy') }}
    </x-bs-admin::button>
    <x-bs-admin::sr-live x-text="said === null ? '' : $refs[said].textContent.trim()"></x-bs-admin::sr-live>
    <div class="w-full" x-show="said !== null" x-cloak>
        <div x-ref="ok" x-show="said === 'ok'"><x-bs-admin::alert color="info" icon="ri-check" role="presentation">{{ __('admin.bl.copied', ['what' => \Illuminate\Support\Str::lcfirst($label)]) }}</x-bs-admin::alert></div>
        <div x-ref="no" x-show="said === 'no'"><x-bs-admin::alert color="warning" icon="ri-information" role="presentation">{{ __('admin.domains_copy_failed', ['text' => $copy]) }}</x-bs-admin::alert></div>
    </div>
</div>
</div>
