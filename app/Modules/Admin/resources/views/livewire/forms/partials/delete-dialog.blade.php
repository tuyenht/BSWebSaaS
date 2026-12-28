{{-- «Xóa»: no Trash, so the question names the leads that go too and offers «Tắt biểu mẫu» while the form is on and has leads --}}
@php
    $num = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $del = $deleting;
    $delLeads = $del === null ? 0 : $del['leads'];
    $delPhrase = $delLeads > $cap ? __('form_builder.leads_over', ['n' => $num($cap)]) : trans_choice('form_builder.leads_n', $delLeads, ['n' => $num($delLeads)]);
    $delName = $del['name'] ?? '';
    $delAlt = $del !== null && $delLeads > 0 && $del['active'];
@endphp
<x-bs-admin::confirm-dialog model="confirmOpen" danger icon="ri-delete-bin-6" ok-icon="ri-delete-bin-6"
    :title="$delLeads > 0 ? __('form_builder.del_title_leads', ['name' => $delName, 'leads' => $delPhrase]) : __('form_builder.del_title', ['name' => $delName])"
    :ok="$delLeads > 0 ? __('form_builder.del_ok_leads', ['leads' => $delPhrase]) : __('form_builder.del_ok')"
    confirm="confirmDelete" cancel="cancelDelete">
    @if ($del !== null)
        <p class="m-0 [overflow-wrap:anywhere]">{{ $delLeads > 0 ? __('form_builder.del_text_leads', ['leads' => $delPhrase]) : __('form_builder.del_text') }}</p>
        @if ($delAlt)
            <x-bs-admin::alert color="info" role="note" class="mt-1">
                <b class="font-semibold">{{ __('form_builder.del_suggest_q') }}</b> {{ __('form_builder.del_suggest', ['leads' => $delPhrase]) }}
            </x-bs-admin::alert>
        @endif
    @endif
    @if ($delAlt)
        <x-slot:alt>
            <x-bs-admin::button variant="outline" color="secondary" wire:click="switchOffInstead">
                <x-bs-admin::icon name="ri-pause-circle" class="size-ic" /> {{ __('form_builder.del_off') }}
            </x-bs-admin::button>
        </x-slot:alt>
    @endif
</x-bs-admin::confirm-dialog>
