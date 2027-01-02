@php
    use App\Modules\Billing\Actions\ResumeIdleSite;
    use Illuminate\Support\Number;

    $suspend = $mode === 'suspend';
    $many = count($sites) > 1;
    $num = Number::format(count($sites), locale: app()->getLocale());
    $one = $sites[0]['name'] ?? '';
    $statuses = array_column($sites, 'status');
    $paused = in_array('paused', $statuses, true);
    $onlyPaused = $paused && ! in_array('suspended', $statuses, true);
    $ph = __($suspend ? 'admin.psites.st_suspend_ph' : 'admin.psites.st_resume_ph');
    $retry = $failure !== '';
    $title = match (true) {
        $sites === [] => '',
        $many => __($suspend ? 'admin.psites.st_suspend_title_n' : 'admin.psites.st_resume_title_n', ['n' => $num]),
        default => __($suspend ? 'admin.psites.st_suspend_title' : 'admin.psites.reopen_title', ['name' => $one]),
    };
    $ok = match (true) {
        $retry => __('admin.list.retry'),
        $many => __($suspend ? 'admin.psites.st_suspend_ok_n' : 'admin.psites.st_resume_ok_n', ['n' => $num]),
        default => __($suspend ? 'admin.psites.st_suspend_ok' : 'admin.psites.reopen_ok'),
    };
    // after a try that did some of them: what is done, what was left and what is paused now, then what failed
    $made = count($done) + $trials;
    $failed = match (true) {
        ! $many && $onlyPaused => __('admin.psites.reopen_failed'),
        ! $many => __($suspend ? 'admin.psites.st_suspend_failed' : 'admin.psites.st_resume_failed'),
        default => __($suspend ? 'admin.psites.st_suspend_failed_n' : 'admin.psites.st_resume_failed_n', ['n' => $num]),
    };
    $failed = implode(' ', array_filter([
        $made > 0 ? __($suspend ? 'admin.psites.st_suspend_done_n' : 'admin.psites.st_resume_done_n', ['n' => Number::format($made, locale: app()->getLocale())]) : '',
        $changed > 0 ? __('admin.psites.st_left_changed', ['n' => Number::format($changed, locale: app()->getLocale())]) : '',
        $kept !== [] ? __('admin.psites.st_left_paused_names', ['names' => implode(' · ', $kept)]) : '',
        $failed,
    ]));
@endphp
{{-- One dialog for the website list and the website page. A page opens it with $dispatch('open-site-status', { mode, ulids }).
     While it works it does not close, so its answer is always seen. Closed after a try that failed for some
     websites only, it says what became of the others (dismissed()). --}}
<div x-data x-on:open-site-status.window="$wire.open($event.detail.mode, $event.detail.ulids)">
    <x-bs-admin::modal model="isOpen" size="form" dismiss="dismissed" describedby="wn-status-d" wire:loading.attr="aria-busy" wire:target="submit"
        :title="$title" :close-label="__('admin.psites.reopen_close')">
        @if ($sites !== [])
            <p id="wn-status-d" class="m-0 text-body text-text">
                @if ($suspend)
                    {{ __($many ? 'admin.psites.st_suspend_body_n' : 'admin.psites.st_suspend_body') }}
                @else
                    {{ __($onlyPaused ? 'admin.psites.reopen_body' : 'admin.psites.st_resume_body') }}
                    @if ($byTrial){{ __('admin.psites.st_resume_body_trial') }}@endif
                @endif
            </p>
            @if ($failure !== '')
                <div id="wn-status-fail" tabindex="-1" class="rounded">
                    <x-bs-admin::alert color="danger" icon="ri-close-circle">{{ $failed }}</x-bs-admin::alert>
                </div>
            @endif
            @if ($many)
                <p class="m-0 text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ implode(' · ', array_column($sites, 'name')) }}</p>
            @endif
            @include('admin::livewire.platform.sites.partials.reason', ['id' => 'wn-status-reason', 'key' => $mode, 'missing' => $tried && ! ResumeIdleSite::saysSomething($reason), 'ph' => $ph])
        @endif

        <x-slot:footer>
            {{-- the way out takes the focus first (board 04) --}}
            <x-bs-admin::button variant="outline" color="secondary" autofocus x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
            @if ($sites !== [])
                <x-bs-admin::button :color="$suspend ? 'danger' : 'primary'" wire:key="wn-status-ok-{{ $mode }}" wire:click="submit" wire:loading.attr="disabled" wire:target="submit">
                    <x-bs-admin::icon :name="$retry ? 'ri-refresh' : ($suspend ? 'ri-pause-circle' : 'ri-play-circle')" class="size-4" wire:loading.remove wire:target="submit" />
                    <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="submit" />
                    <span wire:loading.remove wire:target="submit">{{ $ok }}</span>
                    <span wire:loading wire:target="submit">{{ __($suspend ? 'admin.psites.st_suspending' : 'admin.psites.reopen_working') }}</span>
                </x-bs-admin::button>
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" :seq="$toastSeq" dismiss="dismissToast" :undo="$undoable !== [] ? 'undo' : null" />
</div>
