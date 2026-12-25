// The admin's brand colour in the page head (partials/brand-tokens.blade.php), and its preview on the
// console's «Thương hiệu trắng». Livewire keeps every style a page change finds in the head and adds the
// new page's, so the colour of the page made last must be the only one left: whichever way that page came
// back (Back button, a page fetched before the colour was saved), and however many were opened.

export function keepNewestBrand(doc = document) {
    const blocks = [...doc.head.querySelectorAll('style[data-brand-at]')];
    const newest = blocks.reduce((a, b) => (Number(b.dataset.brandAt) >= Number(a.dataset.brandAt) ? b : a), blocks[0]);
    blocks.forEach((block) => block !== newest && block.remove());
}

// tokens: the custom properties of each colour offered. The chosen one is always written, also when it is the
// colour the page was printed with: another page may have left a newer block behind since.
// The style is kept outside the component's data: Alpine would watch it, and taking it away would paint it again.
export function brandPreview(tokens) {
    let sheet = null;
    const drop = () => { sheet?.remove(); sheet = null; };
    const write = (key) => {
        const style = document.createElement('style');
        style.textContent = `:root{${Object.entries(tokens[key]).map(([name, value]) => `--${name}:${value};`).join('')}}`;
        document.head.append(style);
        return style;
    };

    return {
        paint(key) {
            drop();
            if (Object.hasOwn(tokens, key)) sheet = write(key);
        },
        // saved: from here on it is a page's own colour, newer than any page made before the save
        keep(key, at) {
            if (! Object.hasOwn(tokens, key)) return;
            write(key).dataset.brandAt = at;
            keepNewestBrand();
            if (sheet) document.head.append(sheet); // a colour picked since the save was sent stays painted
        },
        destroy: drop,
    };
}

document.addEventListener('livewire:navigated', () => keepNewestBrand());
document.addEventListener('alpine:init', () => window.Alpine.data('brandPreview', brandPreview));
