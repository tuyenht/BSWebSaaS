{{-- The full-screen page builder over the content editor (board 27): a layer over the admin with the
     top bar (toolbar), «Thêm Khối» / «Bố cục» (rail), the page drawn from the unsaved blocks (frame) and
     the chosen block's form (inspector). It edits what the editor edits, through the editor's own
     methods; «Thu nhỏ» goes back to the editor with every change in place. Opened by «Mở trình dựng
     toàn màn hình» (the bs-builder-open event) or an address with ?builder=1; a dialog over the page
     (Escape steps back, Tab stays inside). Alpine part bsBuilder (admin-builder.js, loaded lazily);
     wire:ignore.self keeps its state across the editor's redraws while its children follow them. The
     hidden span carries what changes with each redraw (blocks, changes, the save the leave question
     runs, whether the blocks' forms are drawn: only while the builder is open). Takes the editor's view
     data. --}}
@php
    $pbUnit = mb_strtolower($unit);
    $pbSay = [];
    foreach (['err_413', 'err_419', 'err_422', 'err_429', 'err_500', 'err_503', 'err_time', 'forms_err', 'scale', 'dev_desktop', 'dev_tablet', 'dev_phone', 'search_none', 'leave_title', 'leave_text', 'leave_stay', 'leave_nosave', 'leave_save'] as $pbKey) {
        $pbSay[$pbKey] = __('entries.pb.'.$pbKey);
    }
    $pbSay['err_403'] = __('entries.pb.err_403', ['unit' => $pbUnit]);
    $pbSay['err_404'] = __('entries.pb.err_404', ['unit' => $pbUnit]);
    $pbLib = [];
    foreach ($availableTypes as $pbType) {
        $pbLib[$pbType] = ($kinds[$pbType]['label'] ?? \App\Modules\Admin\Support\BlockKinds::of($pbType)['label']).' '.\App\Modules\Admin\Support\BlockKinds::hint($pbType);
    }
    foreach (['ins', 'ins_at', 'ins_pill', 'end', 'dup', 'undo', 'redo', 'undo_none', 'redo_none', 'undo_stale', 'redo_stale', 'undo_refused', 'undone', 'redone', 'call_lost', 'call_error', 'removed', 'moved', 'pv_added', 'sl_prev', 'sl_next', 'sl_go', 'sl_of', 'sl_group', 'sl_tip', 'arm_toast', 'arm_toast_err', 'arm_off'] as $pbKey) {
        $pbSay[$pbKey] = __('entries.pb.'.$pbKey);
    }
    $pbSay['pick'] = __('entries.pb.pick');
    $pbSay['float_over'] = __('entries.pb.float_over');
    $pbSay['no_link'] = __('entries.btn_none');
    $pbSay['bad_link'] = __('entries.btn_closed');
    // typing on the page itself: the words of an emptied text and which fields are plain words
    foreach (['ie_title', 'ie_sub', 'ie_desc', 'ie_cta', 'ie_cta2', 'ie_para', 'ie_label', 'ie_all', 'ie_any', 'ie_kept', 'ie_lost', 'ie_off', 'ie_link', 'ie_done_tip', 'tx_tools', 'fig_num', 'fig_price', 'fig_whole', 'fig_unit', 'ph_num', 'ph_price', 'bad_phone', 'bad_email'] as $pbKey) {
        $pbSay[$pbKey] = __('entries.pb.'.$pbKey);
    }
    $pbSay['ie_done'] = __('entries.filter_done');
    $pbSay['ie_icon'] = __('entries.prop.icon');
    // adding on the page itself: the words on its buttons and what a press puts in; none for a member who
    // may not save here, no picture for one who may not open the library
    foreach (['add_btn', 'add_btn2', 'add_line', 'add_bg', 'add_bg_on', 'add_slide', 'add_pic', 'add_photo', 'add_avatar', 'add_photo_on', 'add_avatar_on', 'add_icon', 'add_icon_name', 'add_col', 'new_btn', 'new_btn2', 'new_line'] as $pbKey) {
        $pbSay[$pbKey] = __('entries.pb.'.$pbKey);
    }
    $pbSay['add_part'] = __('entries.pb.col_part', ['kind' => __('entries.opt_kind_image')]);
    $pbAdds = ['on' => $builder['save'] !== null, 'pics' => \Illuminate\Support\Facades\Gate::allows('media.view'), 'max' => \App\Modules\Theme\Components\SectionProps::MAX_ITEMS];
    $pbCfg = ['adds' => $pbAdds, 'preview' => $builder['preview'], 'say' => $pbSay, 'lib' => $pbLib, 'texts' => \App\Modules\Admin\Support\Builder\PageTexts::of($schemas), 'figures' => \App\Modules\Admin\Support\Builder\PageFigures::of($schemas)];
    // where the cards of the blocks the website fills come from (only while the builder is open)
    $pbBound = $builderOpen && ! $prose ? app(\App\Modules\Admin\Support\Builder\BoundSources::class)->of($blocks, $locale) : [];
    // each block's name, as «Bố cục» and the page's own buttons say it: its kind, or a shared block's own
    // name; a written body has none (it is chosen in «Soạn thảo», not here). Each block's own id
    // (BlockIds), so what the builder keeps per block (a slider's slide) follows it when blocks move.
    $pbNames = [];
    $pbIcons = [];
    $pbIds = [];
    if (! $prose) {
        foreach ($blocks as $pbBlock) {
            $pbIds[] = \App\Modules\Cms\Support\BlockIds::valid($pbBlock['id'] ?? null);
            $pbKind = $kinds[$pbBlock['type']] ?? \App\Modules\Admin\Support\BlockKinds::of($pbBlock['type']);
            $pbName = $pbKind['label'];
            $pbIcons[] = $pbKind['icon'];
            if (\App\Modules\Theme\Components\BlockReference::is($pbBlock)) {
                $pbRef = \App\Modules\Theme\Components\BlockReference::ulid($pbBlock);
                $pbName = ($pbRef !== null ? (($refs ?? [])[$pbRef]['name'] ?? null) : null) ?? __('entries.ref.gone_name');
            }
            $pbNames[] = $pbName;
        }
    } else {
        // a text-only page's band leads its text (it is chosen once the builder opens it as a layout)
        if ($proseHead !== null) {
            $pbKind = $kinds[$proseHead['type']] ?? \App\Modules\Admin\Support\BlockKinds::of($proseHead['type']);
            $pbNames[] = $pbKind['label'];
            $pbIcons[] = $pbKind['icon'];
        }
        if (! $proseBlank) {
            $pbNames[] = null;
            $pbIcons[] = null;
        }
    }
@endphp
<div x-ignore wire:ignore.self data-bs-lazy="bsBuilder" x-data="bsBuilder(@js($pbCfg))" data-pb-host>
    <span x-ref="live" hidden data-pb-count="{{ $builder['count'] }}" data-pb-changes="{{ $changes }}" data-pb-forms="{{ $builderOpen ? '1' : '0' }}"
          data-pb-live="{{ $builder['live'] ? '1' : '0' }}" data-pb-save="{{ $builder['save'] ?? '' }}" data-pb-main="{{ $builder['main']['action'] ?? '' }}" data-pb-ask="{{ ($builder['main']['live'] ?? false) ? ($preflight['ask'] ?? '') : 0 }}" data-pb-print="{{ $preflight['print'] ?? '' }}" data-pb-parts="{{ $preflight['named'] ?? '' }}" data-pb-soft="{{ ($preflight['soft'] ?? false) ? '1' : '0' }}" data-pb-fault="{{ ($preflight['state'] ?? '') === 'err' ? '1' : '0' }}" data-pb-names="{{ json_encode($pbNames, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}" data-pb-icons="{{ json_encode($pbIcons, JSON_THROW_ON_ERROR) }}" data-pb-ids="{{ json_encode($pbIds, JSON_THROW_ON_ERROR) }}" data-pb-bound="{{ json_encode((object) $pbBound, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}"></span>
    {{-- the keys are heard on the whole document while the builder is open (key() keeps those of its own
         layer, or with the focus dropped on the page's body); tabindex -1: the focus can be put on the
         layer itself when what held it went away. data-bs-builder: there only while the builder covers the
         frame, so the frame's search leaves Ctrl/⌘+K alone (admin-top-search.js) --}}
    <div class="pb-ov" x-ref="ov" x-show="open" style="display: none" role="dialog" aria-modal="true" aria-labelledby="pb-h1" tabindex="-1"
         x-bind:data-bs-builder="open ? '' : null" x-bind:data-drawer="drawer" x-on:keydown.document="key($event)" x-on:input="typed($event)" x-on:change="fieldLeft()" x-on:pointerdown.capture="flush()" x-on:focusin="focusIn($event)">
        <div class="pb-scrim" x-on:click="closeDrawer()" aria-hidden="true"></div>
        @include('admin::livewire.entries.partials.builder.toolbar')
        <div class="pb-main">
            @include('admin::livewire.entries.partials.builder.rail')
            @include('admin::livewire.entries.partials.builder.frame')
            @include('admin::livewire.entries.partials.builder.inspector')
        </div>
        {{-- Tab out of the page in the frame, the last stop when the panels are drawers, lands here (the
             frame's own keys never reach the layer) and goes on to the layer's first stop --}}
        <span tabindex="0" class="pb-vh" data-pb-edge x-on:focus="edge()"></span>
        @include('admin::livewire.entries.partials.builder.code')
        {{-- «Đã xóa khối “…”» with «Hoàn tác» (10 seconds), and why a step could not be put back (stays) --}}
        <x-bs-admin::toast state="toast" dismiss="toastOff" undo="toastUndo" />
        {{-- «Đã hoàn tác» / «Đã làm lại»: heard, not shown (the page itself shows the step) --}}
        <x-bs-admin::sr-live x-text="said" data-pb-said />
        {{-- «Trước khi đăng: …», read out when it changes: outside the panels, so it is heard whichever
             tab is open and with the drawer shut --}}
        <x-bs-admin::sr-live data-pf-said>{{ $preflight['title'] ?? '' }}</x-bs-admin::sr-live>
    </div>
</div>
