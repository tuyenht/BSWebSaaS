// The payment request of an order (admin::livewire.websites.partials.request), Alpine.data 'bsPrintSheet', started by
// the shared lazy loader (admin-lazy.js): the browser prints it, or keeps it as a PDF. How it looks on paper
// (admin-print.css) comes with this script and is there before the button works. A module of its own: the loader
// counts a part as lost when its stylesheet is, and nothing else may stop with this one.

import '../css/admin-print.css';

export const bsPrintSheet = () => ({
    print() {
        window.print();
    },
});

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsPrintSheet', bsPrintSheet);
}
