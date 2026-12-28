{{-- Text size before sign-in («Cỡ chữ», in the language row). The level lives in this browser under
     localStorage bs-ui.fontSize (md/lg/xl/xxl, the object the admin keeps its UI prefs in);
     this head script sets --auth-zoom before the first paint, so a stored level never flashes,
     and handles the control by delegation on document. Values are allow-listed: storage is
     user-editable. The admin planes carry no CSP, so inline is fine (partials/theme-boot). --}}
<script>
    (function () {
        var ZOOM = { md: '1', lg: '1.15', xl: '1.3', xxl: '1.45' };
        var html = document.documentElement;
        function prefs() {
            try {
                var o = JSON.parse(localStorage.getItem('bs-ui') || 'null');
                return o && typeof o === 'object' && !Array.isArray(o) ? o : {};
            } catch (e) { return {}; }
        }
        function level() {
            var v = prefs().fontSize;
            // A string own key only: an array such as ["lg"] would pass hasOwnProperty as "lg".
            return typeof v === 'string' && Object.prototype.hasOwnProperty.call(ZOOM, v) ? v : 'md';
        }
        function apply(v) { html.style.setProperty('--auth-zoom', ZOOM[v]); }
        function save(v) {
            var o = prefs();
            o.fontSize = v;
            try { localStorage.setItem('bs-ui', JSON.stringify(o)); } catch (e) { /* storage off: the level lasts this page */ }
        }
        // An explicit pick (never the page load) leaves a one-time mark the admin reads after sign-in.
        function mark(v) {
            try { localStorage.setItem('bs-text-size-picked', v); } catch (e) { /* storage off: nothing to hand over */ }
        }
        var current = level();
        apply(current);

        function parts() {
            var btn = document.querySelector('.auth-fs-btn');
            return { btn: btn, pop: btn && document.getElementById(btn.getAttribute('aria-controls')) };
        }
        function sync(pop) {
            pop.querySelectorAll('.auth-fs-opt').forEach(function (r) {
                var on = r.getAttribute('data-size') === current;
                r.setAttribute('aria-checked', on ? 'true' : 'false');
                r.tabIndex = on ? 0 : -1;
            });
        }
        function checked(pop) { return pop.querySelector('.auth-fs-opt[aria-checked="true"]'); }
        function open() {
            var p = parts();
            if (!p.pop) { return; }
            sync(p.pop);
            p.pop.hidden = false;
            p.btn.setAttribute('aria-expanded', 'true');
            var r = checked(p.pop);
            if (r) { r.focus(); }
        }
        function close(focusBtn) {
            var p = parts();
            if (!p.pop || p.pop.hidden) { return; }
            p.pop.hidden = true;
            p.btn.setAttribute('aria-expanded', 'false');
            if (focusBtn) { p.btn.focus(); }
        }
        function pick(v) {
            if (typeof v !== 'string' || !Object.prototype.hasOwnProperty.call(ZOOM, v)) { return; }
            current = v;
            apply(v);
            save(v);
            mark(v);
            var p = parts();
            if (p.pop) { sync(p.pop); }
        }

        document.addEventListener('click', function (e) {
            var t = e.target instanceof Element ? e.target : null;
            if (t && t.closest('.auth-fs-btn')) {
                var p = parts();
                if (p.pop && p.pop.hidden) { open(); } else { close(false); }
                return;
            }
            var opt = t && t.closest('.auth-fs-opt');
            if (opt) {
                pick(opt.getAttribute('data-size'));
                close(true);
                return;
            }
            if (!t || !t.closest('.auth-fs')) { close(false); }
        });
        document.addEventListener('keydown', function (e) {
            var t = e.target instanceof Element ? e.target : null;
            if (!t || !t.closest('.auth-fs')) { return; }
            if (e.key === 'Escape') {
                close(true);
                return;
            }
            var opt = t.closest('.auth-fs-opt');
            if (!opt) { return; }
            var step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key];
            if (!step) { return; }
            e.preventDefault();
            var all = Array.prototype.slice.call(opt.parentNode.querySelectorAll('.auth-fs-opt'));
            var next = all[(all.indexOf(opt) + step + all.length) % all.length];
            pick(next.getAttribute('data-size'));
            next.focus();
        });
        document.addEventListener('focusout', function (e) {
            var t = e.target instanceof Element ? e.target : null;
            var to = e.relatedTarget instanceof Element ? e.relatedTarget : null;
            if (t && t.closest('.auth-fs') && to && !to.closest('.auth-fs')) { close(false); }
        });
    })();
</script>
