{{--
    A text field of several lines, with the edge, the focus and the error look of <x-bs-admin::input>. The
    screen writes the label; a rejected text is passed as aria-invalid, its message named by aria-describedby.
--}}
<textarea {{ $attributes->merge(['rows' => 3, 'class' => 'block min-h-20 w-full rounded border border-border-input bg-surface px-3 py-2 text-body text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text disabled:cursor-not-allowed disabled:bg-surface-muted disabled:opacity-60']) }}>{{ $slot }}</textarea>
