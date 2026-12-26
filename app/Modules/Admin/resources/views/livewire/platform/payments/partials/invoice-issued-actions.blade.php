{{-- What staff can do with the issued invoice $r; $on: 'row' or 'card'. --}}
@include('admin::livewire.platform.payments.partials.invoice-menu', ['said' => __('admin.payments.inv_more_for', ['number' => $r['number']]), 'title' => __('admin.payments.inv_menu', ['number' => $r['number']]), 'main' => $r['fill'] === 'button' ? 'invoice-fill-button' : null, 'entries' => [
    ['openAdjust', 'ri-scales-3', 'admin.payments.inv_adjust', $r['locks']['adjust']],
    ['openReplace', 'ri-file-copy-2', 'admin.payments.inv_replace', $r['locks']['replace']],
    ...($r['fill'] === 'menu' ? [['openFill', 'ri-key-2', 'admin.payments.inv_fill', '']] : []),
    ['openCorrect', 'ri-edit', 'admin.payments.inv_correct', $r['locks']['correct']],
]])
