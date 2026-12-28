<script>
    (function () {
        var button = document.getElementById('mc-close');
        var toast = document.getElementById('mc-toast');
        var timer;
        button.addEventListener('click', function () {
            window.close();
            clearTimeout(timer);
            toast.hidden = false;
            toast.textContent = @json(__('mcp.close_hint'));
            timer = setTimeout(function () { toast.hidden = true; toast.textContent = ''; }, 5000);
        });
        @if ($focus ?? false)
        button.focus({ preventScroll: true });
        @endif
    })();
</script>
