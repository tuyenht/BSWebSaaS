{{-- «Dịch vụ thêm»: ticked to be quoted apart; no price or total here changes with them. --}}
<div class="{{ $card }}" data-nw-services>
    <div class="{{ $body }}">
        <h2 class="{{ $h2 }}"><span id="nw-services-h">{{ __('admin.nw.svc_title') }}</span> <span id="nw-services-d" class="text-small font-normal text-text-muted">· {{ __('admin.nw.svc_lead') }}@if ($pricePage !== null) <a href="{{ $pricePage }}" target="_blank" rel="noopener" class="text-primary-text underline">{{ __('admin.nw.svc_more') }}<span class="sr-only"> {{ __('forms.opens_in_new_tab') }}</span></a>@endif</span></h2>
        <div role="group" aria-labelledby="nw-services-h" aria-describedby="nw-services-d" class="grid grid-cols-[repeat(auto-fill,minmax(min(16.25rem,100%),1fr))] gap-x-4">
            @foreach ($serviceRows as $service)
                <label wire:key="nw-service-{{ $service['code'] }}" data-nw-service="{{ $service['code'] }}" class="flex min-h-control min-w-0 cursor-pointer items-start gap-2 border-b border-dashed border-border py-2 text-body text-text any-pointer-coarse:min-h-hit">
                    <input type="checkbox" value="{{ $service['code'] }}" wire:model="services" class="tick-box mt-0.5 shrink-0">
                    <span class="min-w-0 [overflow-wrap:anywhere]"><b class="font-semibold text-text-strong">{{ $service['name'] }}</b><br><span class="tabular-nums">{{ $service['price'] }}</span>@if ($service['note'] !== '')<br><span class="text-small text-text-muted">{{ $service['note'] }}</span>@endif</span>
                </label>
            @endforeach
        </div>
    </div>
</div>
