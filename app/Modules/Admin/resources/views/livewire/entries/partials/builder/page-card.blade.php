{{-- «Trang này» (board 27:812-819): how many blocks the page holds and how big it is against what a save
     accepts (ValidPageJson), and the language being edited; past either limit it says why the page
     cannot be saved yet and what to do. Takes $builder and $localeLabel. --}}
<section class="pb-card" aria-labelledby="pb-page-h">
    <h2 class="pb-card__h" id="pb-page-h">{{ __('entries.pb.page') }}</h2>
    <dl class="pb-kv" @if ($builder['over']) data-over @endif>
        <div><dt>{{ __('entries.pb.page_blocks') }}</dt><dd class="pb-cap">{{ $builder['count'] }} / {{ $builder['maxBlocks'] }}</dd></div>
        <div class="flex-wrap"><dt>{{ __('entries.pb.page_size') }}</dt><dd class="pb-cap">{{ __('entries.pb.page_used', ['pct' => $builder['pct']]) }}</dd>
            <dd class="basis-full">
                <div class="h-1.5 overflow-hidden rounded-full bg-border" role="progressbar" aria-label="{{ __('entries.pb.page_size') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $builder['pct'] }}">
                    <span @class(['block h-full rounded-full', 'bg-danger-text' => $builder['over'], 'bg-warning-text' => ! $builder['over'] && $builder['pct'] >= 80, 'bg-primary-text' => ! $builder['over'] && $builder['pct'] < 80]) style="width: {{ $builder['pct'] }}%"></span>
                </div>
                <span class="mt-1 block font-normal text-text-muted">{{ $builder['kb'] }} / {{ $builder['maxKb'] }} KB</span>
            </dd>
        </div>
        <div><dt>{{ __('entries.pb.page_lang') }}</dt><dd>{{ $localeLabel }}</dd></div>
    </dl>
    @if ($builder['over'])
        <p class="pb-over" role="alert">
            <x-bs-admin::icon name="ri-error-warning" class="size-4 shrink-0" />{{ __('entries.pb.page_over') }}
        </p>
    @endif
</section>
