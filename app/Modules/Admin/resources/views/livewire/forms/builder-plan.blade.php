<div class="flex flex-col gap-3">
    <header class="flex flex-col gap-1">
        <h1 class="m-0 min-w-0 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ __('form_builder.title') }}</h1>
    </header>

    {{-- The site's plan has no contacts module: said before any permission question, and no form is read. Board
         15's locked card: with the platform's upgrade invitation on, «Biểu mẫu chưa có trong gói của website»
         and «Xem gói nâng cấp» (to the support mailbox, as every plan lock asks for a higher plan today; a member who may not take one reads
         whom to ask, x-plan-lock); off,
         the neutral «Chưa bật cho website này» and «Liên hệ hỗ trợ». --}}
    @php($upsell = app(\App\Modules\Admin\Support\UpgradeInvitation::class)->isOn())
    <x-bs-admin::card flush role="status" data-state="plan" :data-upsell="$upsell ? '1' : '0'" class="min-w-0">
        <div class="flex max-w-160 flex-col items-start gap-3 px-6 py-8">
            <x-bs-admin::icon name="ri-lock" class="size-[calc(2rem+var(--user-text-boost))] text-primary-text" />
            <h2 class="m-0 text-[calc(1.125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $upsell ? __('form_builder.plan_up_title') : __('form_builder.plan_title') }}</h2>
            <p class="m-0 text-body text-text [text-wrap:pretty]">{{ $upsell ? __('form_builder.plan_up_text') : __('form_builder.plan_text') }}</p>
            @if ($upsell)
                <x-bs-admin::plan-lock tone="primary" size="md" icon="ri-vip-crown" :href="$supportMail !== '' ? 'mailto:'.$supportMail : ''" />
            @elseif ($supportMail !== '')
                <x-bs-admin::button variant="outline" color="secondary" :navigate="false" :href="'mailto:'.$supportMail">
                    <x-bs-admin::icon name="ri-customer-service-2" class="size-4" /> {{ __('form_builder.plan_support') }}
                </x-bs-admin::button>
            @endif
        </div>
    </x-bs-admin::card>
</div>
