{{-- «Yêu cầu chất lượng»: what is asked of the AI in the customer's place, only what the instructions hold. --}}
<x-bs-admin::modal size="narrow" state="rules" close="rules = false" :title="__('entries.write_ai.quality_title')" :subtitle="__('entries.write_ai.quality_sub')">
    @foreach (['shape' => ['ri-layout-2', 4], 'trust' => ['ri-shield-star', 4]] as $group => [$icon, $count])
        <div class="flex flex-col gap-2">
            <h3 class="m-0 flex items-center gap-2 text-caption font-bold text-text-strong"><x-bs-admin::icon :name="$icon" class="size-(--icon-md) shrink-0 text-primary-text" />{{ __('entries.write_ai.quality_'.$group) }}</h3>
            <ul class="m-0 flex list-none flex-col gap-1.5 p-0">
                @for ($i = 1; $i <= $count; $i++)
                    <li class="flex items-start gap-2 text-caption text-text"><x-bs-admin::icon name="ri-check" class="mt-0.5 size-(--icon-sm) shrink-0 text-success-text" />{{ __('entries.write_ai.quality_'.$group.'_'.$i) }}</li>
                @endfor
            </ul>
        </div>
    @endforeach
    <x-slot:footer><x-bs-admin::button x-on:click="hide()">{{ __('entries.write_ai.quality_ok') }}</x-bs-admin::button></x-slot:footer>
</x-bs-admin::modal>
