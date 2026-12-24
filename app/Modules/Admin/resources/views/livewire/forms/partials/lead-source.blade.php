{{-- «Khách đến từ đâu», under the time it was sent: the ad platform's name (Facebook also puts its id
     on the links of ordinary posts, so its line says «quảng cáo hoặc bài đăng») and the campaign tags of
     the page the contact was sent from (LeadSource; only what is stored has a line, shown as stored),
     or the one sentence saying nothing came with it, which is not a fault. --}}
@php
    use App\Modules\Admin\Support\Leads\LeadSource;

    $row = 'grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 border-t border-border py-2 text-body first:border-t-0 @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]';
@endphp
<section class="flex min-w-0 flex-col gap-2" aria-labelledby="kl-src-h">
    <h3 id="kl-src-h" class="m-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold leading-[1.45] text-text-strong">{{ __('leads.source_title') }}</h3>
    @if ($source !== null)
        <dl class="m-0 grid grid-cols-[minmax(0,1fr)]">
            @foreach (LeadSource::FIELDS as $field)
                @if ($source[$field] !== '')
                    <div class="{{ $row }}">
                        <dt class="text-text-muted">{{ __('leads.'.LeadSource::LABELS[$field]) }}</dt>
                        @if ($field === 'ad')
                            <dd class="m-0 text-text-strong [overflow-wrap:anywhere]"><span class="flex items-start gap-1.5"><x-bs-admin::icon name="ri-advertisement" class="mt-0.5 size-4 shrink-0 text-primary-text" /><span class="min-w-0">{{ $source[$field] === 'Facebook' ? __('leads.source_ad_from_facebook') : __('leads.source_ad_from', ['platform' => $source[$field]]) }}</span></span></dd>
                        @else
                            <dd class="m-0 whitespace-pre-wrap text-text-strong [overflow-wrap:anywhere]">{{ $source[$field] }}</dd>
                        @endif
                    </div>
                @endif
            @endforeach
        </dl>
        <small class="block text-caption text-text-muted">{{ __($source['ad'] !== '' ? 'leads.source_hint_ad' : 'leads.source_hint_no_ad') }}</small>
    @else
        <p class="m-0 flex items-start gap-2 text-body text-text [overflow-wrap:anywhere]"><x-bs-admin::icon name="ri-compass-3" class="mt-0.5 size-4 shrink-0 text-text-muted" /><span class="min-w-0">{{ __('leads.source_none') }}</span></p>
    @endif
</section>
