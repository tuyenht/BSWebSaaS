@props([
    // what the button says of the month's AI words (Livewire\Concerns\SuggestsSeoPair::$seoAi)
    'ai',
    // the pair to preview, with its language's name; null: none
    'proposal' => null,
    'failed' => false,
    // the form holds no text the run would read ($seoAi['blank']), and both fields hold something, as the server read them
    'noBody' => false,
    'filled' => false,
    // «bài» / «trang»
    'doc' => '',
    'locale' => 'vi',
    // the id of the Google title field, which takes the focus once a suggestion is used
    'id' => 'seo',
])
@php
    use Illuminate\Support\Js;

    // «Gợi ý tiêu đề & mô tả» (design 07, the Google card): the AI button with the words left, why it is off,
    // the preview of a suggestion and the box of a call that gave none. What is typed changes the button at
    // once, with no request ($wire). Whether the form holds text the run would read is the server's reading
    // ($seoAi['blank']); the one thing the browser adds is text typed in a written body since, which lights
    // the button before the next draw. A click on a lit button always asks the server, which refuses by itself.
    $texts = [
        'noBody' => __('entries.seo_ai.no_body', ['doc' => $doc]),
        'noBodyTip' => __('entries.seo_ai.no_body_tip', ['doc' => $doc]),
        'first' => __('entries.seo_ai.btn'),
        'again' => __('entries.seo_ai.btn_again'),
        'busy' => __('entries.seo_ai.busy'),
    ];
    $why = $ai['off'] ?? ($noBody ? $texts['noBody'] : $ai['short']);
    $tip = $ai['off'] ?? ($noBody ? $texts['noBodyTip'] : ($ai['short'] !== null ? $ai['shortTip'] : ($filled ? $ai['again'] : $ai['fill'])));
    $glyph = 'size-(--icon-sm) shrink-0';
    // no word at all: that line stands in place of the reason, and the button is described by it
    $out = $ai['out'] ?? null;
    $whyId = $id.($out !== null ? '-ai-out' : '-ai-why');
@endphp
<div data-seo-suggest class="flex flex-col gap-2.5 rounded-lg border border-border bg-surface-muted px-3 py-2.5" x-data="{
         t: {{ Js::from($texts) }},
         busy: false,
         get noBody() {
             if ($wire.prose && String($wire.bodyHtml ?? '').replace(/<[^>]*>|&amp;nbsp;/g, ' ').trim() !== '') return false;
             return $wire.seoAi.blank === true;
         },
         get filled() { return String($wire.seoTitle ?? '').trim() !== '' && String($wire.seoDescription ?? '').trim() !== '' },
         get why() { const ai = $wire.seoAi; return ai.off ?? (this.noBody ? this.t.noBody : ai.short) ?? '' },
         get tip() {
             const ai = $wire.seoAi;
             return this.busy ? this.t.busy : ai.off ?? (this.noBody ? this.t.noBodyTip : ai.short !== null ? ai.shortTip : this.filled ? ai.again : ai.fill);
         },
         get off() { return this.why !== '' },
         async ask() {
             if (this.busy) return;
             if (this.off) { $dispatch('bs-toast', { text: this.tip }); return }
             this.busy = true;
             this.$refs.ask.focus();
             try { await $wire.suggestSeo() } catch (e) {}
             this.busy = false;
         },
     }">
    <div class="flex min-w-0 items-start gap-2">
        <x-bs-admin::icon name="ri-sparkling-2" class="size-(--icon-md) shrink-0 text-primary-text" />
        <span class="min-w-0 flex-1 text-caption text-pretty text-text-muted">{{ __('entries.seo_ai.intro') }}</span>
    </div>
    <div class="flex flex-wrap items-center gap-2.5">
        @if ($ai['quota'] !== null)
            <span data-seo-quota class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap text-caption text-text-muted" title="{{ $ai['quotaTip'] ?? $tip }}">
                <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph" />{{ $ai['quota'] }}
            </span>
        @endif
        <div class="ms-auto inline-flex min-w-0">
            <x-bs-admin::button size="sm" data-seo-ask x-ref="ask" title="{{ $tip }}" x-bind:title="tip"
                                aria-disabled="{{ $why !== null ? 'true' : 'false' }}" x-bind:aria-disabled="off ? 'true' : 'false'" x-bind:aria-busy="busy ? 'true' : 'false'"
                                :aria-describedby="$why !== null ? $whyId : null" x-bind:aria-describedby="off ? ($wire.seoAi.out ? '{{ $id }}-ai-out' : '{{ $id }}-ai-why') : null"
                                x-on:click="ask()">
                <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph" x-show="! busy" />
                <x-bs-admin::icon name="ri-loader-4" :class="$glyph.' animate-spin motion-reduce:animate-none'" x-show="busy" x-cloak />
                <span x-text="busy ? t.busy : (filled ? t.again : t.first)">{{ $filled ? $texts['again'] : $texts['first'] }}</span>
            </x-bs-admin::button>
        </div>
    </div>
    @if ($out !== null)
        <x-bs-admin::ai-words-out id="{{ $id }}-ai-out" wire:key="{{ $id }}-ai-out" class="-mx-3" :may="$out['may']" :url="$out['url']" />
    @endif
    <span id="{{ $id }}-ai-why" data-seo-why class="flex items-start gap-1.5 text-caption text-text-muted" x-show="off && ! busy && ! $wire.seoAi.out" @if ($why === null || $out !== null) x-cloak @endif>
        <x-bs-admin::icon name="ri-information" :class="$glyph.' mt-px'" /><span class="min-w-0 [overflow-wrap:anywhere]" x-text="why">{{ $why }}</span>
    </span>
    @if ($failed)
        <div wire:key="{{ $id }}-ai-err" x-show="! busy" class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md border border-danger-text/35 bg-danger-text/5 px-3 py-2">
            <x-bs-admin::field-error class="min-w-0 flex-[1_1_200px]">{{ __('entries.seo_ai.err_failed') }}</x-bs-admin::field-error>
            <x-bs-admin::button variant="outline" color="neutral" x-on:click="ask()"><x-bs-admin::icon name="ri-refresh" :class="$glyph" />{{ __('entries.seo_ai.retry') }}</x-bs-admin::button>
        </div>
    @endif
    @if ($proposal !== null)
        <div wire:key="{{ $id }}-ai-pv" x-show="! busy" data-seo-proposal role="group" aria-labelledby="{{ $id }}-ai-pv-t" class="flex flex-col gap-2.5 rounded-md border border-border bg-surface px-3 py-2.5">
            <span id="{{ $id }}-ai-pv-t" class="text-small font-semibold text-text-strong">{{ __('entries.seo_ai.preview', ['lang' => $proposal['lang']]) }}</span>
            <div class="flex min-w-0 flex-col gap-0.5">
                <span class="text-caption text-text-muted">{{ __('entries.seo_ai.preview_title', ['n' => mb_strlen($proposal['title'])]) }}</span>
                <span lang="{{ $locale }}" class="text-lead [overflow-wrap:anywhere] text-primary-text">{{ $proposal['title'] }}</span>
            </div>
            <div class="flex min-w-0 flex-col gap-0.5">
                <span class="text-caption text-text-muted">{{ __('entries.seo_ai.preview_description', ['n' => mb_strlen($proposal['description'])]) }}</span>
                <span lang="{{ $locale }}" class="text-small [overflow-wrap:anywhere] text-text">{{ $proposal['description'] }}</span>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-bs-admin::button data-seo-accept x-on:click="$wire.acceptSeo().then(() => document.getElementById('{{ $id }}-title')?.focus())"><x-bs-admin::icon name="ri-check" :class="$glyph" />{{ __('entries.seo_ai.accept') }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="neutral" x-on:click="ask()"><x-bs-admin::icon name="ri-refresh" :class="$glyph" />{{ __('entries.seo_ai.other') }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="neutral" data-seo-drop x-on:click="$refs.ask.focus(); $wire.dropSeo()"><x-bs-admin::icon name="ri-close" :class="$glyph" />{{ __('entries.seo_ai.drop') }}</x-bs-admin::button>
            </div>
            <span class="text-caption text-text-muted">{{ __($filled ? 'entries.seo_ai.preview_note_over' : 'entries.seo_ai.preview_note') }}</span>
        </div>
    @endif
</div>
