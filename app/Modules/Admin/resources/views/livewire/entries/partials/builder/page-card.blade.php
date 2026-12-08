{{-- «Trang này» (board 27:812-819): how many blocks the page holds and how big it is against what a save
     accepts (ValidPageJson), and the language being edited; past either limit it says why the page
     cannot be saved yet and what to do. Takes $builder and $localeLabel. --}}
<section class="pb-card" aria-labelledby="pb-page-h">
    <h2 class="pb-card__h" id="pb-page-h">{{ __('entries.pb.page') }}</h2>
    <dl class="pb-kv" @if ($builder['over']) data-over @endif>
        <div><dt>{{ __('entries.pb.page_blocks') }}</dt><dd class="pb-cap">{{ $builder['count'] }} / {{ $builder['maxBlocks'] }}</dd></div>
        <div><dt>{{ __('entries.pb.page_size') }}</dt><dd class="pb-cap">{{ $builder['kb'] }} / {{ $builder['maxKb'] }} KB</dd></div>
        <div><dt>{{ __('entries.pb.page_lang') }}</dt><dd>{{ $localeLabel }}</dd></div>
    </dl>
    @if ($builder['over'])
        <p class="pb-over" role="alert">
            <x-bs-admin::icon name="ri-error-warning" class="size-4 shrink-0" />{{ __('entries.pb.page_over', ['blocks' => $builder['maxBlocks'], 'kb' => $builder['maxKb']]) }}
        </p>
    @endif
</section>
