{{-- Video-embed dialog (WithMediaLibraryPicker trait; board 06 «Chèn video»): paste a youtube/vimeo URL
     (any common shape), then the player options — play on its own (muted), play again from the start,
     show the player's bar — and the frame shape; the server builds the canonical responsive embed.
     The switches and the frame shape live in the browser until «Chèn video» sends them with the
     address (no request per click); the line under the field names the host as the address is typed,
     and the insert button waits until it does. The server checks everything again on insert. --}}
@if ($showVideoDialog)
    <div class="fixed inset-0 z-90 flex items-center justify-center bg-black/50 p-4"
         x-data="{
             url: @js($videoUrl),
             autoplay: @js($videoAutoplay), loop: @js($videoLoop), controls: @js($videoControls), ratio: @js($videoRatio),
             get kind() {
                 const raw = this.url.trim();
                 if (! /^https?:\/\//i.test(raw)) { return null; }
                 let u; try { u = new URL(raw); } catch (e) { return null; }
                 const host = u.hostname.toLowerCase(), path = u.pathname, v = u.searchParams.get('v');
                 if (['www.youtube.com', 'youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com'].includes(host)) {
                     return (v !== null ? /^[\w-]{5,20}$/.test(v) : /^\/(?:shorts|embed|live)\/[\w-]{5,20}/.test(path)) ? 'youtube' : null;
                 }
                 if (host === 'youtu.be') { return /^\/[\w-]{5,20}/.test(path) ? 'youtube' : null; }
                 if (host === 'vimeo.com' || host === 'www.vimeo.com') { return /^\/\d{6,12}(?:\/[0-9a-f]{6,20})?(?:$|\/)/.test(path) ? 'vimeo' : null; }
                 if (host === 'player.vimeo.com') { return /^\/video\/\d{6,12}/.test(path) ? 'vimeo' : null; }
                 return null;
             },
             get address() { return /^https?:\/\//i.test(this.url.trim()); },
         }"
         x-init="$nextTick(() => $refs.url.focus())"
         x-on:keydown.escape="$wire.closeVideoDialog()">
        <div role="dialog" aria-modal="true" aria-labelledby="video-embed-title" aria-describedby="video-embed-sub"
             class="flex max-h-full w-full max-w-130 flex-col overflow-y-auto overscroll-contain rounded-lg bg-surface shadow-card">
            <div class="flex items-center gap-[11px] border-b border-border px-[18px] py-[15px]">
                <span class="flex size-[34px] shrink-0 items-center justify-center rounded-lg bg-primary-soft text-[calc(1.0625rem+var(--user-text-boost))] text-primary-text" aria-hidden="true">
                    <x-bs-admin::icon name="ri-video-add" class="size-[1em]" />
                </span>
                <span class="flex min-w-0 flex-col gap-0.5">
                    <h2 id="video-embed-title" class="m-0 text-[calc(0.90625rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __($videoEditing === null ? 'catalog.video_title' : 'catalog.video_edit_title') }}</h2>
                    <span id="video-embed-sub" class="text-[calc(0.75rem+var(--user-text-boost))] text-text-muted">{{ __('catalog.video_subtitle') }}</span>
                </span>
                {{-- kept from before the board: the visible way out at the top (the board closes from «Hủy» and Esc only) --}}
                <x-bs-admin::button size="sm" variant="soft" color="primary" class="ms-auto shrink-0" wire:click="closeVideoDialog">{{ __('admin.dismiss') }}</x-bs-admin::button>
            </div>

            <div class="flex flex-col gap-3.5 px-[18px] py-4">
                <div class="flex flex-col gap-1.5">
                    <label for="video-embed-url" class="text-[calc(0.78125rem+var(--user-text-boost))] font-medium text-text">{{ __('catalog.video_url_label') }}</label>
                    <input type="url" id="video-embed-url" x-ref="url" wire:model="videoUrl"
                           x-on:input="url = $event.target.value"
                           x-on:keydown.enter.prevent="if (kind) { $wire.insertVideo() }"
                           placeholder="https://www.youtube.com/watch?v=…"
                           @error('videoUrl') aria-invalid="true" aria-describedby="video-embed-url-error" @enderror
                           class="field block w-full rounded border border-border-strong bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text">
                    {{-- A link the server could not turn into a player: the editor board's warning line under the field,
                         kept while the address is the one the server judged (the dialog's state outlives a re-render,
                         so the judged address rides on the line itself). --}}
                    @error('videoUrl')
                        <p id="video-embed-url-error" role="alert" x-ref="judged" data-url="{{ $videoUrl }}" x-show="url === $el.dataset.url" class="m-0 flex items-center gap-1.5 text-caption text-warning-text">
                            <x-bs-admin::icon name="ri-error-warning" class="size-[1em] shrink-0" />{{ $message }}
                        </p>
                    @enderror
                    <div aria-live="polite" class="flex flex-col gap-1.5">
                        <p x-show="kind" x-cloak class="m-0 flex items-center gap-1.5 text-[calc(0.75rem+var(--user-text-boost))] text-success-text">
                            <x-bs-admin::icon name="ri-checkbox-circle-line" class="size-[1em] shrink-0" />
                            <span x-show="kind === 'youtube'">{{ __('catalog.video_recognised', ['name' => 'YouTube']) }}</span>
                            <span x-show="kind === 'vimeo'">{{ __('catalog.video_recognised', ['name' => 'Vimeo']) }}</span>
                        </p>
                        {{-- typed but not playable: a full address from another host names the hosts it can play --}}
                        <p x-show="url.trim() !== '' && ! kind && ! ($refs.judged && $refs.judged.dataset.url === url)" x-cloak class="m-0 flex items-center gap-1.5 text-[calc(0.75rem+var(--user-text-boost))] text-warning-text">
                            <x-bs-admin::icon name="ri-error-warning" class="size-[1em] shrink-0" />
                            <span x-text="address ? @js(__('catalog.video_unsupported')) : @js(__('catalog.video_invalid'))"></span>
                        </p>
                    </div>
                </div>

                <div class="flex flex-col gap-0.5 rounded-md border border-border">
                    @foreach ([
                        ['videoAutoplay', 'autoplay', 'catalog.video_autoplay', $videoAutoplay],
                        ['videoLoop', 'loop', 'catalog.video_loop', $videoLoop],
                        ['videoControls', 'controls', 'catalog.video_controls', $videoControls],
                    ] as [$prop, $local, $label, $on])
                        @if (! $loop->first)
                            <div class="h-px bg-border" aria-hidden="true"></div>
                        @endif
                        <div class="flex items-center gap-3 px-[13px] py-[11px]">
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span id="video-{{ $local }}-l" class="text-[calc(0.8125rem+var(--user-text-boost))] text-text-strong">{{ __($label) }}</span>
                                @if ($local === 'autoplay')
                                    <span id="video-autoplay-h" class="text-[calc(0.75rem+var(--user-text-boost))] leading-[1.45] text-text-muted">{!! str_replace(':muted', '<b>'.e(__('catalog.video_autoplay_muted')).'</b>', e(__('catalog.video_autoplay_hint', ['muted' => ':muted']))) !!}</span>
                                @endif
                            </span>
                            <x-bs-admin::switch :checked="$on" aria-labelledby="video-{{ $local }}-l" :aria-describedby="$local === 'autoplay' ? 'video-autoplay-h' : null"
                                x-bind:aria-checked="{{ $local }} ? 'true' : 'false'"
                                x-on:click="{{ $local }} = ! {{ $local }}; $wire.$set('{{ $prop }}', {{ $local }}, false)" />
                        </div>
                    @endforeach
                </div>

                <div class="flex items-center gap-2.5" role="group" aria-labelledby="video-ratio-l">
                    <span id="video-ratio-l" class="text-[calc(0.78125rem+var(--user-text-boost))] text-text">{{ __('catalog.video_ratio') }}</span>
                    <div class="seg seg-soft">
                        @foreach (array_keys(\App\Modules\Shared\Support\VideoEmbed::RATIOS) as $ratio)
                            <button type="button" aria-pressed="{{ $videoRatio === $ratio ? 'true' : 'false' }}"
                                    x-bind:aria-pressed="ratio === @js($ratio) ? 'true' : 'false'"
                                    x-on:click="ratio = @js($ratio); $wire.$set('videoRatio', ratio, false)">{{ str_replace('/', ':', $ratio) }}</button>
                        @endforeach
                    </div>
                </div>
                {{-- a choice the dialog does not offer (only a tampered request sends one): named in the same warning tone --}}
                @foreach (['videoRatio', 'videoAutoplay', 'videoLoop', 'videoControls'] as $optionField)
                    @error($optionField)
                        <p role="alert" class="m-0 flex items-center gap-1.5 text-caption text-warning-text">
                            <x-bs-admin::icon name="ri-error-warning" class="size-[1em] shrink-0" />{{ $message }}
                        </p>
                    @enderror
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2.5 border-t border-border bg-surface-muted px-[18px] py-[13px]">
                <span class="min-w-0 flex-[1_1_170px] text-[calc(0.75rem+var(--user-text-boost))] leading-[1.45] text-text-muted">{{ __('catalog.video_card_note') }}</span>
                {{-- the buttons stay together: where the note leaves no room beside it, they all go under it, at the end of the row --}}
                <span class="ms-auto flex flex-wrap items-center justify-end gap-2.5">
                    @if ($videoEditing !== null)
                        <x-bs-admin::button variant="outline" color="danger" wire:click="removeEmbeddedVideo" wire:loading.attr="disabled">
                            <x-bs-admin::icon name="ri-delete-bin" class="size-[1em] shrink-0" />{{ __('catalog.video_delete') }}
                        </x-bs-admin::button>
                    @endif
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="closeVideoDialog">{{ __('admin.cancel') }}</x-bs-admin::button>
                    <x-bs-admin::button color="primary" wire:click="insertVideo" wire:loading.attr="disabled"
                                        :disabled="\App\Modules\Shared\Support\VideoEmbed::provider($videoUrl) === null" x-bind:disabled="! kind">
                        <x-bs-admin::icon name="ri-check" class="size-[1em] shrink-0" />{{ __($videoEditing === null ? 'catalog.video_insert' : 'catalog.video_save') }}
                    </x-bs-admin::button>
                </span>
            </div>
        </div>
    </div>
@endif
