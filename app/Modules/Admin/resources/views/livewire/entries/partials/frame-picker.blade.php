{{-- «Thuộc tính trang» › «Khung trang» (board 07; pages only): the ready-made frames by name, the one in use
     said in a line under it. The same value as the builder's card; a frame put together part by part there
     shows as «Tự chỉnh trong Trình dựng», and only then. One for every language, so locked in another one.
     The server judges each pick (EditsPageFrame) and the select goes back to what the form holds.
     Needs: $framePicker, $sharedLock, $sharedWhy, $label, $fieldLook. --}}
<div class="flex flex-col gap-1.5" data-frame-field>
    <label for="entry-frame" class="{{ $label }}">{{ __('entries.fr.title') }}</label>
    <select id="entry-frame" class="field {{ $fieldLook }}" @disabled($sharedLock) @if ($sharedLock) title="{{ $sharedWhy }}" @endif
            aria-describedby="entry-frame-d @error('pageFrame') entry-frame-e @enderror" @error('pageFrame') aria-invalid="true" @enderror
            x-data x-effect="((v) => $nextTick(() => { $el.value = v; }))($wire.pageFramePick)" x-on:change="$wire.pickPageFrame($el.value).finally(() => { $el.value = $wire.pageFramePick; })">
        @foreach ($framePicker['options'] as $value => $name)
            <option value="{{ $value }}" @selected($value === $framePicker['value'])>{{ $name }}</option>
        @endforeach
    </select>
    <p id="entry-frame-d" class="m-0 text-small leading-normal text-text-muted">{{ $framePicker['text'] }}</p>
    @error('pageFrame') <x-bs-admin::field-error id="entry-frame-e">{{ $message }}</x-bs-admin::field-error> @enderror
</div>
