{{-- «Dừng» of the AI run. Pressed, it keeps the focus and says it is stopping ($mark: the attribute the root finds it by). --}}
<button type="button" {{ $mark }} class="{{ $gbtn }} aria-disabled:cursor-not-allowed aria-disabled:border-border-strong aria-disabled:bg-surface-hover aria-disabled:text-text-muted"
        aria-disabled="false" x-bind:aria-disabled="aiStop ? 'true' : 'false'" x-on:click="aiStopPress()">
    <x-bs-admin::icon name="ri-stop-circle" class="{{ $sm }}" /><span x-text="aiStop ? {{ \Illuminate\Support\Js::from(__('admin.mt_ai_stopping_btn')) }} : {{ \Illuminate\Support\Js::from(__('admin.mt_ai_stop')) }}">{{ __('admin.mt_ai_stop') }}</span>
</button>
