// The sidebar menu (Alpine.data 'bsAdminNav', layouts/app.blade.php).
//
// wire:navigate draws a new sidebar on every page. It starts where the reader left the old one in
// this tab (kept in sessionStorage while they scroll and as they leave), and if the current page's
// link would then sit outside the visible part, it is brought just into view. Moving it there does
// not flash the scrollbar the way a scroll by the reader does. Storage may be blocked by the browser:
// the sidebar then simply starts at the top.
//
// The server marks the open page's entry. When the place changes while the page stays (a new post or
// product saved for the first time, a post saved into another section), the screen says so with one event,
// `bs-nav-place` {section, child} (Navigation/MenuPlace.php), and place() moves the mark as a page opened
// there would show it.
const KEY = 'bs-admin-nav-top';

function read() {
    try {
        return Number(sessionStorage.getItem(KEY)) || 0;
    } catch {
        return 0;
    }
}

function keep(top) {
    try {
        sessionStorage.setItem(KEY, String(top));
    } catch {
        // storage blocked: nothing to keep
    }
}

// `current` is the group of the open page, `openGroup` the one unfolded: the reader may have opened another.
// `mark` holds the classes of the current page's row (layouts/app.blade.php).
function bsAdminNav(openGroup, mark = '') {
    return {
        openGroup,
        current: openGroup,
        t: null,
        quiet: false,

        init() {
            const nav = this.$el;
            // another layout starts from the open page's own group
            this.$watch('shape', () => (this.openGroup = this.current));
            const top = read();
            if (top > 0) {
                this.quiet = true;
                nav.scrollTop = top;
            }
            const current = nav.querySelector('[aria-current]');
            // the horizontal row does not scroll: what does not fit is in «Khác» (admin-menu-layouts.js)
            if (current && this.shape !== 'horizontal') {
                const n = nav.getBoundingClientRect();
                const c = current.getBoundingClientRect();
                if (c.top < n.top || c.bottom > n.bottom) {
                    this.quiet = true;
                    current.scrollIntoView({ block: 'nearest' });
                }
            }
            // two columns: the rail keeps the page's own icon in view, its list the marked entry (above)
            if (this.shape === 'twocolumn') {
                nav.querySelector('.is-trail')?.scrollIntoView({ block: 'nearest' });
            }
            if (this.quiet) {
                requestAnimationFrame(() => requestAnimationFrame(() => (this.quiet = false)));
            }
        },

        // In the horizontal row a group is a drop-down of its own; elsewhere one group is unfolded at a time.
        // In two columns a press shows that group's entries beside the icons.
        press(key, button = null) {
            if (this.shape === 'horizontal') {
                this.toggleDrop(key);
            } else if (this.shape === 'twocolumn') {
                this.openGroup = key;
                this.choose(key, button);
            } else {
                this.openGroup = this.openGroup === key ? '' : key;
            }
        },

        expanded(key) {
            if (this.shape === 'horizontal') {
                return this.drop === key;
            }
            return this.shape === 'twocolumn' ? this.group === key && this.columnShown : this.openGroup === key;
        },

        // A group's row: bold and bright in the open page's group, with the bar and fill only while that
        // group is folded (its own entry carries them otherwise).
        groupLook(key) {
            const here = this.current === key;
            const open = this.openGroup === key;
            return {
                'is-trail font-semibold': here,
                'font-medium': !here,
                [mark]: here && !open,
                'text-sidebar-fg-active': here || open,
            };
        },

        // An entry this menu does not show leaves nothing marked.
        // Within one group the unfolded group stays as the reader has it.
        place({ section, child }) {
            const nav = this.$el;
            const was = nav.querySelector('a[aria-current]');
            const now = Array.from(nav.querySelectorAll('a[data-nav-entry]')).find((a) => a.dataset.navEntry === `${section}.${child}`) ?? null;
            if (now === was) {
                return;
            }
            const look = mark.split(' ').filter(Boolean);
            if (was) {
                was.classList.remove(...look);
                was.removeAttribute('aria-current');
                was.setAttribute('data-nav-warm', '');
            }
            if (now) {
                now.classList.add(...look);
                now.setAttribute('aria-current', 'true');
                now.removeAttribute('data-nav-warm');
            }
            const next = now ? section : '';
            if (next !== this.current) {
                this.current = next;
                this.openGroup = next;
                this.group = next;
                nav.dataset.activeGroup = next;
            }
        },

        scrolled() {
            const nav = this.$el;
            clearTimeout(this.t);
            if (!this.quiet) {
                nav.classList.add('is-scrolling');
            }
            this.t = setTimeout(() => {
                nav.classList.remove('is-scrolling');
                keep(nav.scrollTop);
            }, 1200);
        },

        leaving() {
            keep(this.$el.scrollTop);
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('bsAdminNav', bsAdminNav);
});
