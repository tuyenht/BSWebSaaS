{{--
    "Phiên đã hết hạn" when this device keeps unsaved text (design board 25), all hidden until
    admin-session.js (expiredExit) finds some: the step that asks before «Xoá và thoát» (in place of
    the buttons; the red line when the server could not say), the wiped state's preview of the sign-in's
    one-time notice, and the preview of «Khôi phục» the editor shows after signing in again.
--}}
<div class="te-ask" role="group" aria-labelledby="te-ask-q" data-te-ask hidden>
    <p class="te-l" id="te-ask-q"><b>{{ __('errors.warn.wipe_exit_ask') }}</b> {{ __('errors.warn.wipe_exit_note') }}</p>
    {{-- inserted when the server could not say, so a screen reader hears it (as the dialog's x-if) --}}
    <template data-te-ask-err><p class="te-werr" role="alert">
        <x-bs-admin::icon name="ri-wifi-off" class="size-5 shrink-0" /><span>{{ __('errors.warn.wipe_exit_failed') }}</span>
    </p></template>
    <div class="te-acts">
        <x-bs-admin::button variant="outline" color="secondary" data-te-ask-back>
            <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" /><span>{{ __('admin.back') }}</span>
        </x-bs-admin::button>
        <x-bs-admin::button color="danger" data-te-ask-go>
            <x-bs-admin::icon name="ri-delete-bin" class="size-4" data-te-go-idle />
            <x-bs-admin::icon name="ri-loader-4" class="size-4 motion-safe:animate-spin" data-te-go-busy hidden />
            <span data-te-go-label data-te-idle="{{ __('errors.warn.wipe_exit_go') }}" data-te-busy="{{ __('errors.warn.wipe_busy') }}">{{ __('errors.warn.wipe_exit_go') }}</span>
        </x-bs-admin::button>
    </div>
</div>
<div class="te-box" data-te-wiped hidden>
    <div class="te-box-t">{{ __('errors.expired.wiped_preview') }}</div>
    <div class="te-signin" role="group" aria-label="{{ __('errors.expired.wiped_preview_label') }}">
        <x-bs-admin::icon name="ri-checkbox-circle" class="size-5 shrink-0" /><span>{{ __('errors.warn.wiped') }}</span>
    </div>
</div>
<div class="te-box" data-te-restore hidden>
    <div class="te-box-t">{{ __('errors.expired.restore_preview') }}</div>
    <div class="te-rst" role="group" aria-label="{{ __('errors.expired.restore_preview_label') }}">
        <x-bs-admin::icon name="ri-history" class="size-5 shrink-0" />
        <span data-te-restore-line data-te-tpl="{{ __('errors.expired.restore_line', ['time' => '__T__']) }}"></span>
        <span class="te-fake te-fake-pri" aria-hidden="true">{{ __('entries.ed.kept_restore') }}</span>
        <span class="te-fake" aria-hidden="true">{{ __('entries.ed.kept_drop') }}</span>
    </div>
</div>
